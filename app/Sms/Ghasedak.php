<?php
declare(strict_types=1);

namespace App\Sms;

final class Ghasedak extends Driver
{
    public static function label(): string { return 'قاصدک'; }

    public static function fields(): array
    {
        return ['api_key' => ['کلید API', 'password'], 'line' => ['شماره خط', 'text']];
    }

    public function send(array $to, string $text): array
    {
        [$code, $resp, $err] = $this->http('POST', 'https://api.ghasedak.me/v2/sms/send/pair',
            ['Content-Type' => 'application/x-www-form-urlencoded', 'apikey' => $this->c('api_key')],
            ['message' => $text, 'receptor' => implode(',', $to), 'linenumber' => $this->c('line')]);
        $j = json_decode($resp, true);
        $ok = $code === 200 && (int)($j['result']['code'] ?? 0) === 200;
        return ['ok' => $ok, 'message' => $err ?: (string)($j['result']['message'] ?? "HTTP $code"), 'ref' => (string)($j['items'][0] ?? '')];
    }
}
