<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

use App\Models\{ApiRequestLog, Beneficiary, UserProviderAccount};
use App\Services\Nium\{NiumBeneficiaryService, NiumService};
use App\Services\Wallet\Concurrency\OwnerFirst;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** A bank-name attestation can only be created by rereading the bound server-owned exchange. */
final readonly class DynamicRegistrationBankNameEvidence
{
    private function __construct(private array $registered, private string $beneficiary,
        private string $client, private string $customer, private ?string $bankName) {}

    public static function load(Beneficiary $beneficiary, UserProviderAccount $account, array $binding,
        array $registered): self
    {
        if (DB::transactionLevel() > 0) OwnerFirst::current([$account->user_id, $beneficiary->user_id]);
        $environment = DynamicPayoutEnvironment::configured();
        $environment->assertBinding($binding['base_url']);
        $nium = app(NiumService::class);
        $client = $nium->clientId();
        $generalStandard = ($binding['standard_admission_contract'] ?? null) === \App\Services\Nium\NiumStandardUsdSwiftAdmission::CONTRACT;
        if (isset($binding['standard_admission_contract']) && ! $generalStandard) self::refuse();
        if ($client !== $binding['client'] || (string) $account->user_id !== (string) $beneficiary->user_id
            || (string) $account->provider_id !== (string) $beneficiary->provider_id
            || $account->provider?->code !== 'nium' || $account->provider?->status !== 'active'
            || (string) $account->user_id !== (string) ($binding['owner'] ?? '')
            || (string) $account->id !== (string) ($binding['provider_account_id'] ?? '')
            || (string) $beneficiary->id !== (string) ($binding['beneficiary_id'] ?? '')
            || ! is_string($account->external_customer_id) || $account->external_customer_id === ''
            || $account->external_customer_id !== $binding['customer']
            || ! is_string($beneficiary->external_beneficiary_id) || $beneficiary->external_beneficiary_id === ''
            || (array_key_exists('standard_usd_swift_bank_country', $binding) ? $beneficiary->country_code !== $binding['destination_country']
                : ! DynamicReceivingAccountBinding::matchesCountries($beneficiary, $binding))
            || $beneficiary->currency !== $binding['destination_currency'] || $beneficiary->payout_method !== $binding['payout_method']
            || ($generalStandard ? DynamicReceivingAccountBinding::fingerprintWithCountries($beneficiary)
                : DynamicReceivingAccountBinding::fingerprintForBinding($beneficiary, $binding)) !== $binding['current_receiving_record_sha256']) self::refuse();

        $log = ApiRequestLog::query()->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())
            ->findOrFail($binding['registration_log_id']);
        $exchange = $log->niumExchangeEvidence()->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        $path = $nium->path((string) config('services.nium.beneficiary_endpoint'),
            ['client' => $client, 'customer' => $account->external_customer_id]);
        $url = $environment->origin.preg_replace('~/(client|customer)/[^/]+~', '/$1/[REDACTED]', $path);
        if ($log->user_id !== $beneficiary->user_id || $log->provider_id !== $beneficiary->provider_id
            || $log->client_hash_id !== $client || $log->operation !== 'beneficiary_create'
            || ($log->external_reference !== null && $log->external_reference !== (string) $beneficiary->id)
            || ! $log->is_success || $log->response_status < 200 || $log->response_status > 299
            || $log->created_at->isFuture() || $account->customer_id_verified_at === null
            || $log->created_at->lessThan($account->customer_id_verified_at)
            || $log->request_method !== 'POST' || $log->request_url !== $url
            || $exchange === null || ! $exchange->response_received || $exchange->capture_version !== 1
            || $exchange->request_method !== 'POST' || $exchange->request_url !== $url
            || ! is_string($exchange->raw_request_body) || ! is_string($exchange->raw_response_body)
            || hash('sha256', $exchange->raw_request_body) !== $exchange->request_body_sha256
            || hash('sha256', $exchange->raw_response_body) !== $exchange->response_body_sha256
            || $exchange->request_body_sha256 !== $binding['registration_request_sha256']
            || $exchange->response_body_sha256 !== $binding['registration_response_sha256']) self::refuse();

        $original = ExactProviderJson::decode($exchange->raw_request_body);
        $current = app(NiumBeneficiaryService::class)->receivingAccountBinding($beneficiary);
        foreach ([$registered, $current] as $candidate) {
            if (self::canonical(ExactProviderJson::decode(json_encode($candidate, JSON_THROW_ON_ERROR)))
                !== self::canonical($original)) self::refuse();
        }
        ExactProviderJson::decode($exchange->raw_response_body); // Reject duplicate keys before ordinary typed decoding.
        $response = json_decode($exchange->raw_response_body, true, 64, JSON_THROW_ON_ERROR);
        DynamicBeneficiaryDetailsResponse::registrationBankName($response); // Includes mask flags on any envelope.
        if (array_key_exists('data', $response)) {
            if (! is_array($response['data']) || array_is_list($response['data'])) self::refuse();
            // A wrapper may not conceal an explicitly contradictory identity/name.
            foreach (['beneficiaryHashId', 'clientHashId', 'customerHashId', 'clientLegalEntity', 'beneficiaryBankName'] as $field) {
                if (array_key_exists($field, $response) && (! array_key_exists($field, $response['data'])
                    || $response[$field] !== $response['data'][$field])) self::refuse();
            }
            $response = $response['data'];
        }
        if (($response['beneficiaryHashId'] ?? null) !== $beneficiary->external_beneficiary_id) self::refuse();
        foreach (['clientHashId' => $client, 'customerHashId' => $account->external_customer_id] as $field => $expected) {
            if (array_key_exists($field, $response) && $response[$field] !== $expected) self::refuse();
        }
        if (array_key_exists('clientLegalEntity', $response)
            && $response['clientLegalEntity'] !== ($registered['clientLegalEntity'] ?? null)) self::refuse();

        return new self($registered, $beneficiary->external_beneficiary_id, $client, $account->external_customer_id,
            DynamicBeneficiaryDetailsResponse::registrationBankName($response));
    }

    /** Prevent replay of even a genuine capability against different receiving instructions/scope. */
    public function bankNameFor(array $registered, string $beneficiary, string $client, string $customer): ?string
    {
        if (self::canonical($registered) !== self::canonical($this->registered) || $beneficiary !== $this->beneficiary
            || $client !== $this->client || $customer !== $this->customer) self::refuse();
        return $this->bankName;
    }

    private static function canonical(array $value): array
    {
        if (! array_is_list($value)) ksort($value, SORT_STRING);
        return array_map(static fn ($item) => is_array($item) ? self::canonical($item) : $item, $value);
    }

    private static function refuse(): never
    {
        throw new RuntimeException('dynamic_registered_account_customer_scope_unavailable');
    }
}
