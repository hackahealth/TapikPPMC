<?php
declare(strict_types=1);

namespace App\Sms;

final class IpPanel extends Driver
{
    public static function label(): string { return 'IPPanel (فراز اس‌ام‌اس / مدیانا)'; }

    public static function fields(): array
    {
        return ['api_key' => ['کلید API', 'password'], 'sender' => ['شماره خط (مثلاً +983000505)', 'text']];
    }

    public function send(array $to, string $text): array
    {
        [$code, $resp, $err] = $this->http('POST', 'https://api2.ippanel.com/api/v1/sms/send/webservice/single',
            ['Content-Type' => 'application/json', 'apikey' => $this->c('api_key')],
            json_encode(['recipient' => array_values($to), 'sender' => $this->c('sender'), 'message' => $text], JSON_UNESCAPED_UNICODE));
        $j = json_decode($resp, true);
        $ok = $code === 200 && ($j['status'] ?? '') === 'OK';
        return ['ok' => $ok, 'message' => $err ?: (string)($j['message'] ?? "HTTP $code"), 'ref' => (string)($j['data']['message_id'] ?? '')];
    }
}
