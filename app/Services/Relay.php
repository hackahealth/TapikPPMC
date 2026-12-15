<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * Routes outbound calls through the Cloudflare Worker for services that are blocked from Iranian hosts
 * (Telegram, Google, Anthropic, Copernicus). Worker path: /fwd/{secret}/{host}/{path}
 */
final class Relay
{
    public static function enabled(string $flag): bool
    {
        return Settings::get($flag) === '1' && self::base() !== '';
    }

    public static function base(): string
    {
        $w = rtrim((string)Settings::get('worker_url'), '/');
        $s = (string)Settings::get('worker_secret');
        return $w !== '' && $s !== '' ? $w . '/fwd/' . rawurlencode($s) : '';
    }

    /** https://host/path → relayed URL when the flag is on. */
    public static function url(string $url, string $flag): string
    {
        return self::enabled($flag) ? self::base() . '/' . preg_replace('~^https?://~', '', $url) : $url;
    }

    public static function telegramWebhook(string $target): string
    {
        return rtrim((string)Settings::get('worker_url'), '/') . '/tg-hook?target=' . rawurlencode($target);
    }
}
