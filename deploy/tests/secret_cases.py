"""Real disposable Linux terminal tests. Synthetic input only; no workflow main."""
from __future__ import annotations

import fcntl
import hashlib
import os
from pathlib import Path
import pty
import select
import signal
import subprocess
import termios
import time
import unittest

import safety

LIB = Path(__file__).resolve().parent.parent / 'lib'
CANARY = b'SEC04_SYNTHETIC_CANARY_NO_REAL_CREDENTIAL'
PROMPT = b'SEC06 synthetic terminal input: '

# The synthetic secret itself travels only over the PTY (or the dedicated pipe
# in the missing-tty test). Only its expected digest is a process argument.
PROGRAM = r'''
import getpass, hashlib, os, signal, sys, termios
sys.path.insert(0, sys.argv[1])
import safety
mode, expected = sys.argv[2:4]
if len(sys.argv) == 5:
    os.close(int(sys.argv[4]))
safety.harden_process()
if mode == 'exception':
    def fail(signum, frame):
        raise RuntimeError('synthetic_terminal_exception')
    signal.signal(signal.SIGUSR1, fail)
if mode == 'echo_failure':
    def unavailable(*args):
        raise termios.error('synthetic_echo_control_failure')
    getpass.termios.tcsetattr = unavailable
try:
    value = safety.secret('SEC06 synthetic terminal input: ')
except EOFError:
    ok = mode == 'eof'
except safety.Refusal as error:
    ok = ((mode == 'interrupt' and error.args == ('interrupted',))
          or (mode in {'missing_tty', 'echo_failure'}
              and error.args == ('secret_terminal_unavailable',)))
except RuntimeError:
    ok = mode == 'exception'
except BaseException:
    ok = False
else:
    ok = mode == 'success' and type(value) is bytes and hashlib.sha256(value).hexdigest() == expected
    del value
sys.stdout.write('OK\n' if ok else 'FAIL\n')
sys.exit(0 if ok else 1)
'''


class TerminalSecrets(unittest.TestCase):
    def child_arguments(self, mode):
        return ['/usr/bin/python3', '-I', '-B', '-c', PROGRAM, str(LIB), mode,
                hashlib.sha256(CANARY).hexdigest()]

    def assert_private_result(self, proc, stdout, stderr, transcript=b''):
        # Fixed assertion text only; never render raw terminal/child buffers.
        self.assertTrue(CANARY not in transcript + stdout + stderr, 'terminal_secret_leak')
        self.assertTrue(proc.returncode == 0 and stdout == b'OK\n' and stderr == b'',
                        'terminal_child_result')

    def terminal_case(self, mode, *, interrupt=None):
        master, slave = pty.openpty()
        proc = None
        try:
            before = termios.tcgetattr(slave)
            self.assertTrue(bool(before[3] & termios.ECHO) and bool(before[3] & termios.ICANON),
                            'terminal_initial_attributes')
            def controlling_terminal():
                os.setsid()
                fcntl.ioctl(slave, termios.TIOCSCTTY, 0)
            proc = subprocess.Popen(self.child_arguments(mode) + [str(slave)],
                stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                env=safety.clean_environment(), pass_fds=(slave,), preexec_fn=controlling_terminal)
            transcript = bytearray()
            if mode != 'echo_failure':
                deadline = time.monotonic() + 10
                while PROMPT not in transcript:
                    remaining = deadline - time.monotonic()
                    self.assertTrue(remaining > 0, 'terminal_prompt_timeout')
                    ready, _, _ = select.select([master], [], [], max(0, remaining))
                    self.assertTrue(bool(ready), 'terminal_prompt_timeout')
                    block = os.read(master, 4096)
                    self.assertTrue(bool(block), 'terminal_prompt_closed')
                    transcript.extend(block)
                    self.assertTrue(len(transcript) <= 4096, 'terminal_output_limit')
                self.assertFalse(bool(termios.tcgetattr(slave)[3] & termios.ECHO),
                                 'terminal_echo_disabled')
                if mode == 'success':
                    os.write(master, CANARY + b'\n')
                elif mode == 'eof':
                    # Canonical terminal EOF, with the PTY still alive so its
                    # restored attributes can be inspected after the child exits.
                    eof = before[6][termios.VEOF]
                    os.write(master, bytes([eof]) if type(eof) is int else eof)
                else:
                    os.kill(proc.pid, interrupt)
            stdout, stderr = proc.communicate(timeout=10)
            while select.select([master], [], [], 0)[0]:
                block = os.read(master, 4096)
                if not block:
                    break
                transcript.extend(block)
                self.assertTrue(len(transcript) <= 4096, 'terminal_output_limit')
            self.assert_private_result(proc, stdout, stderr, bytes(transcript))
            if mode == 'success':
                self.assertTrue(bytes(transcript) in (PROMPT + b'\r\n', PROMPT + b'\n'),
                                'terminal_input_not_echoed')
            if mode == 'echo_failure':
                self.assertTrue(not transcript, 'terminal_fallback_prompt_absent')
            self.assertTrue(termios.tcgetattr(slave) == before, 'terminal_attributes_restored')
        finally:
            if proc is not None:
                if proc.poll() is None:
                    proc.kill()
                proc.communicate()
            os.close(slave)
            os.close(master)

    def test_terminal_secret_success_hidden_and_restored(self):
        self.terminal_case('success')

    def test_terminal_secret_eof_restores_echo(self):
        self.terminal_case('eof')

    def test_terminal_secret_interruption_restores_echo(self):
        for number in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
            with self.subTest(signal_number=int(number)):
                self.terminal_case('interrupt', interrupt=number)

    def test_terminal_secret_exception_restores_echo(self):
        self.terminal_case('exception', interrupt=signal.SIGUSR1)

    def test_terminal_secret_echo_control_failure_refuses(self):
        # Real PTY; only the inability to change attributes is injected. The
        # actual getpass fallback must be refused before any visible input.
        self.terminal_case('echo_failure')

    def test_terminal_secret_missing_controlling_terminal_refuses(self):
        proc = subprocess.Popen(self.child_arguments('missing_tty'), start_new_session=True,
            stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
            env=safety.clean_environment())
        try:
            stdout, stderr = proc.communicate(CANARY + b'\n', timeout=10)
            self.assert_private_result(proc, stdout, stderr)
        finally:
            if proc.poll() is None:
                proc.kill()
            proc.communicate()

    def test_terminal_secret_protected_descriptor_contract(self):
        with safety.secret_pipe(CANARY) as descriptor:
            value = safety.secret('unused synthetic prompt', descriptor)
            self.assertTrue(type(value) is bytes and value == CANARY, 'terminal_descriptor_value')
            os.fstat(descriptor)  # secret() borrows; its caller still owns it.
        with safety.secret_pipe(CANARY) as descriptor:
            os.fchmod(descriptor, 0o640)
            with self.assertRaises(safety.Refusal) as caught:
                safety.secret('unused synthetic prompt', descriptor)
            self.assertEqual(caught.exception.args, ('protected_pipe_required',))
        for payload in (b'\n', b'SYNTHETIC\x00INVALID\n'):
            with self.subTest(size=len(payload)):
                read_fd, write_fd = os.pipe2(os.O_CLOEXEC)
                try:
                    os.write(write_fd, payload)
                    with self.assertRaises(safety.Refusal) as caught:
                        safety.secret('unused synthetic prompt', read_fd)
                    self.assertEqual(caught.exception.args, ('secret_input_invalid',))
                finally:
                    os.close(write_fd)
                    os.close(read_fd)


def suite():
    return unittest.defaultTestLoader.loadTestsFromTestCase(TerminalSecrets)
