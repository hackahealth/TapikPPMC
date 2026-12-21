<?php
declare(strict_types=1);

namespace App\Sms;

use App\Core\DB;
use App\Core\Settings;

final class SmsManager
{
    public const DRIVERS = [
        'kavenegar'   => Kavenegar::class,
        'smsir'       => SmsIr::class,
        'melipayamak' => Melipayamak::class,
        'ippanel'     => IpPanel::class,
        'ghasedak'    => Ghasedak::class,
    ];

    public static function config(string $key): array
    {
        $cfg = Settings::json('sms_cfg_' . $key);
        if ($key === 'smsir') {
            $cfg['template_id'] = Settings::get('smsir_template_id') ?? $cfg['template_id'] ?? '';
        }
        return $cfg;
    }

    public static function driver(string $key): ?Driver
    {
        $cls = self::DRIVERS[$key] ?? null;
        return $cls ? new $cls(self::config($key)) : null;
    }

    /** Send via the active panel; on failure fall back to the backup panel. */
    public static function send(string|array $to, string $text, string $purpose = 'general', ?string $otp = null): array
    {
        $to = array_values(array_filter(array_map('normalize_mobile', (array)$to)));
        if (!$to || preg_grep('/^09[0-9]{9}$/D', $to, PREG_GREP_INVERT) || ($otp !== null && count($to) !== 1)) {
            return ['ok' => false, 'message' => 'شماره گیرنده معتبر نیست.'];
        }
        $prefix = Settings::get('sms_signature');
        if ($prefix && $otp === null) {
            $text .= "\n" . $prefix;
        }
        $tried = [];
        foreach (array_unique(array_filter([Settings::get('sms_driver'), Settings::get('sms_backup_driver')])) as $key) {
            $d = self::driver($key);
            if (!$d) {
                continue;
            }
            try {
                $r = $otp !== null && $d instanceof SmsIr ? $d->verify($to[0], $otp) : $d->send($to, $text);
            } catch (\Throwable $e) {
                $r = ['ok' => false, 'message' => $e->getMessage()];
            }
            if ($otp !== null) {
                $r['message'] = str_replace($otp, '******', (string)$r['message']);
            }
            DB::insert('sms_log', [
                'driver' => $key, 'recipients' => implode(',', $to), 'purpose' => $purpose,
                'body' => $otp === null ? $text : '[OTP]', 'ok' => $r['ok'] ? 1 : 0, 'response' => mb_substr((string)$r['message'], 0, 500),
                'ref' => $r['ref'] ?? null, 'created_at' => now_utc(),
            ]);
            $tried[] = $key . ': ' . $r['message'];
            if ($r['ok']) {
                return $r + ['driver' => $key];
            }
        }
        return ['ok' => false, 'message' => $tried ? implode(' | ', $tried) : 'هیچ پنل پیامکی فعال نشده است.'];
    }
}
