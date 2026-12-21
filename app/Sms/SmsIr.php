<?php
declare(strict_types=1);

namespace App\Sms;

final class SmsIr extends Driver
{
    public static function label(): string { return 'SMS.ir (اس‌ام‌اس دات آی‌آر)'; }

    public static function fields(): array
    {
        return [
            'api_key' => ['کلید API', 'password'],
            'line' => ['شماره خط پیامک عادی', 'text'],
            'template_id' => ['شناسه قالب تأییدشده OTP', 'text'],
            'parameter' => ['نام متغیر کد بدون # (پیش‌فرض CODE)', 'text'],
        ];
    }

    private function number(string $key): int
    {
        $value = latin_digits($this->c($key));
        return preg_match('/^[0-9]{1,18}$/D', $value) ? (int)$value : 0;
    }

    public function problem(bool $otp): ?string
    {
        if (!$this->c('api_key')) return 'کلید API ثبت نشده است.';
        if (!$otp) return $this->number('line') ? null : 'شماره خط پیامک عادی معتبر نیست.';
        if (!$this->number('template_id')) return 'شناسه عددی قالب تأییدشده OTP را وارد کنید.';
        if (preg_match('/[#\s]/u', $this->c('parameter'))) return 'نام متغیر کد را بدون # و فاصله وارد کنید.';
        return null;
    }

    public function send(array $to, string $text): array
    {
        if ($error = $this->problem(false)) return ['ok' => false, 'message' => $error];
        return $this->request('bulk', [
            'lineNumber' => $this->number('line'), 'messageText' => $text,
            'mobiles' => array_values($to), 'sendDateTime' => null,
        ]);
    }

    public function verify(string $mobile, string $code): array
    {
        if ($error = $this->problem(true)) return ['ok' => false, 'message' => $error];
        return $this->request('verify', [
            'mobile' => $mobile, 'templateId' => $this->number('template_id'),
            'parameters' => [['name' => $this->c('parameter') ?: 'CODE', 'value' => $code]],
        ]);
    }

    private function request(string $route, array $payload): array
    {
        [$http, $resp, $err] = $this->http('POST', 'https://api.sms.ir/v1/send/' . $route,
            ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-API-KEY' => $this->c('api_key')],
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $j = json_decode($resp, true);
        $status = $j['status'] ?? '?';
        $ok = !$err && $http === 200 && (int)$status === 1;
        return ['ok' => $ok, 'message' => $err ?: "HTTP $http / SMS.ir $status " . ($j['message'] ?? ''),
            'ref' => (string)($j['data'][$route === 'verify' ? 'messageId' : 'packId'] ?? '')];
    }
}
