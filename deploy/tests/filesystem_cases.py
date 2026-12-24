"""Real PHP normalization/functions and fingerprint loops; synthetic data only.

No application/vendor bootstrap, environment, journal or database reads.
"""
from __future__ import annotations

import contextlib
import io
import json
from pathlib import Path
import subprocess
import unittest

import controller
import fixtures
import safety

LIB = Path(__file__).resolve().parent.parent / 'lib'

# Configuration/array-access stand-in only. The actual helper functions and
# both production fingerprint loops are inserted below, never reimplemented.
DRIVER = r'''
function syntheticSnapshot(array $config, string $root): array
{
    $app = ['config' => new class($config) {
        public function __construct(private array $values) {}
        public function get(string $path): mixed {
            $value = $this->values;
            foreach (explode('.', $path) as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            return $value;
        }
    }];
__FINGERPRINT_LOOPS__
    return ['config' => $hashes, 'protected' => $protected];
}
function syntheticConfiguration(string $root): array
{
    return [
        'app' => ['key' => 'synthetic-existing-key', 'previous_keys' => [], 'cipher' => 'AES-256-CBC'],
        'database' => ['default' => 'pgsql'], 'queue' => ['default' => 'database'],
        'cache' => ['default' => 'database'],
        'wallet' => ['enabled' => true], 'sgd_admission' => ['enabled' => true],
        'services' => ['nium' => ['enabled' => true], 'kyc' => ['enabled' => true]],
        'nium_synthetic' => ['enabled' => true],
        'filesystems' => ['default' => 'local',
            'disks' => ['local' => ['driver' => 'local', 'root' => '/var/www/origin_wallet/storage/app']],
            'links' => [$root.'/public/storage' => '/var/www/origin_wallet/storage/app/public']],
    ];
}
try {
    $oldRoot = '/synthetic/releases/active';
    $newRoot = '/synthetic/releases/candidate';
    $old = syntheticConfiguration($oldRoot);
    $new = syntheticConfiguration($newRoot);
    $link = $newRoot.'/public/storage';
    switch ($case) {
        case 'same_target':
            break;
        case 'equivalent':
            // Preserve the existing target-value normalization as well.
            $new['filesystems']['links'][$link] = $newRoot.'/storage/app/public';
            break;
        case 'target':
            $new['filesystems']['links'][$link] = '/var/www/origin_wallet/storage/app/other';
            break;
        case 'missing':
            $new['filesystems']['links'] = [];
            break;
        case 'missing_field':
            unset($new['filesystems']['links']);
            break;
        case 'additional':
            $new['filesystems']['links'][$newRoot.'/public/additional'] = '/synthetic/other';
            break;
        case 'relative_key':
            $new['filesystems']['links'] = [$newRoot.'/public/downloads' => $new['filesystems']['links'][$link]];
            break;
        case 'root_prefix':
            $new['filesystems']['links'] = [$newRoot.'-neighbor/public/storage' => $new['filesystems']['links'][$link]];
            break;
        case 'collision_forward':
        case 'collision_reverse':
            $new['filesystems']['links']['{release}/public/storage'] = '/synthetic/other';
            if ($case === 'collision_reverse') {
                $new['filesystems']['links'] = array_reverse($new['filesystems']['links'], true);
            }
            break;
        case 'disk_value':
            $new['filesystems']['disks']['local']['driver'] = 'synthetic-other-driver';
            break;
        case 'disk_keys':
            $old['filesystems']['disks'] = [$oldRoot.'/local' => ['driver' => 'local']];
            $new['filesystems']['disks'] = [$newRoot.'/local' => ['driver' => 'local']];
            break;
        case 'other_link_map':
            $old['wallet']['links'] = [$oldRoot.'/public/storage' => '/synthetic/target'];
            $new['wallet']['links'] = [$newRoot.'/public/storage' => '/synthetic/target'];
            break;
        case 'app_key':
            $new['app']['key'] = 'synthetic-different-key';
            break;
        case 'database': case 'queue': case 'cache':
            $new[$case]['default'] = 'synthetic-different-policy';
            break;
        case 'wallet': case 'sgd_admission': case 'nium_synthetic':
            $new[$case]['enabled'] = false;
            break;
        case 'nium': case 'kyc':
            $new['services'][$case]['enabled'] = false;
            break;
        default:
            throw new RuntimeException('synthetic_unknown_case');
    }
    $oldSnapshot = syntheticSnapshot($old, $oldRoot);
    $newSnapshot = syntheticSnapshot($new, $newRoot);
    echo json_encode(['active' => $oldSnapshot, 'candidate' => $newSnapshot], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if (in_array($case, ['collision_forward', 'collision_reverse'], true)
        && $error instanceof RuntimeException && $error->getMessage() === 'validation_failed') {
        echo '{"refused":true}';
    } else {
        exit(1);
    }
}
'''


class FilesystemLinks(unittest.TestCase):
    def php_case(self, case):
        source = (LIB / 'validate_release.php').read_text()
        # Exact source boundaries fail if the helper layout changes; never run
        # its CLI entry, application bootstrap or boundedDatabase().
        definitions, marker, _ = source.partition('\ntry {\n    need($argc === 3);')
        self.assertTrue(bool(marker), 'filesystem_helper_boundary')
        _, marker, loops = source.partition('    $hashes = [];\n')
        self.assertTrue(bool(marker), 'filesystem_fingerprint_boundary')
        loops, marker, _ = loops.partition('    // Resolve effective proxy middleware')
        self.assertTrue(bool(marker), 'filesystem_fingerprint_boundary')
        driver = DRIVER.replace('__FINGERPRINT_LOOPS__', '    $hashes = [];\n' + loops)
        program = definitions + '\n$case = ' + json.dumps(case) + ';\n' + driver
        result = subprocess.run(['/usr/bin/php', '-d', 'display_errors=0', '-d', 'log_errors=0'],
            input=program.encode(), capture_output=True, env=safety.clean_environment(), timeout=15)
        self.assertTrue(result.returncode == 0 and result.stderr == b'', 'filesystem_php_result')
        return json.loads(result.stdout)

    def snapshots(self, case):
        result = self.php_case(case)
        old, new = fixtures.snapshot(), fixtures.snapshot()
        old.update(result['active'])
        new.update(result['candidate'])
        return old, new

    def incompatible(self, case):
        old, new = self.snapshots(case)
        with contextlib.redirect_stdout(io.StringIO()), self.assertRaises(safety.Refusal) as caught:
            controller.compare_snapshots(old, new, [])
        self.assertEqual(caught.exception.args, ('candidate_compatibility',))

    def test_filesystem_links_equivalent_release_maps_pass(self):
        for case in ('same_target', 'equivalent'):
            with self.subTest(case=case):
                old, new = self.snapshots(case)
                self.assertEqual(old['config']['filesystems'], new['config']['filesystems'])
                self.assertEqual(old['protected']['filesystems'], new['protected']['filesystems'])
                with contextlib.redirect_stdout(io.StringIO()):
                    controller.compare_snapshots(old, new, [])

    def test_filesystem_links_different_targets_fail(self):
        self.incompatible('target')

    def test_filesystem_links_missing_or_additional_fail(self):
        for case in ('missing', 'missing_field', 'additional', 'relative_key', 'root_prefix'):
            with self.subTest(case=case):
                self.incompatible(case)

    def test_filesystem_links_normalization_collisions_fail(self):
        for case in ('collision_forward', 'collision_reverse'):
            with self.subTest(case=case):
                self.assertEqual(self.php_case(case), {'refused': True})

    def test_filesystem_links_protected_comparisons_unchanged(self):
        for case in ('disk_value', 'disk_keys', 'other_link_map', 'app_key', 'database', 'queue',
                     'cache', 'wallet', 'sgd_admission', 'nium', 'kyc', 'nium_synthetic'):
            with self.subTest(case=case):
                self.incompatible(case)


def suite():
    return unittest.defaultTestLoader.loadTestsFromTestCase(FilesystemLinks)
