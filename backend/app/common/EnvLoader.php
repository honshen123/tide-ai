<?php
declare(strict_types=1);

namespace app\common;

class EnvLoader
{
    private static bool $loaded = false;
    private static array $cache = [];

    public static function load(?string $rootDir = null): void
    {
        if (self::$loaded) {
            return;
        }
        $root = $rootDir ?? dirname(__DIR__, 3);
        // P0-001: 仅当真实 .env 文件存在时读取，避免 CI 无 .env 时被 .env.example 的容器域名覆盖
        $candidates = is_file($root . '/.env') ? [$root . '/.env'] : [];
        foreach ($candidates as $file) {
            if (!is_file($file)) {
                continue;
            }
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                continue;
            }
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B\"'");
                if (!array_key_exists($k, self::$cache)) {
                    self::$cache[$k] = $v;
                }
                if (getenv($k) === false) {
                    putenv("{$k}={$v}");
                }
            }
            break;
        }
        self::$loaded = true;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        self::load();
        $envVal = getenv($key);
        if ($envVal !== false && $envVal !== '') {
            return (string)$envVal;
        }
        if (array_key_exists($key, self::$cache) && self::$cache[$key] !== '') {
            return self::$cache[$key];
        }
        return $default;
    }
}
