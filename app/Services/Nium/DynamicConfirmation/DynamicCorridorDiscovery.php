<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\Beneficiary;
use App\Models\User;
use App\Services\Nium\NiumService;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/** Dynamic-only V3 catalogue reader. Catalogue membership never grants customer entitlement. */
final class DynamicCorridorDiscovery
{
    public function __construct(private readonly NiumService $nium) {}

    public function listing(User $user, Beneficiary $beneficiary, array $binding, Closure $assertScope, ?DynamicAcquisitionBudget $budget = null): array
    {
        $budget ??= DynamicAcquisitionBudget::start();
        $budget->check();
        $assertScope();
        $filters = ['destinationCountry' => $binding['destination_country'] ?? $beneficiary->destinationCountry(),
            'destinationCurrency' => $beneficiary->currency, 'payoutMethod' => $beneficiary->payout_method,
            'customerType' => $user->kycProfile?->applicant_type === 'business' ? 'CORPORATE' : 'INDIVIDUAL',
            'beneficiaryAccountType' => $beneficiary->beneficiary_type === 'business' ? 'CORPORATE' : 'INDIVIDUAL'];
        $path = '/api/v3/client/'.urlencode($binding['client']).'/supportedCorridors';
        $key = 'nium:dynamic-catalogue:v1:'.hash('sha256', json_encode([$binding, $filters, $path], JSON_THROW_ON_ERROR));
        $cached = Cache::get($key);
        if (is_array($cached) && is_string($cached['expires_at'] ?? null)
            && now()->lessThan($cached['expires_at']) && is_array($cached['rows'] ?? null)) {
            $rows = $cached['rows'];
            $expiresAt = $cached['expires_at'];
        } else {
            $started = now();
            $rows = self::collectPages(function (int $page) use ($user, $binding, $filters, $path, $assertScope, $started, $budget): array {
                $assertScope();
                $query = [...$filters, 'page' => $page, 'size' => 100, 'order' => 'ASC'];
                $url = $binding['base_url'].$path.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
                $response = DynamicPreparationGet::run('dynamic_client_corridor_listing', $path, $query, $budget,
                    $assertScope, function (DynamicPreparationGetAttempt $attempt) use ($path, $query, $user, $binding, $assertScope, $url) {
                    $sent = false;
                    $response = $this->nium->get(path: $path, query: $query, user: $user,
                    operation: 'dynamic_client_corridor_listing', externalReference: (string) $binding['beneficiary_id'],
                    beforeDispatch: function (Request $request) use ($assertScope, $url, &$sent): void {
                        $assertScope();
                        if ($sent || $request->method() !== 'GET' || $request->url() !== $url) {
                            throw new RuntimeException('dynamic_eligibility_scope_changed');
                        }
                        $sent = true;
                    }, preparationAttempt: $attempt);
                    if (! $sent) throw new RuntimeException('dynamic_eligibility_scope_changed');
                    return $response;
                });
                $assertScope();
                if ($response->status() !== 200 || strlen($response->body()) > 1048576
                    || now()->greaterThanOrEqualTo($started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Corridors)))) {
                    throw new RuntimeException('dynamic_client_corridors_unavailable');
                }
                try {
                    ExactProviderJson::decode($response->body());
                    $shape = json_decode($response->body(), false, 64, JSON_THROW_ON_ERROR);
                    if (! ($shape instanceof \stdClass) || ! is_array($shape->content ?? null)
                        || count(array_filter($shape->content, static fn ($row): bool => $row instanceof \stdClass)) !== count($shape->content)) {
                        throw new RuntimeException('dynamic_client_corridor_response_contract_unavailable');
                    }
                    $body = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
                } catch (\Throwable $exception) {
                    throw new RuntimeException('dynamic_client_corridor_response_contract_unavailable', previous: $exception);
                }
                if (array_key_exists('clientHashId', $body) && $body['clientHashId'] !== $binding['client']) {
                    throw new RuntimeException('dynamic_eligibility_scope_changed');
                }
                return $body;
            });
            $expiresAt = $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Corridors))->toISOString();
            // Cache only a complete, scoped read. Failed refresh never falls back to expired data.
            Cache::put($key, ['rows' => $rows, 'expires_at' => $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Corridors))->toISOString()],
                $started->copy()->addSeconds(DynamicEvidenceValidityPolicy::seconds(DynamicEvidenceKind::Corridors)));
        }
        $assertScope();
        $matches = array_filter($rows, static function (array $row) use ($filters): bool {
            foreach ($filters as $field => $value) {
                if (($row[$field] ?? null) !== $value) return false;
            }
            return true;
        });

        return ['status' => $matches === [] ? 'NOT_LISTED' : 'LISTED', 'eligible' => false,
            'reason_codes' => $matches === [] ? ['dynamic_client_corridor_not_listed'] : [],
            'response_sha256' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), 'expires_at' => $expiresAt];
    }

    /** Pure bounded pagination. Preserve duplicate records; never accept partial or drifting totals. */
    public static function collectPages(Closure $read): array
    {
        $rows = [];
        $totals = null;
        for ($page = 0; $page < 100; $page++) {
            $body = $read($page);
            if (! is_array($body['content'] ?? null) || ! array_is_list($body['content'])
                || count($body['content']) > 100 || ! is_int($body['totalPages'] ?? null)
                || ! is_int($body['totalElements'] ?? null) || $body['totalPages'] < 0
                || $body['totalPages'] > 100 || $body['totalElements'] < 0 || $body['totalElements'] > 10000
                || (array_key_exists('number', $body) && $body['number'] !== $page)
                || ($body['totalPages'] > 0 && $page >= $body['totalPages'])
                || ($body['totalPages'] === 0 && ($body['totalElements'] !== 0 || $body['content'] !== []))) {
                throw new RuntimeException('dynamic_client_corridor_pagination_incomplete');
            }
            $current = [$body['totalPages'], $body['totalElements']];
            if ($totals !== null && $totals !== $current) {
                throw new RuntimeException('dynamic_client_corridor_pagination_incomplete');
            }
            $totals = $current;
            foreach ($body['content'] as $row) {
                if (! is_array($row) || array_is_list($row)) {
                    throw new RuntimeException('dynamic_client_corridor_response_contract_unavailable');
                }
                $rows[] = $row;
            }
            if (count($rows) > $body['totalElements'] || ($body['content'] === [] && $page + 1 < $body['totalPages'])) {
                throw new RuntimeException('dynamic_client_corridor_pagination_incomplete');
            }
            if ($page + 1 >= $body['totalPages']) {
                if (count($rows) !== $body['totalElements']) {
                    throw new RuntimeException('dynamic_client_corridor_pagination_incomplete');
                }
                return $rows;
            }
        }
        throw new RuntimeException('dynamic_client_corridor_pagination_incomplete');
    }
}
