<?php

namespace App\Services\Nium;

use Illuminate\Support\Carbon;
use RuntimeException;

final readonly class NiumBeneficiaryRequirementsResult
{
    public function __construct(
        public array $dimensions,
        public array $routingCodeTypes,
        public array $fields,
        public string $schemaFingerprint,
        public string $fetchedAt,
        public string $cacheVersion,
        private string $integritySignature,
        public ?array $scope = null,
    ) {}

    public static function trusted(array $dimensions, array $routingCodeTypes, array $fields, string $fetchedAt, string $cacheVersion, ?array $scope = null): self
    {
        $fingerprint = hash('sha256', json_encode([$dimensions, $routingCodeTypes, $fields], JSON_THROW_ON_ERROR));
        return new self($dimensions, $routingCodeTypes, $fields, $fingerprint, $fetchedAt, $cacheVersion,
            self::signature($dimensions, $routingCodeTypes, $fields, $fingerprint, $fetchedAt, $cacheVersion, $scope), $scope);
    }

    public function assertTrusted(int $maxAgeSeconds): void
    {
        $expected = self::signature($this->dimensions, $this->routingCodeTypes, $this->fields, $this->schemaFingerprint, $this->fetchedAt, $this->cacheVersion, $this->scope);
        if (! hash_equals($expected, $this->integritySignature)) {
            throw new RuntimeException('Nium beneficiary requirements schema provenance is invalid.');
        }
        if (Carbon::parse($this->fetchedAt)->isFuture() || Carbon::parse($this->fetchedAt)->lt(now()->subSeconds(max(1, $maxAgeSeconds)))) {
            throw new RuntimeException('Nium beneficiary requirements schema is stale.');
        }
    }

    private static function signature(array $dimensions, array $routingCodeTypes, array $fields, string $fingerprint, string $fetchedAt, string $cacheVersion, ?array $scope = null): string
    {
        return hash_hmac('sha256', json_encode([$dimensions, $routingCodeTypes, $fields, $fingerprint, $fetchedAt, $cacheVersion,
            ...($scope === null ? [] : [$scope])], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
