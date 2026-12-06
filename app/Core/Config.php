<?php
declare(strict_types=1);

namespace Procura\Core;

use Procura\Core\CodedRuntimeException;

final class Config
{
    private static array $values = [];

    public static function load(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new CodedRuntimeException('common.error.generic', 'Application configuration file is missing or unreadable.');
        }

        $parsed = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new CodedRuntimeException('common.error.generic', 'Application configuration file could not be read.');
        }

        foreach ($lines as $lineNumber => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $separator = strpos($line, '=');
            if ($separator === false) {
                throw new CodedRuntimeException('common.error.generic', 'Invalid configuration entry on line ' . ($lineNumber + 1) . '.');
            }

            $key = trim(substr($line, 0, $separator));
            $value = trim(substr($line, $separator + 1));
            if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $key)) {
                throw new CodedRuntimeException('common.error.generic', 'Invalid configuration key on line ' . ($lineNumber + 1) . '.');
            }

            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $quote = $value[0];
                if (strlen($value) < 2 || substr($value, -1) !== $quote) {
                    throw new CodedRuntimeException('common.error.generic', 'Unclosed quoted value on line ' . ($lineNumber + 1) . '.');
                }
                $value = substr($value, 1, -1);
                if ($quote === '"') {
                    $value = stripcslashes($value);
                } else {
                    $value = str_replace("\\'", "'", $value);
                }
            } else {
                $comment = strpos($value, ' #');
                if ($comment !== false) {
                    $value = rtrim(substr($value, 0, $comment));
                }
            }

            $parsed[$key] = $value;
        }

        self::$values = $parsed;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = self::$values[$key] ?? $default;
        return $value === null ? null : (string) $value;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
