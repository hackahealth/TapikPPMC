<?php
declare(strict_types=1);

namespace App\Sms;

final class Kavenegar extends Driver
{
    public static function label(): string { return 'کاوه‌نگار'; }

    public static function fields(): array
    {
        return ['api_key' => ['کلید API', 'password'], 'sender' => ['شماره خط ارسال', 'text']];
    }

    public function send(array $to, string $text): array
    {
        $url = 'https://api.kavenegar.com/v1/' . rawurlencode($this->c('api_key')) . '/sms/send.json';
        [$code, $resp, $err] = $this->http('POST', $url, ['Content-Type' => 'application/x-www-form-urlencoded'],
            ['receptor' => implode(',', $to), 'sender' => $this->c('sender'), 'message' => $text]);
        $j = json_decode($resp, true);
        $ok = $code === 200 && (int)($j['return']['status'] ?? 0) === 200;
        return ['ok' => $ok, 'message' => $err ?: ($j['return']['message'] ?? "HTTP $code"),
            'ref' => (string)($j['entries'][0]['messageid'] ?? '')];
    }
}
