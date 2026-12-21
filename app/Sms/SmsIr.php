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

    public function lookup(string $path): array
    {
        if (!$this->c('api_key')) return ['ok'=>false, 'error'=>'missing_api_key'];
        if (!preg_match('~^(credit|line|send/(pack/)?[a-zA-Z0-9-]+)$~D', $path)) return ['ok'=>false,'error'=>'invalid_path'];
        [$http, $raw, $err] = $this->http('GET', 'https://api.sms.ir/v1/' . $path,
            ['Accept'=>'application/json', 'X-API-KEY'=>$this->c('api_key')]);
        $json = json_decode($raw, true);
        if ($err || $http !== 200 || (int)($json['status'] ?? 0) !== 1) {
            return ['ok'=>false,'http'=>$http,'status'=>$json['status'] ?? null,'message'=>$json['message'] ?? 'خطای ارتباط با SMS.ir'];
        }
        $data = $json['data'] ?? null;
        if ($path === 'credit' || $path === 'line') return ['ok'=>true, $path=>$data];
        $rows = isset($data['messageId']) ? [$data] : (array)$data;
        $safe = array_flip(['messageId','deliveryState','deliveryDateTime','sendDateTime','cost']);
        return ['ok'=>true, 'delivery'=>array_map(fn($row) => array_intersect_key((array)$row, $safe), $rows)];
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
