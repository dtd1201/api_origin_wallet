<?php

declare(strict_types=1);

namespace App\Services\Nium\DynamicConfirmation;

/** Internal acquisition result. Never place this object in a customer projection. */
final readonly class DynamicFinancialV2BeneficiaryObservation implements \JsonSerializable
{
    public function __construct(private array $registration, private ?array $details, private string $credentialSha256) {}

    public function registration(): array { return $this->registration; }
    public function details(): ?array { return $this->details; }
    public function credentialFingerprint(): string { return $this->credentialSha256; }

    /** Refuse a credential change before another acquisition stage can issue I/O. */
    public function withinCredentialScope(callable $operation): mixed
    {
        if ($this->credentialSha256 !== self::credentialScope()) throw new \RuntimeException('dynamic_financial_terms_changed');
        $result = $operation();
        if ($this->credentialSha256 !== self::credentialScope()) throw new \RuntimeException('dynamic_financial_terms_changed');
        return $result;
    }

    public static function credentialScope(): string
    {
        $credential = config('services.nium.auth.header_value');
        if (strtolower((string) config('services.nium.auth.mode')) !== 'header'
            || strtolower(trim((string) config('services.nium.auth.header_name'))) !== 'x-api-key'
            || ! is_string($credential) || trim($credential) === '') throw new \RuntimeException('dynamic_wallet_authenticated_credentials_unavailable');
        return hash('sha256', $credential);
    }

    public function jsonSerialize(): never
    {
        throw new \LogicException('dynamic_internal_evidence_not_serializable');
    }
}
