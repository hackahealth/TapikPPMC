<?php
declare(strict_types=1);

namespace App\Sms;

final class SmsIr extends Driver
{
    public static function label(): string { return 'SMS.ir (اس‌ام‌اس دات آی‌آر)'; }

    public static function fields(): array
    {
        return ['api_key' => ['کلید API', 'password'], 'line' => ['شماره خط', 'text']];
    }

    public function send(array $to, string $text): array
    {
        [$code, $resp, $err] = $this->http('POST', 'https://api.sms.ir/v1/send/bulk',
            ['Content-Type' => 'application/json', 'Accept' => 'text/plain', 'X-API-KEY' => $this->c('api_key')],
            json_encode(['lineNumber' => (int)$this->c('line'), 'messageText' => $text, 'mobiles' => array_values($to)], JSON_UNESCAPED_UNICODE));
        $j = json_decode($resp, true);
        $ok = $code === 200 && (int)($j['status'] ?? 0) === 1;
        return ['ok' => $ok, 'message' => $err ?: ($j['message'] ?? "HTTP $code"), 'ref' => (string)($j['data']['packId'] ?? '')];
    }
}
