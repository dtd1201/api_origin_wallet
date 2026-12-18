<?php

namespace Tests\Unit;

use Dotenv\Repository\Adapter\ArrayAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Illuminate\Support\Env;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\TestCase;

final class NiumStandardUsdSwiftConfigurationTest extends TestCase
{
    public static function invalidJsonInputs(): array
    {
        return [
            [''], ['{'], ['null'], ['false'], ['2'], ['"approval"'], ['[]'], ['[{}]'],
            ['{"mode":"TEMPORARY","mode":"PERMANENT_CORRIDOR"}'],
            ['{"scope":{"client":"one","client":"two"}}'],
        ];
    }

    #[DataProvider('invalidJsonInputs')]
    public function test_missing_or_malformed_json_leaves_authorization_null(string $json): void
    {
        $configuration = $this->loadConfiguration($json);
        $this->assertNull($configuration['authorization']);
        $this->assertFalse($configuration['enabled']);
        $this->assertSame(3600, $configuration['corridor_valid_seconds']);
    }

    public function test_private_json_preserves_integer_version_and_exact_fingerprint_input(): void
    {
        $payload = ['schema_version' => 2, 'mode' => 'PERMANENT_CORRIDOR', 'scope' => ['provider_id' => '123']];
        // Loading configuration does not validate or grant authorization. Admission validates all fields.
        $this->assertSame($payload, $this->loadConfiguration(json_encode($payload, JSON_THROW_ON_ERROR))['authorization']);
    }

    private function loadConfiguration(string $json): array
    {
        // Isolate config loading without changing process environment or any .env file.
        $previous = Env::getRepository();
        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
        $property = new ReflectionProperty(Env::class, 'repository');
        $property->setValue(null, $repository);
        try {
            $repository->set('NIUM_STANDARD_HK_BH_USD_SWIFT_AUTHORIZATION_JSON', $json);
            return require base_path('config/nium_standard_usd_swift.php');
        } finally {
            $property->setValue(null, $previous);
        }
    }
}
