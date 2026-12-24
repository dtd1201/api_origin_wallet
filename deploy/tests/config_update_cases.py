"""SEC06B pure PHP/dotenv and fingerprint tests. No app, DB, mounts or real secrets.

This module's unprivileged entrypoint is deliberately NOT confinement evidence.
The complete privileged harness also registers suite().
"""
from __future__ import annotations

import base64
import argparse
import contextlib
import copy
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

sys.dont_write_bytecode = True
HERE = Path(__file__).resolve().parent
LIB = HERE.parent / 'lib'
REPO = HERE.parent.parent
sys.path[:0] = [str(LIB), str(HERE)]

import configuration_update as update
import controller
import fixtures
import safety
import simple_workflow as simple

CANARY = 'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL'
POPULATION = 'nium_standard_usd_swift.population_enabled'
AUTHORIZATION = 'nium_standard_usd_swift.population_authorization'
POLICY = {'NIUM_STANDARD_USD_SWIFT_POPULATION_ENABLED': POPULATION,
          'NIUM_STANDARD_USD_SWIFT_POPULATION_AUTHORIZATION_JSON': AUTHORIZATION}
SYNTHETIC_AUTH = {'schema_version': 3, 'mode': 'PERMANENT_POPULATION', 'population': 'ALL_ELIGIBLE',
    'wallet_debit_model': 'PRINCIPAL_ONLY', 'fee_policy_basis': 'BUSINESS_OWNER_APPROVED',
    'provider_fee_applicability': 'CUSTOMER_SPECIFIC_ASSIGNMENT_UNVERIFIED',
    'approved_by': 'SYNTHETIC_TEST_ONLY', 'reference': CANARY}


def php(program):
    with tempfile.TemporaryDirectory(prefix='sec06b-pure-') as directory:
        result = subprocess.run(['/usr/bin/php', '-d', 'display_errors=0', '-d', 'log_errors=0'],
            input=program.encode(), cwd=directory, capture_output=True, env=safety.clean_environment(), timeout=15)
        if list(Path(directory).iterdir()):
            raise AssertionError('unexpected_persistent_php_output')
    if result.returncode != 0 or result.stderr:
        raise AssertionError('private_php_test_failed')
    return json.loads(result.stdout)


def php_data(value):
    # Synthetic data only; transported on stdin, never argv or persistent files.
    return "json_decode(base64_decode('" + base64.b64encode(json.dumps(value).encode()).decode() + "'), true, 64, JSON_THROW_ON_ERROR)"


def definitions():
    source = (LIB / 'validate_release.php').read_text()
    functions, marker, _ = source.partition('\ntry {\n    need($argc === 3);')
    if not marker:
        raise AssertionError('snapshot_function_boundary')
    _, marker, loops = source.partition('    $hashes = [];\n')
    if not marker:
        raise AssertionError('snapshot_loop_boundary')
    loops, marker, _ = loops.partition('    // Resolve effective proxy middleware')
    if not marker:
        raise AssertionError('snapshot_loop_boundary')
    return functions, '    $hashes = [];\n' + loops


def configurations():
    old = {'app': {'key': 'synthetic-app-key', 'previous_keys': [], 'cipher': 'AES-256-CBC'},
        'database': {'default': 'pgsql'}, 'queue': {'default': 'database'},
        'cache': {'default': 'database'}, 'filesystems': {'links': {}}, 'wallet': {'enabled': True},
        'sgd_admission': {'enabled': True}, 'services': {'nium': {'key': CANARY}, 'kyc': {'enabled': True}},
        'nium_standard_usd_swift': {'enabled': True, 'authorization': {'schema_version': 2, 'reference': CANARY},
                                    'corridor_valid_seconds': 3600}}
    new = copy.deepcopy(old)
    new['nium_standard_usd_swift'].update(population_enabled=True, population_authorization=SYNTHETIC_AUTH)
    return old, new


def snapshots(old=None, new=None, paths=None, effective=None):
    if old is None:
        old, new = configurations()
    paths = paths or [POPULATION, AUTHORIZATION]
    functions, loops = definitions()
    driver = '''
function testSnapshot(array $config, string $root, array $paths, ?array $effective): array {
    $app = ['config' => new class($effective ?? $config) {
        public function __construct(private array $config) {}
        public function get(string $path): mixed {
            $v = $this->config;
            foreach (explode('.', $path) as $part) $v = is_array($v) ? ($v[$part] ?? null) : null;
            return $v;
        }
    }];
__LOOPS__
    return ['config' => $hashes, 'protected' => $protected,
        'reviewed_config' => reviewedConfiguration($config, $root, $paths, $hashes, $protected, $effective)];
}
'''.replace('__LOOPS__', loops)
    effective = effective or [None, None]
    result = php(functions + '\n' + driver + '\n$data = ' + php_data([old, new, paths, effective]) + ''';
echo json_encode([testSnapshot($data[0], '/synthetic/active', $data[2], $data[3][0]),
                  testSnapshot($data[1], '/synthetic/candidate', $data[2], $data[3][1])], JSON_THROW_ON_ERROR);
''')
    a, b = fixtures.snapshot(), fixtures.snapshot()
    a.update(result[0]); b.update(result[1])
    changes = [{'key': p, 'from_present': a['reviewed_config']['values'][p]['present'],
        'from_sha256': a['reviewed_config']['values'][p]['sha256'],
        'to_present': b['reviewed_config']['values'][p]['present'],
        'to_sha256': b['reviewed_config']['values'][p]['sha256'], 'approval': 'SYNTHETIC-SEC06B'} for p in paths]
    return a, b, changes


def contract(changes):
    return {'schema': 'sec06.config-update.v1', 'active_identity': 'a' * 64, 'package_sha256': 'b' * 64,
        'updates': {list(POLICY)[0]: 'true', list(POLICY)[1]: json.dumps(SYNTHETIC_AUTH)},
        'reviewed_changes': changes}


class ConfigurationUpdates(unittest.TestCase):
    def compare(self, a, b, changes):
        with contextlib.redirect_stdout(io.StringIO()):
            controller.compare_snapshots(a, b, changes)

    def rejected(self, a, b, changes):
        with self.assertRaises(safety.Refusal):
            self.compare(a, b, changes)

    def test_config_exact_private_contract_and_value_free_receipt(self):
        a, b, changes = snapshots()
        data = contract(changes)
        raw = json.dumps(data).encode()
        receipt = update.read_contract(data, raw, POLICY, 'a' * 64, 'b' * 64)
        self.assertEqual(receipt['sha256'], hashlib.sha256(raw).hexdigest())
        self.assertNotIn(CANARY, json.dumps(receipt))
        self.assertNotIn('updates', receipt)
        self.assertEqual(update.check_receipt(receipt, POLICY, 'a' * 64, 'b' * 64), changes)
        self.compare(a, b, changes)

    def test_config_update_release_package_and_settings_bindings(self):
        _, _, changes = snapshots()
        data = contract(changes)
        for active, package, policy in [('c' * 64, 'b' * 64, POLICY),
                                       ('a' * 64, 'c' * 64, POLICY), ('a' * 64, 'b' * 64, {})]:
            with self.subTest(case=(active[0], package[0], len(policy))), self.assertRaises(safety.Refusal):
                update.read_contract(data, json.dumps(data).encode(), policy, active, package)

    def test_config_invalid_input_and_duplicate_json_keys(self):
        _, _, changes = snapshots()
        original = contract(changes)
        cases = []
        for field, value in [('schema', 'invalid'), ('extra', CANARY), ('updates', {}),
                             ('reviewed_changes', changes + changes[:1])]:
            data = copy.deepcopy(original); data[field] = value; cases.append(data)
        for value in [None, False, 'bad\nvalue', 'bad\x00value', 'x' * 65537]:
            data = copy.deepcopy(original); data['updates'][list(POLICY)[0]] = value; cases.append(data)
        data = copy.deepcopy(original); data['updates']['UNREVIEWED'] = CANARY; cases.append(data)
        data = copy.deepcopy(original); data['reviewed_changes'][0]['approval'] = ''; cases.append(data)
        data = copy.deepcopy(original); data['reviewed_changes'][0]['key'] = 'nium_standard_usd_swift.*'; cases.append(data)
        data = copy.deepcopy(original); data['reviewed_changes'][0]['from_sha256'] = '1' * 64; cases.append(data)
        for i, data in enumerate(cases):
            with self.subTest(case=i), self.assertRaises(safety.Refusal):
                update.read_contract(data, b'synthetic', POLICY, 'a' * 64, 'b' * 64)
        with self.assertRaises(safety.Refusal):
            json.loads('{"outer":{"same":1,"same":2}}', object_pairs_hook=safety.unique_object)

    def test_config_infrastructure_credentials_and_overlaps_cannot_be_opted_in(self):
        for name, path in [('APP_KEY', 'app.key'), ('DB_PASSWORD', 'other.password'),
                           ('NIUM_API_KEY', 'other.value'), ('OTHER', 'services.nium.base_url'),
                           ('OTHER', 'database.connections.pgsql'), ('OTHER', 'app.cipher')]:
            with self.subTest(name=name, path=path), self.assertRaises(safety.Refusal):
                update.policy({name: path})
        for paths in [[POPULATION, POPULATION], ['nium_standard_usd_swift', POPULATION],
                      ['other.value', 'other.value.child']]:
            with self.assertRaises(safety.Refusal):
                update.configuration_paths(paths)

    def test_config_unapproved_protected_changes_and_v2_fail(self):
        a, b, changes = snapshots()
        self.rejected(a, b, [])
        for path in [('nium_standard_usd_swift', 'authorization'), ('nium_standard_usd_swift', 'enabled'),
                     ('nium_standard_usd_swift', 'corridor_valid_seconds'), ('app', 'key'), ('database', 'default'),
                     ('services', 'nium'), ('wallet', 'enabled')]:
            old, new = configurations(); new[path[0]][path[1]] = 'synthetic-unreviewed'
            aa, bb, _ = snapshots(old, new)
            with self.subTest(path=path): self.rejected(aa, bb, changes)
        for key in ['proxy', 'routing', 'schema', 'schedule', 'php', 'queue_database', 'persistent_cache']:
            bad = copy.deepcopy(b); bad[key] = False
            with self.subTest(key=key): self.rejected(a, bad, changes)

    def test_config_missing_null_false_are_distinct(self):
        old, new = configurations()
        seen = []
        for present, value in [(False, None), (True, None), (True, False)]:
            baseline = copy.deepcopy(old)
            if present: baseline['nium_standard_usd_swift']['population_enabled'] = value
            a, b, changes = snapshots(baseline, new)
            seen.append(a['reviewed_config']['values'][POPULATION])
            self.compare(a, b, changes)
        self.assertEqual(len({json.dumps(v, sort_keys=True) for v in seen}), 3)
        a, b, changes = snapshots(old, new)
        changes[0]['from_present'] = True; changes[0]['from_sha256'] = hashlib.sha256(b'null').hexdigest()
        self.rejected(a, b, changes)

    def test_config_effective_unreviewed_protected_values_remain_compared(self):
        old, new = configurations()
        for section, name in [('services', 'nium'), ('wallet', 'enabled'), ('app', 'key')]:
            effective = copy.deepcopy(new)
            effective[section][name] = 'synthetic-bootstrap-change'
            a, b, changes = snapshots(old, new, effective=[old, effective])
            with self.subTest(section=section): self.rejected(a, b, changes)

    def test_config_effective_reviewed_leaf_must_match_cached_value(self):
        _, new = configurations()
        effective = copy.deepcopy(new)
        effective['nium_standard_usd_swift']['population_enabled'] = False
        functions, _ = definitions()
        program = functions + '\n$data = ' + php_data([new, effective, [POPULATION]]) + ''';
try {
    reviewedConfiguration($data[0], '/synthetic/candidate', $data[2], [], [], $data[1]);
    echo '{"refused":false}';
} catch (RuntimeException) { echo '{"refused":true}'; }
'''
        self.assertEqual(php(program), {'refused': True})

    def test_config_inexact_duplicate_noop_and_wildcard_approvals_fail(self):
        a, b, changes = snapshots()
        variants = [changes[:1], changes + changes[:1]]
        for field, value in [('key', 'nium_standard_usd_swift.*'), ('to_sha256', '0' * 64),
                             ('from_present', 0), ('to_sha256', None), ('approval', '')]:
            bad = copy.deepcopy(changes); bad[0][field] = value; variants.append(bad)
        for i, bad in enumerate(variants):
            with self.subTest(case=i): self.rejected(a, b, bad)
        self.rejected(a, a, changes)
        b['reviewed_config']['paths'] = [POPULATION]
        self.rejected(a, b, changes)

    def dotenv(self, plain, updates, *, valid=True, encrypt=False, error=None,
               expected_text=None, expected_values=None):
        program = '<?php require ' + json.dumps(str(REPO / 'vendor/autoload.php')) + '; require ' + json.dumps(str(LIB / 'update_dotenv.php')) + ';\n'
        program += '$data = ' + php_data([plain, updates, valid, encrypt, error, expected_text, expected_values]) + ''';
try {
    $failure = null;
    try { $result = updateDotenv($data[0], $data[1]); }
    catch (Throwable $error) { $failure = $error; }
    if (!$data[2]) {
        needValue($failure !== null);
        if ($data[4] !== null) {
            needValue(get_class($failure) === RuntimeException::class);
            needValue($failure->getMessage() === $data[4]);
        }
        echo '{"ok":true}';
        exit(0);
    }
    needValue($failure === null);
    $values = Dotenv\\Dotenv::parse($result);
    foreach ($data[1] as $k => $v) needValue($values[$k] === $v);
    if ($data[5] !== null) needValue($result === $data[5]);
    if ($data[6] !== null) {
        foreach ($data[6] as $k => $v) {
            needValue(array_key_exists($k, $values) && $values[$k] === $v);
        }
    }
    if ($data[3]) {
        $key = str_repeat('S', 32);
        $e = new Illuminate\\Encryption\\Encrypter($key, 'AES-256-CBC');
        $encrypted = $e->encrypt($result);
        needValue($e->decrypt($encrypted) === $result);
        $bad = new Illuminate\\Encryption\\Encrypter(str_repeat('W', 32), 'AES-256-CBC');
        try { $bad->decrypt($encrypted); throw new LogicException('incorrect_key_accepted'); }
        catch (Illuminate\\Contracts\\Encryption\\DecryptException) {}
    }
    echo '{"ok":true}';
} catch (Throwable) { echo '{"ok":false}'; }
function needValue(bool $ok): void { if (!$ok) throw new RuntimeException('test_values'); }
'''
        self.assertEqual(php(program), {'ok': True}, 'dotenv_contract')

    def test_config_dotenv_json_quoting_escaping_and_encrypted_roundtrip(self):
        plain = 'APP_KEY=synthetic-key\nBASE=unchanged\nLINK="${BASE}/fixed"\nAUTH=old\nV2=unchanged\n'
        for value in [json.dumps(SYNTHETIC_AUTH), 'quotes " and \' and \\ and ${BASE}', '', 'false', '(null)',
                      'unicode Việt Nam', '# shell $(touch /never-execute) `false`']:
            with self.subTest(length=len(value)): self.dotenv(plain, {'AUTH': value}, encrypt=True)

    def test_config_dotenv_indirect_interpolation_changes_rejected(self):
        self.dotenv('BASE=old\nDEPENDANT="${BASE}/tail"\n', {'BASE': 'new'}, valid=False,
                    error='dotenv_unrelated_value_changed')
        self.dotenv('BASE=old\nDEPENDANT="${BASE}/tail"\n', {'BASE': 'new', 'DEPENDANT': 'new/tail'})
        self.dotenv('BASE=old\nDEPENDANT=\'${BASE}/literal\'\n', {'BASE': 'new'})

    def test_config_dotenv_duplicate_malformed_and_control_input_rejected(self):
        cases = [('A=first\nA=second\n', 'dotenv_duplicate_variable'),
                 ('A="unterminated\n', 'dotenv_parser_alignment'), ('bad key=value\n', None),
                 ('_SEC06_UPDATE_EOF_=collision\n', 'dotenv_duplicate_variable'),
                 ('A=bad\x00value\n', 'dotenv_invalid_input')]
        for text, error in cases:
            with self.subTest(length=len(text)):
                self.dotenv(text, {'A': 'new'}, valid=False, error=error)
        for values in [{'A': 'bad\nvalue'}, {'A': False}, {'bad key': 'value'}, {}]:
            self.dotenv('A=old\n', values, valid=False,
                        error='dotenv_invalid_input' if not values else 'dotenv_invalid_literal')

    def test_config_dotenv_unrelated_duplicates_accepted_and_preserved(self):
        declarations = 'DUP=first\nDUP=second\n'
        self.dotenv(declarations + 'TARGET=old\n', {'TARGET': 'new'},
                    expected_text=declarations + 'TARGET="new"\n',
                    expected_values={'DUP': 'second', 'TARGET': 'new'})
        identical = 'DUP=same\nDUP=same\n'
        self.dotenv(identical + 'TARGET=old\n', {'TARGET': 'new'},
                    expected_text=identical + 'TARGET="new"\n', expected_values={'DUP': 'same'})

    def test_config_dotenv_duplicate_order_and_resolved_unrelated_values_preserved(self):
        declarations = ('DUP=first\nEARLY="${DUP}/early"\nexport DUP=second\n'
                        'LATE="${DUP}/late"\nLITERAL=\'${DUP}/literal\'\nUNASSIGNED\n')
        self.dotenv(declarations + 'TARGET=old\n', {'TARGET': 'new'},
                    expected_text=declarations + 'TARGET="new"\n',
                    expected_values={'DUP': 'second', 'EARLY': 'first/early', 'LATE': 'second/late',
                                     'LITERAL': '${DUP}/literal', 'UNASSIGNED': None})

    def test_config_dotenv_new_literal_added_with_unrelated_duplicates(self):
        declarations = 'DUP=first\nDUP=second\nUNCHANGED="${DUP}/tail"\n'
        value = 'literal ${DUP} "quoted" \\ suffix'
        self.dotenv(declarations, {'NEW': value}, expected_values={
            'DUP': 'second', 'UNCHANGED': 'second/tail', 'NEW': value})

    def test_config_dotenv_updated_duplicates_rejected_exactly(self):
        for declarations in ['TARGET=first\nTARGET=second\n', 'TARGET=same\nTARGET=same\n',
                             'export TARGET=first\nTARGET=second\n']:
            with self.subTest(length=len(declarations)):
                self.dotenv('DUP=first\nDUP=second\n' + declarations, {'TARGET': 'new'},
                            valid=False, error='dotenv_duplicate_variable')

    def test_config_dotenv_duplicates_do_not_allow_indirect_value_changes(self):
        self.dotenv('DUP=first\nDUP=second\nBASE=old\nUNRELATED="${BASE}/tail"\n',
                    {'BASE': 'new'}, valid=False, error='dotenv_unrelated_value_changed')

    def test_config_dotenv_updated_value_mismatch_guard(self):
        # Targeted Loader-result fault injection, in a separate PHP process.
        # Real Parser/Loader/repository still parse both documents; only the
        # second resolved TARGET value is removed/substituted. Normal parser,
        # quoting and literal integrity tests above remain real and unchanged.
        for mode in ['missing', 'different']:
            program = '''<?php
namespace Dotenv {
    class Dotenv {
        private static int $calls = 0;
        public static string $mode;
        public static function parse(string $text): array {
            $repository = \\Dotenv\\Repository\\RepositoryBuilder::createWithNoAdapters()
                ->addAdapter(\\Dotenv\\Repository\\Adapter\\ArrayAdapter::class)->make();
            $values = (new \\Dotenv\\Loader\\Loader)->load($repository, (new \\Dotenv\\Parser\\Parser)->parse($text));
            if (++self::$calls === 2) {
                if (self::$mode === 'missing') unset($values['TARGET']);
                else $values['TARGET'] = 'synthetic-substituted-literal';
            }
            return $values;
        }
    }
}
namespace {
'''
            program += 'require ' + json.dumps(str(REPO / 'vendor/autoload.php')) + ';\n'
            program += 'require ' + json.dumps(str(LIB / 'update_dotenv.php')) + ';\n'
            program += 'Dotenv\\Dotenv::$mode = ' + json.dumps(mode) + ''';
    try {
        updateDotenv("TARGET=old\\n", ['TARGET' => 'requested-literal']);
        echo '{"refused":false}';
    } catch (Throwable $error) {
        echo json_encode(['refused' => get_class($error) === RuntimeException::class
            && $error->getMessage() === 'dotenv_updated_value_mismatch']);
    }
}
'''
            with self.subTest(mode=mode):
                self.assertEqual(php(program), {'refused': True}, 'updated_literal_mismatch_guard')

    def test_config_dotenv_multiline_and_unassigned_values_preserved(self):
        self.dotenv('MULTI="line one\nline two"\nUNASSIGNED\nA=old\n', {'A': 'new'})
        self.dotenv('A=old\nUNRELATED="${MISSING}/tail"\n', {'NEW': 'literal'})

    def test_config_fresh_comparator_process_without_key(self):
        a, b, changes = snapshots()
        program = "import json,sys; sys.path.insert(0,sys.argv[1]); import controller; a,b,c=json.load(sys.stdin); controller.compare_snapshots(a,b,c)"
        result = subprocess.run(['/usr/bin/python3', '-I', '-B', '-c', program, str(LIB)],
            input=json.dumps([a, b, changes]).encode(), capture_output=True,
            env=safety.clean_environment(), timeout=15)
        self.assertTrue(result.returncode == 0 and b'FAIL' not in result.stdout and not result.stderr)
        self.assertNotIn(CANARY.encode(), result.stdout + result.stderr)

    def test_config_cli_capture_requires_protected_output_before_input(self):
        for helper, args in [('update_dotenv.php', ['/not-read', '/not-read', '/not-read']),
                             ('encrypted_environment.php', ['encrypt-verified', '/not-read', '/not-read', '-', '3', 'AES-256-CBC'])]:
            result = subprocess.run(['/usr/bin/php', str(LIB / helper), *args], capture_output=True,
                env=safety.clean_environment(), timeout=15)
            self.assertTrue(result.returncode != 0 and not result.stdout)
            self.assertNotIn(CANARY.encode(), result.stderr)

    def test_config_source_only_snapshot_compatibility(self):
        a, _, _ = snapshots()
        self.compare(a, copy.deepcopy(a), [])
        self.assertEqual(simple.parser().parse_args(['prepare', '--settings', '/private/settings',
            '--operation-id', 'synthetic']).mode, None)


def suite():
    import diagnostic_cases
    selected = unittest.defaultTestLoader.loadTestsFromTestCase(ConfigurationUpdates)
    selected.addTests(diagnostic_cases.suite())
    return selected


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--existing-pure', action='store_true',
                        help='also run 23 existing tests that need no privileged ownership or mounts')
    args = parser.parse_args()
    # Never emit exception text or raw PHP buffers containing fixture values.
    captured = io.StringIO()
    class PrivateResult(unittest.TextTestResult):
        def _exc_info_to_string(self, err, test):
            return 'private_test_failure'
    with contextlib.redirect_stdout(captured), contextlib.redirect_stderr(captured), contextlib.ExitStack() as stack:
        selected = suite()
        if args.existing_pure:
            import importlib.util
            spec = importlib.util.spec_from_file_location('sec06_existing_tests', HERE / 'run.py')
            old = importlib.util.module_from_spec(spec)
            sys.modules[spec.name] = old
            spec.loader.exec_module(old)
            old.WORKSPACE = Path(stack.enter_context(tempfile.TemporaryDirectory(prefix='sec06b-existing-')))
            for cls in (old.SourceSyntax, old.ArchiveGuards, old.ConfigurationGates):
                selected.addTests(unittest.defaultTestLoader.loadTestsFromTestCase(cls))
            selected.addTests(old.filesystem_cases.suite())
            selected.addTests(old.secret_cases.suite())
        result = unittest.TextTestRunner(stream=captured, verbosity=2, resultclass=PrivateResult).run(selected)
    for case, _ in result.errors + result.failures:
        print('FAIL ' + case.id())
    leaked = CANARY in captured.getvalue()
    print(('FAIL' if leaked else 'PASS') + ' synthetic_secret_leakage_detection')
    print(f'SEC06B pure tests: {result.testsRun}; failures: {len(result.errors) + len(result.failures)}')
    print('PRIVILEGED_RUNTIME not_exercised')
    return 0 if result.wasSuccessful() and not result.skipped and not leaked else 1


if __name__ == '__main__':
    sys.exit(main())
