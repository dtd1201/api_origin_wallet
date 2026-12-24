<?php

declare(strict_types=1);

// Pure dotenv transformation plus a private-capture CLI; never bootstrap an app.
ini_set('display_errors', '0');
ini_set('log_errors', '0');

function updateDotenv(string $plain, array $updates): string
{
    if ($updates === [] || str_contains($plain, "\0")) {
        throw new RuntimeException('dotenv_invalid_input');
    }
    $sentinel = '_SEC06_UPDATE_EOF_';
    $text = $plain."\n".$sentinel."=SEC06_END\n";
    $parser = new Dotenv\Parser\Parser;
    $entries = $parser->parse($text);
    $raw = Dotenv\Parser\Lines::process(preg_split('/\r\n|\r|\n/', $text));
    $last = array_pop($entries);
    array_pop($raw);
    if ($last?->getName() !== $sentinel || count($entries) !== count($raw)) {
        throw new RuntimeException('dotenv_parser_alignment');
    }
    $seen = [];
    foreach ($entries as $entry) {
        $name = $entry->getName();
        // Preserve existing duplicate declarations outside the update scope.
        // Ambiguous declarations of an updated variable remain forbidden.
        if ($name === $sentinel
            || (array_key_exists($name, $seen)
                && array_key_exists($name, $updates))) {
            throw new RuntimeException('dotenv_duplicate_variable');
        }
        $seen[$name] = true;
    }
    $literal = static function (string $name, mixed $value): string {
        if (! preg_match('/^[A-Z_][A-Z0-9_]*$/D', $name) || ! is_string($value)
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException('dotenv_invalid_literal');
        }
        return $name.'="'.strtr($value, ['\\' => '\\\\', '"' => '\\"', '$' => '\\$']).'"';
    };
    $lines = [];
    foreach ($entries as $i => $entry) {
        $name = $entry->getName();
        $lines[] = array_key_exists($name, $updates) ? $literal($name, $updates[$name]) : $raw[$i];
    }
    foreach ($updates as $name => $value) {
        if (! array_key_exists($name, $seen)) {
            $lines[] = $literal($name, $value);
        }
    }
    $result = implode("\n", $lines)."\n";
    $old = Dotenv\Dotenv::parse($plain);
    $new = Dotenv\Dotenv::parse($result);
    foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $name) {
        if (array_key_exists($name, $updates)) {
            if (! array_key_exists($name, $new) || $new[$name] !== $updates[$name]) {
                throw new RuntimeException('dotenv_updated_value_mismatch');
            }
        } elseif (array_key_exists($name, $old) !== array_key_exists($name, $new)
            || $old[$name] !== $new[$name]) {
            // Includes indirect changes to ${UPDATED_KEY} dependants.
            throw new RuntimeException('dotenv_unrelated_value_changed');
        }
    }
    return $result;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        if ($argc !== 4 || ! function_exists('posix_geteuid') || posix_geteuid() === 0) {
            throw new RuntimeException('dotenv_invalid_runtime_user');
        }
        $out = fstat(STDOUT);
        if (($out['mode'] & 0170000) !== 0100000 || ($out['mode'] & 0777) !== 0600
            || $out['uid'] !== 0 || $out['nlink'] !== 0 || is_link($argv[2]) || is_link($argv[3])) {
            throw new RuntimeException('dotenv_invalid_capture_descriptor');
        }
        require $argv[1].'/vendor/autoload.php';
        $updates = json_decode(file_get_contents($argv[3]), true, 64, JSON_THROW_ON_ERROR);
        $result = updateDotenv(file_get_contents($argv[2]), $updates);
        for ($offset = 0; $offset < strlen($result);) {
            $written = fwrite(STDOUT, substr($result, $offset));
            if ($written === false || $written === 0) throw new RuntimeException('dotenv_capture_write_failed');
            $offset += $written;
        }
        fflush(STDOUT);
    } catch (Throwable $error) {
        $allowed = [
            'dotenv_invalid_input',
            'dotenv_parser_alignment',
            'dotenv_duplicate_variable',
            'dotenv_invalid_literal',
            'dotenv_updated_value_mismatch',
            'dotenv_unrelated_value_changed',
            'dotenv_invalid_runtime_user',
            'dotenv_invalid_capture_descriptor',
            'dotenv_capture_write_failed',
        ];

        $code = get_class($error) === RuntimeException::class
            && in_array($error->getMessage(), $allowed, true)
            ? $error->getMessage()
            : 'dotenv_unclassified';

        $out = fstat(STDOUT);

        if (($out['mode'] & 0170000) === 0100000
            && ($out['mode'] & 0777) === 0600
            && $out['uid'] === 0
            && $out['nlink'] === 0) {
            fwrite(STDOUT, "SEC06_DIAGNOSTIC:" . $code . "\n");
        }

        exit(1);
    }
}
