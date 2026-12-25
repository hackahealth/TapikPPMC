<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Append-only, hash-chained activity log.
 * hash_n = SHA256(prev_hash | id-independent canonical payload). Any edit or deletion breaks the chain.
 */
final class AuditLog
{
    public static function canonical(array $r): string
    {
        return implode('|', [
            $r['prev_hash'], $r['created_at'], (string)($r['user_id'] ?? ''), $r['action'],
            (string)($r['entity'] ?? ''), (string)($r['entity_id'] ?? ''), (string)($r['details'] ?? ''), (string)($r['ip'] ?? ''),
        ]);
    }

    public static function write(string $action, ?string $entity = null, int|string|null $entityId = null, array $details = [], ?int $userId = null, bool $strict = false): void
    {
        try {
            $append = function () use ($action, $entity, $entityId, $details, $userId) {
                $prev = DB::one('SELECT hash FROM activity_log ORDER BY id DESC LIMIT 1 FOR UPDATE');
                $row = [
                    'prev_hash'  => $prev['hash'] ?? str_repeat('0', 64),
                    'created_at' => now_utc(),
                    'user_id'    => $userId ?? Auth::id(),
                    'action'     => $action,
                    'entity'     => $entity,
                    'entity_id'  => $entityId === null ? null : (string)$entityId,
                    'details'    => $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
                    'ip'         => PHP_SAPI === 'cli' ? 'cli' : client_ip(),
                ];
                $row['hash'] = hash('sha256', self::canonical($row));
                DB::insert('activity_log', $row);
            };
            if (DB::pdo()->inTransaction()) $append(); else DB::tx($append);
        } catch (\Throwable $e) {
            if ($strict) throw $e;
            error_log('AuditLog failure: ' . $e->getMessage());
        }
    }

    /** @return array{ok:bool,count:int,broken_at:?int,last_hash:?string} */
    public static function verify(): array
    {
        $prev = str_repeat('0', 64);
        $count = 0;
        $st = DB::run('SELECT * FROM activity_log ORDER BY id');
        while ($r = $st->fetch()) {
            $count++;
            if ($r['prev_hash'] !== $prev || hash('sha256', self::canonical($r)) !== $r['hash']) {
                return ['ok' => false, 'count' => $count, 'broken_at' => (int)$r['id'], 'last_hash' => $prev];
            }
            $prev = $r['hash'];
        }
        return ['ok' => true, 'count' => $count, 'broken_at' => null, 'last_hash' => $count ? $prev : null];
    }

    public const LABELS = [
        'login' => 'ورود', 'logout' => 'خروج', 'login.failed' => 'ورود ناموفق',
        'project.create' => 'ایجاد پروژه', 'project.update' => 'ویرایش پروژه', 'project.import' => 'ورود از اکسل',
        'project.logo' => 'بارگذاری لوگو', 'project.members' => 'تغییر اعضای پروژه',
        'user.create' => 'ایجاد کاربر', 'user.update' => 'ویرایش کاربر', 'user.password' => 'تغییر رمز',
        'settings.update' => 'تغییر تنظیمات', 'sms.test' => 'پیامک آزمایشی', 'wbs.update' => 'ویرایش WBS',
        'install' => 'نصب سامانه', 'chain.anchor' => 'ثبت هش روزانه زنجیره', 'system.upgrade' => 'ارتقای نسخه',
        'mdl.generate' => 'ساخت MDL', 'document.create' => 'ایجاد مدرک', 'document.file' => 'بارگذاری فایل مدرک', 'document.submit' => 'ارسال مدرک (امضا)',
        'document.review' => 'بررسی مدرک', 'document.comment' => 'نظر روی مدرک', 'document.void' => 'ابطال مدرک', 'document.download' => 'دریافت فایل مدرک',
        'evidence.pack' => 'بسته مستندات اثبات', 'file.tamper' => 'عدم تطابق هش فایل',
        'visit.checkin' => 'ورود به نیروگاه (بازدید)', 'visit.media' => 'ثبت عکس/فیلم/صدا', 'visit.checks' => 'ثبت چک‌لیست', 'visit.recorded' => 'ثبت بازدید غیرحضوری', 'visit.reschedule' => 'اصلاح تاریخ بازدید', 'visit.api_report' => 'ویرایش چک‌لیست و گزارش بازدید', 'visit.rep_confirm' => 'تأیید نماینده متقاضی',
        'visit.submit' => 'پایان بازدید', 'visit.review' => 'بررسی بازدید', 'media.decide' => 'تصمیم قرنطینه',
        'visit_plan.generate' => 'ساخت برنامه بازدید', 'visit_plan.approve' => 'تأیید برنامه بازدید', 'visit_plan.add' => 'افزودن بازدید به برنامه', 'visit_plan.update' => 'تغییر برنامه بازدید',
        'bot.link' => 'اتصال ربات', 'bot.unlink' => 'قطع ربات',
        'schedule.create' => 'ثبت برنامه زمانی', 'schedule.submit' => 'ارسال برنامه زمانی', 'schedule.review' => 'بررسی برنامه زمانی',
        'satellite.fetch' => 'دریافت تصویر ماهواره‌ای', 'satellite.upload' => 'بارگذاری تصویر ماهواره‌ای',
        'report.create' => 'ساخت گزارش', 'report.save' => 'ویرایش گزارش', 'report.ai_draft' => 'پیش‌نویس خودکار گزارش', 'report.api_sections' => 'نوشتن گزارش از API',
        'report.refresh' => 'به‌روزرسانی داده گزارش', 'report.review' => 'ارسال گزارش برای تأیید', 'report.approve' => 'تأیید گزارش', 'report.publish' => 'انتشار گزارش',
        'report.reopen' => 'برگشت گزارش به پیش‌نویس', 'report.docx' => 'خروجی Word گزارش', 'report_template.save' => 'ویرایش قالب گزارش',
        'api_token.create' => 'ساخت توکن API', 'api_token.revoke' => 'ابطال توکن API',
        'backup.run' => 'پشتیبان‌گیری', 'backup.settings' => 'تنظیمات پشتیبان', 'backup.download' => 'دریافت فایل پشتیبان', 'backup.gdrive_connect' => 'اتصال گوگل درایو',
    ];
}
