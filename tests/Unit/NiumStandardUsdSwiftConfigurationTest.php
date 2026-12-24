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

    #[DataProvider('invalidJsonInputs')]
    public function test_generic_private_input_is_separate_and_fails_closed(string $json): void
    {
        $configuration = $this->loadConfiguration('{"schema_version":2}', $json);
        $this->assertNull($configuration['population_authorization']);
        $this->assertFalse($configuration['population_enabled']);
        $this->assertSame(['schema_version' => 2], $configuration['authorization']);
    }

    public function test_generic_version_never_relabels_the_existing_approval(): void
    {
        $configuration = $this->loadConfiguration('{"schema_version":2}', '{"schema_version":3,"mode":"PERMANENT_POPULATION"}');
        $this->assertSame(2, $configuration['authorization']['schema_version']);
        $this->assertSame(3, $configuration['population_authorization']['schema_version']);
        $this->assertFalse($configuration['population_enabled']);
    }

    private function loadConfiguration(string $json, string $populationJson = ''): array
    {
        // Isolate config loading without changing process environment or any .env file.
        $previous = Env::getRepository();
        $repository = RepositoryBuilder::createWithNoAdapters()->addAdapter(ArrayAdapter::class)->make();
        $property = new ReflectionProperty(Env::class, 'repository');
        $property->setValue(null, $repository);
        try {
            $repository->set('NIUM_STANDARD_HK_BH_USD_SWIFT_AUTHORIZATION_JSON', $json);
            $repository->set('NIUM_STANDARD_USD_SWIFT_POPULATION_AUTHORIZATION_JSON', $populationJson);
            return require base_path('config/nium_standard_usd_swift.php');
        } finally {
            $property->setValue(null, $previous);
        }
    }
}
