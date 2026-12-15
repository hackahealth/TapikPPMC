<?php
declare(strict_types=1);

namespace App\Sms;

final class Melipayamak extends Driver
{
    public static function label(): string { return 'ملی پیامک'; }

    public static function fields(): array
    {
        return ['username' => ['نام کاربری', 'text'], 'password' => ['رمز عبور / کلید API', 'password'], 'from' => ['شماره خط', 'text']];
    }

    public function send(array $to, string $text): array
    {
        [$code, $resp, $err] = $this->http('POST', 'https://rest.payamak-panel.com/api/SendSMS/SendSMS',
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            ['username' => $this->c('username'), 'password' => $this->c('password'), 'to' => implode(',', $to),
             'from' => $this->c('from'), 'text' => $text, 'isflash' => 'false']);
        $j = json_decode($resp, true);
        $val = (string)($j['Value'] ?? '');
        $ok = $code === 200 && (int)($j['RetStatus'] ?? 0) === 1;
        return ['ok' => $ok, 'message' => $err ?: ($j['StrRetStatus'] ?? "HTTP $code"), 'ref' => $val];
    }
}
