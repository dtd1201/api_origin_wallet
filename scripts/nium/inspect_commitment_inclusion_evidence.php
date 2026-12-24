<?php

declare(strict_types=1);

/**
 * Operator-only SELECT projection of existing evidence, never an inclusion attestation.
 * No application boot, HTTP client, model events, cache, logging, or reconciliation.
 * Usage and limitations: docs/audits/BF37.12E.2-provider-commitment-inclusion-contract.md
 */
$pdo = null;
try {
    $options = getopt('', ['root:', 'config:', 'transfer-ids:', 'api-log-id:', 'from:', 'until:']);
    $root = realpath($options['root'] ?? dirname(__DIR__, 2));
    $configPath = $options['config'] ?? ($root.'/bootstrap/cache/config.php');
    $ids = explode(',', $options['transfer-ids'] ?? '');
    foreach ([...$ids, $options['api-log-id'] ?? ''] as $id) {
        if (! is_string($id) || ! preg_match('/^[1-9][0-9]{0,9}$/D', $id)) throw new RuntimeException('invalid_selectors');
    }
    if (count($ids) > 10 || count(array_unique($ids)) !== count($ids)) throw new RuntimeException('invalid_selectors');
    $from = $options['from'] ?? ''; $until = $options['until'] ?? '';
    foreach ([$from, $until] as $time) {
        if (! is_string($time) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $time)) throw new RuntimeException('invalid_window');
        $parsed = new DateTimeImmutable($time);
        if ($parsed->format('Y-m-d\TH:i:s\Z') !== $time) throw new RuntimeException('invalid_window');
    }
    $seconds = (new DateTimeImmutable($until))->getTimestamp() - (new DateTimeImmutable($from))->getTimestamp();
    if ($seconds <= 0 || $seconds > 7200) throw new RuntimeException('invalid_window');
    if ($root === false || ! is_file($root.'/vendor/autoload.php') || ! is_file($configPath)) throw new RuntimeException('cached_config_required');
    require $root.'/vendor/autoload.php';
    $config = require $configPath;
    $connection = $config['database']['connections'][$config['database']['default']] ?? [];
    $connection = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($connection);
    if (($connection['driver'] ?? null) !== 'pgsql' || ($connection['prefix'] ?? '') !== ''
        || ($connection['search_path'] ?? 'public') !== 'public' || isset($connection['read']) || isset($connection['write'])) {
        throw new RuntimeException('dedicated_pgsql_configuration_required');
    }
    $key = $config['app']['key'] ?? '';
    if (str_starts_with($key, 'base64:')) $key = base64_decode(substr($key, 7), true);
    if (! is_string($key)) throw new RuntimeException('decryption_key_unavailable');
    $crypt = new Illuminate\Encryption\Encrypter($key, $config['app']['cipher'] ?? 'AES-256-CBC');
    $connection['options'][PDO::ATTR_PERSISTENT] = false;
    $connection['application_name'] = 'bf37_12e2_readonly_evidence';
    $pdo = (new Illuminate\Database\Connectors\PostgresConnector)->connect($connection);
    $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    $pdo->exec("SET LOCAL statement_timeout = '5s'");
    $pdo->exec("SET LOCAL lock_timeout = '1s'");
    $pdo->exec("SET LOCAL TIME ZONE 'UTC'");
    if ($pdo->query('SHOW transaction_read_only')->fetchColumn() !== 'on') throw new RuntimeException('readonly_required');
    $select = static function (string $sql, array $arguments = []) use ($pdo): array {
        $statement = $pdo->prepare($sql); $statement->execute($arguments);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    };
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $transfers = $select("SELECT t.id, t.user_id, t.provider_id, t.status, t.provider_status,
        t.source_currency, t.source_amount::text, t.external_transfer_id, t.provider_operation_key,
        t.submitted_at, t.provider_status_at, j.balance_id
        FROM transfers t JOIN integration_providers p ON p.id=t.provider_id AND p.code='nium'
        JOIN ledger_entries j ON j.source_type='transfer' AND j.source_id=t.id::text
            AND j.entry_type='hold' AND j.user_id=t.user_id AND j.provider_id=t.provider_id
        WHERE t.id IN ($placeholders) ORDER BY t.id", $ids);
    if (count($transfers) !== count($ids)) throw new RuntimeException('unique_owned_holds_required');
    $anchor = $transfers[0];
    foreach ($transfers as $transfer) {
        foreach (['user_id', 'provider_id', 'balance_id'] as $field) {
            if ($transfer[$field] !== $anchor[$field]) throw new RuntimeException('single_wallet_scope_required');
        }
    }
    $wallets = $select("SELECT id, external_account_id, ledger_balance::text, reserved_balance::text,
        available_balance::text, as_of, raw_data FROM balances
        WHERE id=? AND user_id=? AND provider_id=? AND currency='USD'",
        [$anchor['balance_id'], $anchor['user_id'], $anchor['provider_id']]);
    if (count($wallets) !== 1) throw new RuntimeException('single_wallet_scope_required');
    $wallet = $wallets[0];
    $raw = App\Services\Nium\DynamicConfirmation\ExactProviderJson::decode('{"payload":'.($wallet['raw_data'] ?? '{}').'}')['payload'];
    if (! is_array($raw)) throw new RuntimeException('wallet_metadata_invalid');
    $accounts = $select('SELECT external_customer_id FROM user_provider_accounts WHERE user_id=? AND provider_id=? AND external_account_id=?',
        [$anchor['user_id'], $anchor['provider_id'], $wallet['external_account_id']]);
    if (count($accounts) !== 1) throw new RuntimeException('single_wallet_scope_required');
    // Per-run aliases retain equality across endpoints without printing provider identifiers.
    $salt = random_bytes(32);
    $alias = static fn ($value) => $value === null ? null : hash_hmac('sha256', (string) $value, $salt);
    $scope = ['clientHashId' => $config['services']['nium']['client_id'] ?? null,
        'customerHashId' => $accounts[0]['external_customer_id'], 'walletHashId' => $wallet['external_account_id']];
    foreach ($scope as $value) if (! is_string($value) || $value === '') throw new RuntimeException('single_wallet_scope_required');
    $walletPath = '/api/v1/client/'.rawurlencode($scope['clientHashId']).'/customer/'.rawurlencode($scope['customerHashId'])
        .'/wallet/'.rawurlencode($scope['walletHashId']);
    $fields = ['currency', 'currencyCode', 'curSymbol', 'isoCode', 'balance', 'availableBalance', 'withHoldingBalance',
        'ledgerBalance', 'reservedBalance', 'status', 'settlementStatus', 'transactionType', 'debit',
        'billingAmount', 'billingCurrencyCode', 'transactionAmount', 'transactionCurrencyCode', 'cardTransactionAmount',
        'authAmount', 'authCurrencyCode', 'effectiveAuthAmount', 'settlementAuthAmount', 'settlementBillingAmount',
        'settlementTransactionAmount', 'transactionDate', 'dateTime', 'updatedAt', 'createdAt'];
    $referenceFields = ['authCode', 'systemReferenceNumber', 'systemTraceAuditNumber', 'externalId', 'originalAuthorizationCode'];
    $project = static function (array $row) use ($fields, $referenceFields, $scope, $alias): array {
        $out = ['present_fields' => array_keys($row), 'scope_fields_present' => [], 'scope_contradiction' => false];
        foreach ($scope as $field => $expected) {
            if (array_key_exists($field, $row)) {
                $out['scope_fields_present'][] = $field;
                if ($row[$field] !== $expected) return ['scope_contradiction' => true];
            }
        }
        foreach ($fields as $field) if (array_key_exists($field, $row) && (is_scalar($row[$field]) || $row[$field] === null)) $out[$field] = $row[$field];
        foreach ($referenceFields as $field) if (isset($row[$field]) && is_string($row[$field])) $out[$field.'_alias'] = $alias($row[$field]);
        foreach (['beneficiaryId', 'originalAuthorizationCode', 'tradeOrderId', 'clientReferenceNumber'] as $field) {
            if (is_string($row['labels'][$field] ?? null)) $out['label_'.$field.'_alias'] = $alias($row['labels'][$field]);
        }
        return $out;
    };
    $logs = $select("SELECT l.id, l.operation, l.request_method, l.response_status, l.request_started_at,
        l.request_finished_at, e.capture_version, e.response_received, e.raw_response_body,
        e.response_body_sha256, e.response_headers, e.request_url AS retained_request_url FROM api_request_logs l
        LEFT JOIN nium_api_exchange_evidence e ON e.api_request_log_id=l.id
        WHERE l.provider_id=? AND l.user_id=? AND (l.id=? OR
          (l.request_method='GET' AND l.request_started_at>=?::timestamptz AND l.request_started_at<=?::timestamptz
            AND l.endpoint_path LIKE '%/wallet/%'))
        ORDER BY (l.id=?) DESC, l.id LIMIT 101",
        [$anchor['provider_id'], $anchor['user_id'], $options['api-log-id'], $from, $until,
            $options['api-log-id']]);
    if ($logs === [] || (string) $logs[0]['id'] !== $options['api-log-id']) throw new RuntimeException('owned_anchor_log_required');
    $projectedLogs = [];
    foreach (array_slice($logs, 0, 100) as $log) {
        $body = $log['raw_response_body']; $headers = $log['response_headers'];
        $retainedPath = parse_url($log['retained_request_url'] ?? '', PHP_URL_PATH);
        $log['retained_request_path_matches_current_wallet'] = $retainedPath === $walletPath
            || (is_string($retainedPath) && str_starts_with($retainedPath, $walletPath.'/'));
        $expectedUrl = rtrim($config['services']['nium']['base_url'] ?? '', '/').$walletPath;
        $retainedUrl = $log['retained_request_url'] ?? '';
        $log['retained_request_identity_redacted'] = str_contains($retainedUrl, '[REDACTED]');
        $log['retained_request_matches_current_origin_and_wallet'] = $retainedUrl === $expectedUrl
            || str_starts_with($retainedUrl, $expectedUrl.'/') || str_starts_with($retainedUrl, $expectedUrl.'?');
        unset($log['raw_response_body'], $log['response_headers'], $log['retained_request_url']);
        $log['retained_raw_response_present'] = $body !== null;
        $log['parsed_rows'] = [];
        if ($body !== null) {
            try {
                $plain = $crypt->decryptString($body);
                $log['raw_hash_matches'] = hash('sha256', $plain) === $log['response_body_sha256'];
                if (! $log['raw_hash_matches']) throw new RuntimeException('retained_hash_mismatch');
                $parsed = App\Services\Nium\DynamicConfirmation\ExactProviderJson::decode('{"payload":'.$plain.'}')['payload'];
                if (! is_array($parsed)) throw new RuntimeException('unsupported_shape');
                $log['root_fields'] = array_is_list($parsed) ? ['ROOT_ARRAY'] : array_keys($parsed);
                $envelope = $parsed;
                for ($depth = 0; $depth < 3 && ! array_is_list($parsed); $depth++) {
                    foreach ($scope as $field => $expected) {
                        if (array_key_exists($field, $parsed) && $parsed[$field] !== $expected) throw new RuntimeException('retained_scope_mismatch');
                    }
                    $next = $parsed['content'] ?? $parsed['balances'] ?? $parsed['currencies'] ?? $parsed['data'] ?? null;
                    if (! is_array($next)) break;
                    $parsed = $next;
                }
                if (array_is_list($parsed)) {
                    foreach (array_slice($parsed, 0, 100) as $row) if (is_array($row)) $log['parsed_rows'][] = $project($row);
                    $log['rows_truncated'] = count($parsed) > 100;
                } else $log['parsed_rows'][] = $project($parsed);
                $log['pagination'] = array_filter(array_intersect_key($envelope,
                    array_flip(['totalPages', 'totalElements', 'number', 'size'])), static fn ($value) => is_scalar($value) || $value === null);
            } catch (Throwable) { $log['retained_body_not_projectable'] = true; }
        }
        if ($headers !== null) {
            try { $log['retained_response_header_names'] = array_keys(json_decode($crypt->decryptString($headers), true, 64, JSON_THROW_ON_ERROR)); }
            catch (Throwable) { $log['retained_headers_not_projectable'] = true; }
        }
        $projectedLogs[] = $log;
    }
    foreach ($transfers as &$transfer) {
        $transfer['provider_reference_alias'] = $alias($transfer['external_transfer_id']);
        $transfer['operation_key_alias'] = $alias($transfer['provider_operation_key']);
        unset($transfer['external_transfer_id'], $transfer['provider_operation_key'], $transfer['user_id'], $transfer['provider_id']);
    }
    unset($transfer);
    $dynamic = $select("SELECT i.id, i.total_debit::text, i.destination_currency, o.state, o.provider_status,
        o.submission_started_at, o.financial_state, o.exception_code, o.provider_reference, o.operation_key,
        r.state AS reservation_state,
        (SELECT count(*) FROM nium_dynamic_v2_financial_receipts f WHERE f.intent_id=i.id AND f.kind='settlement') AS settlement_receipts
        FROM nium_dynamic_intents i JOIN nium_dynamic_payout_outbox o ON o.intent_id=i.id
        JOIN nium_dynamic_reservations r ON r.intent_id=i.id
        WHERE i.balance_id=? AND i.user_id=? AND i.provider_id=? ORDER BY i.created_at DESC LIMIT 20",
        [$anchor['balance_id'], $anchor['user_id'], $anchor['provider_id']]);
    foreach ($dynamic as &$intent) {
        $intent['provider_reference_alias'] = $alias($intent['provider_reference']);
        $intent['operation_key_alias'] = $alias($intent['operation_key']);
        unset($intent['provider_reference'], $intent['operation_key']);
    }
    unset($intent);
    $observations = $select("SELECT f.id, f.intent_id, f.verified, f.observed_at, f.document
        FROM nium_dynamic_v2_financial_observations f JOIN nium_dynamic_intents i ON i.id=f.intent_id
        WHERE i.balance_id=? AND i.user_id=? AND i.provider_id=? AND f.observed_at>=?::timestamptz AND f.observed_at<=?::timestamptz
        ORDER BY f.observed_at DESC LIMIT 20", [$anchor['balance_id'], $anchor['user_id'], $anchor['provider_id'], $from, $until]);
    foreach ($observations as &$observation) {
        $document = App\Services\Nium\DynamicConfirmation\ExactProviderJson::decode($observation['document']);
        unset($observation['document']);
        $observation['kind'] = $document['kind'] ?? $document['version'] ?? null;
        $observation['contract_reference'] = $document['contract_reference'] ?? null;
        $observation['batch_observed_at'] = $document['batch']['observed_at'] ?? null;
        $observation['batch_response_sha256'] = $document['batch']['response_sha256'] ?? $document['response_sha256'] ?? null;
        $observation['parsed_rows'] = array_map($project, array_slice($document['batch']['records'] ?? [], 0, 100));
        $observation['rows_truncated'] = count($document['batch']['records'] ?? []) > 100;
    }
    unset($observation);
    $report = ['purpose' => 'RETAINED_OBSERVATIONS_ONLY_INCLUSION_UNPROVEN', 'transaction_read_only' => true,
        'window' => ['from' => $from, 'until' => $until], 'current_books' => array_intersect_key($wallet,
            array_flip(['id', 'ledger_balance', 'reserved_balance', 'available_balance', 'as_of'])),
        'current_provider_mirrors' => array_intersect_key($raw, array_flip(['provider_available_balance', 'provider_reserved_balance', 'provider_balance_as_of'])),
        'current_wallet_snapshot' => array_intersect_key($raw['dynamic_authenticated_availability'] ?? [],
            array_flip(['version', 'available', 'requested_at', 'observed_at', 'expires_at', 'local_revision', 'response_sha256'])),
        'standard' => $transfers, 'dynamic' => $dynamic, 'api_exchanges' => $projectedLogs,
        'api_exchanges_truncated' => count($logs) > 100, 'financial_observations' => $observations];
    $pdo->exec('ROLLBACK');
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
} catch (Throwable) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    // Never print SQL errors, credentials, decrypted payloads or a stack trace.
    fwrite(STDERR, "BF37.12E.2 read-only evidence projection failed; verify selectors, cached PostgreSQL configuration and retained evidence.\n");
    exit(1);
}
