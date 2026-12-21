<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;
use App\Sms\SmsManager;

/** One-time codes sent by SMS, used as an electronic signature on submissions and confirmations. */
final class Otp
{
    public static function enabled(): bool
    {
        return (bool)Settings::get('sms_driver') && Settings::get('otp_required', '1') === '1';
    }

    /** @return array{ok:bool,message:string,id?:int} */
    public static function send(string $mobile, string $purpose, string $refEntity, string|int $refId, ?int $userId, string $label): array
    {
        $mobile = normalize_mobile($mobile);
        if (!preg_match('/^09\d{9}$/', $mobile)) {
            return ['ok' => false, 'message' => 'شماره موبایل معتبر برای ارسال کد ثبت نشده است.'];
        }
        $recent = (int)DB::value('SELECT COUNT(*) FROM otp_codes WHERE mobile = ? AND created_at > ?', [$mobile, gmdate('Y-m-d H:i:s', time() - 600)]);
        if ($recent >= 5) {
            return ['ok' => false, 'message' => 'تعداد درخواست کد زیاد است؛ ۱۰ دقیقه دیگر تلاش کنید.'];
        }
        $code = (string)random_int(100000, 999999);
        $id = DB::insert('otp_codes', [
            'user_id' => $userId, 'mobile' => $mobile, 'purpose' => $purpose,
            'code_hash' => hash_hmac('sha256', $code, (string)\App\Core\Config::get('app.key')),
            'ref_entity' => $refEntity, 'ref_id' => (string)$refId,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 600), 'created_at' => now_utc(),
        ]);
        $r = SmsManager::send($mobile, "کد تایید $label: $code\nاعتبار ۱۰ دقیقه", 'otp', $code);
        if (!$r['ok']) {
            DB::run('UPDATE otp_codes SET used_at = ? WHERE id = ?', [now_utc(), $id]);
            return ['ok' => false, 'message' => 'ارسال پیامک ناموفق بود: ' . $r['message']];
        }
        return ['ok' => true, 'message' => 'کد تایید به ' . substr($mobile, 0, 4) . '***' . substr($mobile, -4) . ' ارسال شد.', 'id' => $id];
    }

    /** Returns the otp row id when valid. */
    public static function verify(string $purpose, string $refEntity, string|int $refId, string $code): ?int
    {
        $code = preg_replace('/\D/', '', latin_digits($code));
        $row = DB::one('SELECT * FROM otp_codes WHERE purpose = ? AND ref_entity = ? AND ref_id = ? AND used_at IS NULL
                        ORDER BY id DESC LIMIT 1', [$purpose, $refEntity, (string)$refId]);
        if (!$row || $row['expires_at'] < now_utc() || (int)$row['attempts'] >= 5) {
            return null;
        }
        DB::run('UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?', [$row['id']]);
        if (!hash_equals($row['code_hash'], hash_hmac('sha256', $code, (string)\App\Core\Config::get('app.key')))) {
            return null;
        }
        DB::run('UPDATE otp_codes SET used_at = ? WHERE id = ?', [now_utc(), $row['id']]);
        return (int)$row['id'];
    }
}
