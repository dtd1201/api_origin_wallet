<?php

declare(strict_types=1);

// Invoked only by the deployment controller. No Artisan bootstrap and no key output.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
set_error_handler(static function (): never { throw new RuntimeException('environment_operation'); });

function privateWrite(string $path, string $bytes): void
{
    $handle = fopen($path, 'xb');
    if ($handle === false) {
        throw new RuntimeException('exclusive_output_required');
    }
    try {
        for ($offset = 0; $offset < strlen($bytes);) {
            $written = fwrite($handle, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('write_failed');
            }
            $offset += $written;
        }
        fflush($handle);
        fsync($handle);
    } finally {
        fclose($handle);
    }
}

function protectedRamPath(string $path): void
{
    $parent = realpath(dirname($path));
    if ($parent === false || $parent !== dirname($path) || (fileperms($parent) & 0077) !== 0) {
        throw new RuntimeException('private_directory_required');
    }
    $longest = -1;
    $type = '';
    foreach (file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES) as $line) {
        [$left, $right] = explode(' - ', $line, 2);
        $fields = explode(' ', $left);
        $mount = preg_replace_callback('/\\\\([0-7]{3})/', static fn ($m) => chr(octdec($m[1])), $fields[4]);
        if (($parent === $mount || str_starts_with($parent, rtrim($mount, '/').'/')) && strlen($mount) > $longest) {
            $longest = strlen($mount);
            $type = explode(' ', $right)[0];
        }
    }
    if ($type !== 'tmpfs') {
        throw new RuntimeException('tmpfs_required');
    }
}

try {
    if ($argc !== 7 || ! in_array($argv[1], ['decrypt', 'decrypt-capture', 'encrypt-verified'], true)) {
        throw new RuntimeException('arguments');
    }
    [$program, $operation, $vendorRoot, $input, $output, $descriptor, $cipher] = $argv;
    $capture = $operation === 'decrypt-capture' || ($operation === 'encrypt-verified' && $output === '-');
    if ($capture) {
        // The launcher owns this anonymous output FD and verifies tmpfs before
        // materializing its contents. No procfs or writable filesystem needed.
        $out = fstat(STDOUT);
        if (! function_exists('posix_geteuid') || posix_geteuid() === 0
            || $output !== '-' || ($out['mode'] & 0170000) !== 0100000
            || ($out['mode'] & 0777) !== 0600 || $out['uid'] !== 0 || $out['nlink'] !== 0) {
            throw new RuntimeException('private_capture_required');
        }
    } else {
        protectedRamPath($operation === 'decrypt' ? $output : $input);
    }
    if (! ctype_digit($descriptor) || (int) $descriptor < 3 || is_link($input) || is_link($output)) {
        throw new RuntimeException('protected_input');
    }
    $pipe = fopen('php://fd/'.$descriptor, 'rb');
    $info = fstat($pipe);
    if (($info['mode'] & 0170000) !== 0010000) {
        throw new RuntimeException('pipe_required');
    }
    $encoded = rtrim((string) fgets($pipe, 4098), "\r\n");
    fclose($pipe);
    $key = str_starts_with($encoded, 'base64:') ? base64_decode(substr($encoded, 7), true) : $encoded;
    if (! is_string($key) || $key === '') {
        throw new RuntimeException('key_required');
    }
    require $vendorRoot.'/vendor/autoload.php';
    $encrypter = new Illuminate\Encryption\Encrypter($key, $cipher);
    $contents = file_get_contents($input);
    if ($operation === 'encrypt-verified') {
        $encrypted = $encrypter->encrypt($contents);
        if (! hash_equals($contents, $encrypter->decrypt($encrypted))) {
            throw new RuntimeException('roundtrip_failed');
        }
        if ($capture) {
            // The controller owns the anonymous output and publishes ciphertext
            // exclusively to the candidate. No procfs lookup or child write root.
            for ($offset = 0; $offset < strlen($encrypted);) {
                $written = fwrite(STDOUT, substr($encrypted, $offset));
                if ($written === false || $written === 0) throw new RuntimeException('capture_failed');
                $offset += $written;
            }
            fflush(STDOUT);
        } else {
            privateWrite($output, $encrypted);
            if (! hash_equals($contents, $encrypter->decrypt(file_get_contents($output)))) {
                unlink($output);
                throw new RuntimeException('persisted_roundtrip_failed');
            }
        }
    } else {
        // Match Laravel's opaque and --readable environment formats.
        if (Illuminate\Encryption\Encrypter::appearsEncrypted($contents)) {
            $plain = $encrypter->decrypt($contents);
        } else {
            $plain = '';
            foreach (Dotenv\Parser\Lines::process(preg_split('/\r\n|\r|\n/', $contents)) as $entry) {
                $pos = strpos($entry, '=');
                if ($pos !== false) {
                    $plain .= substr($entry, 0, $pos).'='.$encrypter->decryptString(substr($entry, $pos + 1))."\n";
                }
            }
        }
        if (! is_string($plain) || $plain === '') {
            throw new RuntimeException('plaintext_required');
        }
        // Parse as dotenv data, never as shell code; reject syntax before cache build.
        Dotenv\Dotenv::parse($plain);
        if ($capture) {
            for ($offset = 0; $offset < strlen($plain);) {
                $written = fwrite(STDOUT, substr($plain, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('capture_failed');
                }
                $offset += $written;
            }
            fflush(STDOUT);
        } else {
            privateWrite($output, $plain);
        }
    }
    unset($encoded, $key, $plain, $contents, $encrypter);
    exit(0);
} catch (Throwable) {
    // Laravel's native env:encrypt emits the key; this helper intentionally does not.
    fwrite(STDERR, "FAIL encrypted_environment\n");
    exit(1);
}
