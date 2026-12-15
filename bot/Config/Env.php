<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Config;

/**
 * Lightweight, zero-dependency .env file loader and typed accessor.
 */
final class Env
{
    private static bool $loaded = false;
    /** @var array<string, string> */
    private static array $cache = [];

    public static function load(string $envPath): void
    {
        if (self::$loaded || !is_file($envPath) || !is_readable($envPath)) {
            self::$loaded = true;
            return;
        }

        $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            self::$loaded = true;
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $pos));
            $value = trim(substr($trimmed, $pos + 1));

            if ($key === '') {
                continue;
            }

            // Strip surrounding single or double quotes
            $len = strlen($value);
            if ($len >= 2) {
                $first = $value[0];
                $last = $value[$len - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            self::$cache[$key] = $value;
            if (getenv($key) === false) {
                putenv("{$key}={$value}");
            }
            $_ENV[$key] = $value;
        }

        self::$loaded = true;
    }

    public static function get(string $key, string $default = ''): string
    {
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $val = getenv($key);
        if ($val !== false) {
            return (string) $val;
        }
        return $_ENV[$key] ?? $default;
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $val = self::get($key, '');
        return is_numeric($val) ? (int) $val : $default;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $val = strtolower(trim(self::get($key, '')));
        if ($val === '') {
            return $default;
        }
        return in_array($val, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @return list<string>
     */
    public static function getList(string $key, string $default = ''): array
    {
        $raw = self::get($key, $default);
        if (trim($raw) === '') {
            return [];
        }
        $parts = array_map('trim', explode(',', $raw));
        return array_values(array_filter($parts, static fn(string $item): bool => $item !== ''));
    }
}
