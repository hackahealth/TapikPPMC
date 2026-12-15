<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;

final class DocumentService
{
    public const STATUSES = [
        'planned' => 'برنامه‌ریزی‌شده (MDL)', 'draft' => 'پیش‌نویس', 'submitted' => 'در انتظار بررسی',
        'approved' => 'تأیید (A)', 'approved_comments' => 'تأیید با اصلاحات جزئی (B)', 'revise' => 'نیاز به اصلاح و ارسال مجدد (C)',
        'rejected' => 'رد (D)', 'void' => 'باطل',
    ];
    public const STATUS_COLORS = [
        'planned' => 'light text-dark border', 'draft' => 'secondary', 'submitted' => 'warning text-dark', 'approved' => 'success',
        'approved_comments' => 'teal', 'revise' => 'danger', 'rejected' => 'dark', 'void' => 'light text-muted border',
    ];
    public const CODES = [
        'A' => 'A — تأیید', 'B' => 'B — تأیید با اصلاحات جزئی (در بازنگری بعدی اعمال شود)',
        'C' => 'C — نیاز به اصلاح و ارسال مجدد', 'D' => 'D — رد مدرک',
    ];
    public const CATEGORIES = [
        'paper' => 'مستندات اداری/کاغذی', 'design' => 'مدارک مهندسی (MDL)', 'procurement' => 'اسناد خرید و حمل', 'inspection' => 'مستندات اجرایی',
    ];
    public const DISCIPLINES = ['GN' => 'عمومی', 'CV' => 'عمرانی و سازه', 'EL' => 'برق', 'SS' => 'پست و خط', 'IC' => 'مانیتورینگ و مخابرات', 'QC' => 'کنترل کیفیت'];
    public const DOC_TYPES = ['RPT' => 'گزارش', 'CAL' => 'محاسبات', 'DWG' => 'نقشه', 'SPC' => 'مشخصات فنی', 'DS' => 'دیتاشیت', 'LST' => 'فهرست', 'PRC' => 'روش اجرایی'];

    public const CHECKLISTS = [
        'paper' => ['مدرک خوانا و کامل است', 'مشخصات پروژه و متقاضی با شناسنامه مطابقت دارد', 'مهر و امضای مرجع صادرکننده دارد',
            'تاریخ و اعتبار مدرک معتبر است', 'اصالت مدرک (استعلام یا کد رهگیری) بررسی شد'],
        'design' => ['فایل Native و PDF یکسان هستند', 'کد مدرک و شماره بازنگری مطابق MDL است', 'جدول مشخصات و امضای طراح و تاییدکننده دارد',
            'با استانداردها و الزامات فنی مطابقت دارد', 'نظرات بازنگری قبلی اعمال شده است'],
        'procurement' => ['قرارداد، پیش‌فاکتور یا فاکتور معتبر است', 'مشخصات و مقدار تجهیز با طراحی و ظرفیت مطابقت دارد',
            'سازنده با فهرست سازندگان مصوب مطابقت دارد', 'اسناد پرداخت، حمل یا ترخیص پیوست است', 'تاریخ‌ها با برنامه زمان‌بندی همخوانی دارد'],
        'inspection' => ['مدرک با مشاهدات بازدید میدانی همخوانی دارد', 'تصاویر دارای تاریخ و موقعیت هستند',
            'مقدار اجراشده قابل اندازه‌گیری و مستند است', 'صورتجلسه به امضای نماینده متقاضی رسیده است'],
    ];

    public static function canEdit(array $doc): bool
    {
        return Auth::canViewProject((int)$doc['project_id']) && (Auth::is('applicant') || Auth::canManageProjects());
    }

    public static function canReview(): bool
    {
        return Auth::is('admin', 'controller');
    }

    /** Create MDL documents for a project from the template (only missing ones). */
    public static function generateMdl(int $projectId): int
    {
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [$projectId]);
        $n = 0;
        $seq = [];
        foreach (DB::all('SELECT * FROM mdl_templates WHERE is_active = 1 AND capacity_min_mw <= ? ORDER BY sort_order', [(float)$p['capacity_mw']]) as $t) {
            $k = $t['discipline'] . '-' . $t['doc_type'];
            $seq[$k] = ($seq[$k] ?? 0) + 1;
            $code = sprintf('%s-%s-%s-%03d', $p['code'], $t['discipline'], $t['doc_type'], $seq[$k]);
            if (DB::value('SELECT 1 FROM documents WHERE project_id = ? AND mdl_code = ?', [$projectId, $code])) {
                continue;
            }
            DB::insert('documents', ['project_id' => $projectId, 'wbs_code' => $t['wbs_code'], 'category' => 'design', 'mdl_code' => $code,
                'discipline' => $t['discipline'], 'doc_type' => $t['doc_type'], 'title' => $t['title'], 'status' => 'planned',
                'created_by' => Auth::id(), 'created_at' => now_utc()]);
            $n++;
        }
        if ($n) {
            AuditLog::write('mdl.generate', 'project', $projectId, ['count' => $n]);
            foreach (array_unique(array_column(DB::all('SELECT wbs_code FROM documents WHERE project_id = ? AND mdl_code IS NOT NULL', [$projectId]), 'wbs_code')) as $w) {
                ProgressService::recalcWbs($projectId, $w);
            }
        }
        return $n;
    }

    /** The current draft revision, created if needed. */
    public static function draftRevision(array $doc): array
    {
        $rev = DB::one('SELECT * FROM document_revisions WHERE document_id = ? AND status = "draft" ORDER BY rev_no DESC LIMIT 1', [$doc['id']]);
        if ($rev) return $rev;
        $no = (int)DB::value('SELECT COALESCE(MAX(rev_no), -1) + 1 FROM document_revisions WHERE document_id = ?', [$doc['id']]);
        $id = DB::insert('document_revisions', ['document_id' => $doc['id'], 'rev_no' => $no, 'status' => 'draft']);
        if (in_array($doc['status'], ['planned'], true)) {
            DB::update('documents', ['status' => 'draft', 'updated_at' => now_utc()], 'id = ?', [$doc['id']]);
        }
        return DB::one('SELECT * FROM document_revisions WHERE id = ?', [$id]);
    }

    public static function files(int $revId): array
    {
        return DB::all('SELECT * FROM document_files WHERE revision_id = ? ORDER BY kind, id', [$revId]);
    }

    /** Validation before submit. @return string[] problems */
    public static function submitProblems(array $doc, array $rev): array
    {
        $files = self::files((int)$rev['id']);
        $kinds = array_column($files, 'kind');
        $p = [];
        if (!$files) $p[] = 'هیچ فایلی بارگذاری نشده است.';
        if ($doc['category'] === 'design') {
            if (!in_array('native', $kinds, true)) $p[] = 'فایل Native (اصلی: dwg، docx، xlsx، …) الزامی است.';
            if (!in_array('pdf', $kinds, true)) $p[] = 'فایل PDF الزامی است.';
        }
        if ($rev['claimed_progress'] === null && $doc['mdl_code'] === null) $p[] = 'درصد پیشرفت ادعایی برای این بند را وارد کنید.';
        return $p;
    }

    public static function signatureHash(array $doc, array $rev, int $userId, string $at, ?int $otpId): string
    {
        $hashes = array_column(self::files((int)$rev['id']), 'sha256');
        sort($hashes);
        return hash('sha256', implode('|', [$doc['id'], $doc['project_id'], $doc['wbs_code'], $doc['mdl_code'] ?? '', $rev['rev_no'],
            implode(',', $hashes), $rev['claimed_progress'] ?? '', $userId, $at, $otpId ?? 'no-otp']));
    }

    public static function submit(array $doc, array $rev, ?int $otpId): void
    {
        $uid = (int)Auth::id();
        $at = now_utc();
        $sig = self::signatureHash($doc, $rev, $uid, $at, $otpId);
        DB::tx(function () use ($doc, $rev, $uid, $at, $otpId, $sig) {
            DB::update('document_revisions', ['status' => 'submitted', 'submitted_by' => $uid, 'submitted_at' => $at, 'otp_id' => $otpId, 'signature_hash' => $sig], 'id = ?', [$rev['id']]);
            DB::update('documents', ['status' => 'submitted', 'current_rev' => (int)$rev['rev_no'], 'review_code' => null,
                'claimed_progress' => $rev['claimed_progress'], 'updated_at' => $at], 'id = ?', [$doc['id']]);
        });
        AuditLog::write('document.submit', 'document', (int)$doc['id'], ['rev' => (int)$rev['rev_no'], 'signature' => $sig, 'otp' => $otpId,
            'files' => array_map(fn($f) => [$f['kind'], $f['original_name'], $f['sha256']], self::files((int)$rev['id']))]);
        ProgressService::recalcWbs((int)$doc['project_id'], $doc['wbs_code']);
        $p = DB::one('SELECT code FROM projects WHERE id = ?', [$doc['project_id']]);
        Notify::role(['controller'], "مدرک جدید برای بررسی: {$p['code']} — {$doc['title']} (بازنگری {$rev['rev_no']})", false);
    }

    public static function review(array $doc, array $rev, string $code, string $note, array $checks, ?float $approvedProgress): void
    {
        $status = match ($code) { 'A' => 'approved', 'B' => 'approved_comments', 'C' => 'revise', default => 'rejected' };
        if ($doc['mdl_code'] !== null) {
            $approvedProgress = null; // MDL docs use the step rule (30/70/100)
        } elseif (!in_array($code, ['A', 'B'], true)) {
            $approvedProgress = null;
        }
        $uid = (int)Auth::id();
        $at = now_utc();
        DB::tx(function () use ($doc, $rev, $code, $note, $checks, $approvedProgress, $status, $uid, $at) {
            DB::update('document_revisions', ['status' => 'reviewed', 'review_code' => $code, 'review_note' => $note,
                'checklist_json' => json_encode($checks, JSON_UNESCAPED_UNICODE), 'approved_progress' => $approvedProgress,
                'reviewed_by' => $uid, 'reviewed_at' => $at], 'id = ?', [$rev['id']]);
            $upd = ['status' => $status, 'review_code' => $code, 'updated_at' => $at];
            if ($approvedProgress !== null) $upd['approved_progress'] = $approvedProgress;
            if (in_array($code, ['C', 'D'], true) && $doc['mdl_code'] === null) $upd['approved_progress'] = null;
            DB::update('documents', $upd, 'id = ?', [$doc['id']]);
        });
        AuditLog::write('document.review', 'document', (int)$doc['id'], ['rev' => (int)$rev['rev_no'], 'code' => $code,
            'approved_progress' => $approvedProgress, 'checks' => $checks, 'note' => mb_substr($note, 0, 500)]);
        ProgressService::recalcWbs((int)$doc['project_id'], $doc['wbs_code']);
        $p = DB::one('SELECT code FROM projects WHERE id = ?', [$doc['project_id']]);
        Notify::projectApplicants((int)$doc['project_id'], "نتیجه بررسی مدرک {$p['code']} — {$doc['title']}: " . self::CODES[$code]);
    }
}
