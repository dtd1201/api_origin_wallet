"""BF38.18D diagnostic regressions using existing unittest/Runner infrastructure.

Runner transport tests use real anonymous capture, protected pipes and Python
emitters at the PHP helper argv slot. They do not claim UID-drop/confinement
evidence. Wrapper tests mock only the child outcome; privileged helper/boundary
assertions remain in simple_cases, config_preparation_cases and namespace_cases.
"""
from __future__ import annotations

import contextlib
import io
from pathlib import Path
from types import SimpleNamespace
import unittest
from unittest.mock import Mock

import safety
import simple_workflow as simple

LIB = Path(__file__).resolve().parent.parent / 'lib'
CANARY = b'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL'
DOTENV_CODES = (
    'dotenv_invalid_input', 'dotenv_parser_alignment', 'dotenv_duplicate_variable',
    'dotenv_invalid_literal', 'dotenv_updated_value_mismatch', 'dotenv_unrelated_value_changed',
    'dotenv_invalid_runtime_user', 'dotenv_invalid_capture_descriptor',
    'dotenv_capture_write_failed', 'dotenv_unclassified',
)
HELPER_CODES = ('child_failed_update_dotenv', 'child_failed_build_config',
                'child_failed_validate_release', 'child_failed_decrypt_capture',
                'child_failed_encrypt_verified')

EMITTER = r'''
import os, sys
parts = []
while True:
    block = os.read(int(sys.argv[2]), 4096)
    if not block:
        break
    parts.append(block)
data = b''.join(parts)
if not data.endswith(b'\n'):
    sys.exit(99)
data = data[:-1]  # Remove ONLY secret_pipe's framing newline.
mode, stream = sys.argv[4], int(sys.argv[5])
if mode == 'exception':
    raise RuntimeError(data.decode('ascii'))
if mode == 'large':
    data = b'X' * (4 * 1024 * 1024 + 1)
for offset in range(0, len(data), 4096):
    os.write(stream, data[offset:offset + 4096])
sys.exit(int(sys.argv[3]))
'''


def marker(code):
    return ('SEC06_DIAGNOSTIC:' + code + '\n').encode('ascii')


class RunnerDiagnostics(unittest.TestCase):
    def emit(self, payload, *, helper='update_dotenv.php', code=1, capture=True,
             stream=1, mode='normal', extra=()):
        # Python's program occupies argv[4], leaving the expected helper tag in
        # argv[5], exactly where simple.php places its PHP helper path.
        with safety.secret_pipe(payload) as descriptor:
            argv = ['/usr/bin/python3', '-I', '-B', '-c', EMITTER,
                    LIB / helper, str(descriptor), str(code), mode, str(stream), *extra]
            return safety.Runner('landlock').run(argv, capture=capture,
                pass_fds=(descriptor,), timeout=15)

    def refused(self, payload, expected='child_failed', **kwargs):
        stdout, stderr = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(stdout), contextlib.redirect_stderr(stderr):
            with self.assertRaises(safety.Refusal) as caught:
                self.emit(payload, **kwargs)
        self.assertEqual(caught.exception.args, (expected,))
        self.assertEqual(stdout.getvalue(), '')
        self.assertEqual(stderr.getvalue(), '')
        self.assertNotIn(CANARY.decode(), repr(caught.exception))
        self.assertNotIn('SEC06_DIAGNOSTIC:', str(caught.exception))
        return caught.exception

    def test_diagnostic_exact_allowlisted_markers_are_refusal_codes(self):
        for diagnostic in DOTENV_CODES:
            with self.subTest(code=diagnostic):
                error = self.refused(marker(diagnostic), diagnostic)
                self.assertTrue(error.__suppress_context__)

    def test_diagnostic_unknown_and_malformed_markers_are_generic(self):
        allowed = marker('dotenv_duplicate_variable')
        for payload in [marker('dotenv_unknown'), b'SEC06_DIAGNOSTIC:\n',
                        allowed[:-1], allowed.replace(b'SEC06_', b'sec06_'),
                        allowed.replace(b':', b'='), b'\xff' + allowed,
                        allowed.replace(b'\n', b'\r\n')]:
            with self.subTest(length=len(payload)): self.refused(payload)

    def test_diagnostic_extra_content_and_multiple_markers_are_generic(self):
        allowed = marker('dotenv_duplicate_variable')
        for payload in [b' ' + allowed, allowed + b' ', allowed + b'\n', allowed + allowed,
                        CANARY + allowed, allowed + CANARY, b'exception: ' + allowed]:
            with self.subTest(length=len(payload)): self.refused(payload)

    def test_diagnostic_oversized_output_is_generic(self):
        allowed = marker('dotenv_duplicate_variable')
        for size in [128, 129, 1024]:
            payload = allowed + CANARY
            payload += b'X' * (size - len(payload))
            self.assertEqual(len(payload), size)
            with self.subTest(size=size): self.refused(payload)

    def test_diagnostic_unrelated_helpers_and_wrong_argument_slot_are_generic(self):
        allowed = marker('dotenv_invalid_literal')
        for helper in ['build_config.php', 'validate_release.php', 'encrypted_environment.php',
                       'not_update_dotenv.php', 'update_dotenv.php.other']:
            with self.subTest(helper=helper): self.refused(allowed, helper=helper)
        self.refused(allowed, helper='build_config.php', extra=(LIB / 'update_dotenv.php',))
        # Fewer than six arguments: no helper slot exists at all.
        program = 'import sys; sys.stdout.write("SEC06_DIAGNOSTIC:dotenv_invalid_literal\\n"); sys.exit(1)'
        with self.assertRaises(safety.Refusal) as caught:
            safety.Runner('landlock').run(['/usr/bin/python3', '-I', '-B', '-c', program], capture=True)
        self.assertEqual(caught.exception.args, ('child_failed',))

    def test_diagnostic_only_nonzero_capture_is_classified(self):
        allowed = marker('dotenv_invalid_input')
        self.assertEqual(self.emit(allowed, code=0), allowed)
        self.assertEqual(self.emit(allowed, code=0, capture=False), b'')
        self.refused(allowed, capture=False)
        self.refused(allowed, stream=2)  # stderr is discarded, not parsed as a marker.
        self.refused(allowed, 'dotenv_invalid_input', code=7)

    def test_diagnostic_raw_exception_and_subprocess_text_are_suppressed(self):
        self.refused(CANARY, mode='exception')
        self.refused(b'RuntimeError: ' + CANARY)

    def test_diagnostic_success_capture_limit_remains_enforced(self):
        self.refused(b'synthetic-trigger', 'child_output_limit', mode='large', code=0)


class SimpleHelperErrors(unittest.TestCase):
    def fixture(self, failure):
        settings = SimpleNamespace(uid=1001, php=Path('/synthetic/php'), backend='landlock',
            data={'runtime_environment': {'TRUSTED_PROXIES': '127.0.0.1'}})
        runner = Mock(spec=safety.Runner)
        runner.backend = settings.backend
        runner.run.side_effect = failure
        return settings, runner

    def invoke(self, helper, arguments, failure):
        settings, runner = self.fixture(failure)
        caches = {'APP_CONFIG_CACHE': '/synthetic/ram/cache/config.php'}
        cwd = Path('/synthetic/candidate')
        writes = (Path('/synthetic/ram/cache'),)
        stdout, stderr = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(stdout), contextlib.redirect_stderr(stderr):
            with self.assertRaises(type(failure)) as caught:
                simple.php(settings, runner, helper, arguments, cwd=cwd, caches=caches,
                           capture=True, pass_fds=(37,), writes=writes)
        runner.run.assert_called_once_with([
            settings.php, '-d', 'display_errors=0', '-d', 'log_errors=0', simple.LIB / helper, *arguments],
            uid=settings.uid, cwd=cwd, extra={**settings.data['runtime_environment'], **caches},
            timeout=120, capture=True, pass_fds=(37,), write_roots=list(writes))
        self.assertEqual(stdout.getvalue(), '')
        self.assertEqual(stderr.getvalue(), '')
        return caught.exception

    def test_helper_error_generic_child_failures_map_to_exact_codes(self):
        for helper, arguments, expected in [
            ('update_dotenv.php', [], 'child_failed_update_dotenv'),
            ('build_config.php', [], 'child_failed_build_config'),
            ('validate_release.php', [], 'child_failed_validate_release'),
            ('encrypted_environment.php', ['decrypt-capture'], 'child_failed_decrypt_capture'),
            ('encrypted_environment.php', ['encrypt-verified'], 'child_failed_encrypt_verified'),
        ]:
            with self.subTest(helper=helper, operation=arguments):
                error = self.invoke(helper, arguments, safety.Refusal('child_failed'))
                self.assertEqual(error.args, (expected,))
                self.assertEqual(simple.safe_error(error), expected)
                self.assertTrue(error.__suppress_context__)

    def test_helper_error_classified_dotenv_failures_preserved(self):
        for code in DOTENV_CODES:
            original = safety.Refusal(code)
            with self.subTest(code=code):
                error = self.invoke('update_dotenv.php', [], original)
                self.assertIs(error, original)
                self.assertEqual(simple.safe_error(error), code)

    def test_helper_error_unknown_helpers_and_encryption_operations_stay_generic(self):
        for helper, arguments in [('unknown_helper.php', []), ('encrypted_environment.php', []),
                                  ('encrypted_environment.php', ['unknown']),
                                  ('encrypted_environment.php', ['decrypt']),
                                  ('encrypted_environment.php', ['decrypt-capture-extra'])]:
            with self.subTest(helper=helper, operation=arguments):
                error = self.invoke(helper, arguments, safety.Refusal('child_failed'))
                self.assertEqual(error.args, ('child_failed',))

    def test_helper_error_safe_allowlist_accepts_only_fixed_codes(self):
        for code in DOTENV_CODES + HELPER_CODES:
            with self.subTest(code=code):
                self.assertIn(code, simple.ERRORS)
                self.assertEqual(simple.safe_error(safety.Refusal(code)), code)
        for error in [safety.Refusal('dotenv_unknown'), safety.Refusal('child_failed', CANARY),
                      safety.Refusal('dotenv_invalid_literal ' + CANARY.decode()),
                      safety.Refusal('SEC06_DIAGNOSTIC:dotenv_invalid_literal\n'),
                      ValueError(CANARY), RuntimeError(CANARY)]:
            result = simple.safe_error(error)
            self.assertEqual(result, 'operation_failed')
            self.assertNotIn(CANARY.decode(), result)

    def test_helper_error_unclassified_exceptions_are_not_diagnostic_messages(self):
        for original in [safety.Refusal('child_failed extra ' + CANARY.decode()), ValueError(CANARY)]:
            error = self.invoke('update_dotenv.php', [], original)
            self.assertIs(error, original)
            self.assertEqual(simple.safe_error(error), 'operation_failed')

    def test_helper_error_runtime_user_and_backend_guards_precede_child(self):
        for uid, backend in [(0, 'landlock'), (1001, 'mount_namespace')]:
            settings, runner = self.fixture(safety.Refusal('child_failed'))
            settings.uid, runner.backend = uid, backend
            with self.subTest(uid=uid, backend=backend), self.assertRaises(safety.Refusal) as caught:
                simple.php(settings, runner, 'update_dotenv.php', [], cwd=Path('/synthetic/candidate'))
            self.assertEqual(caught.exception.args, ('simple_settings',))
            runner.run.assert_not_called()


def suite():
    selected = unittest.TestSuite()
    for cls in (RunnerDiagnostics, SimpleHelperErrors):
        selected.addTests(unittest.defaultTestLoader.loadTestsFromTestCase(cls))
    return selected
