<?php
declare(strict_types=1);

namespace App\Core;

final class Settings
{
    private static ?array $cache = null;

    private static function loadAll(): array
    {
        if (self::$cache === null) {
            self::$cache = [];
            foreach (DB::all('SELECT `key`, `value` FROM settings') as $r) {
                self::$cache[$r['key']] = $r['value'];
            }
        }
        return self::$cache;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::loadAll()[$key] ?? $default;
    }

    public static function json(string $key, array $default = []): array
    {
        $v = self::get($key);
        $d = $v ? json_decode($v, true) : null;
        return is_array($d) ? $d : $default;
    }

    public static function set(string $key, ?string $value): void
    {
        DB::run('INSERT INTO settings (`key`, `value`, updated_at) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_at = VALUES(updated_at)', [$key, $value, now_utc()]);
        self::$cache = null;
    }

    public static function siteName(): string
    {
        return self::get('site_name') ?: (string)Config::get('app.name', 'تاپیک — پایش و کنترل پیشرفت پروژه');
    }
}
