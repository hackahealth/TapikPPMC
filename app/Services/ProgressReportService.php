<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;

/**
 * Progress report (گزارش پیشرفت) of a project on the contract WBS:
 * claimed % per leaf + evidence files, filled online or from the base MSP; after the applicant confirms it is
 * locked (signature hash over items and file hashes) and goes to the consultant, who approves % per item.
 */
final class ProgressReportService
{
    public const STATUSES = ['draft' => 'پیش‌نویس', 'submitted' => 'ارسال‌شده — در انتظار بررسی مشاور', 'reviewed' => 'بررسی‌شده', 'returned' => 'برگشت برای اصلاح'];
    public const STATUS_COLORS = ['draft' => 'secondary', 'submitted' => 'warning text-dark', 'reviewed' => 'success', 'returned' => 'danger'];

    public static function canEdit(array $r): bool
    {
        return $r['status'] === 'draft' && Auth::is('admin', 'controller', 'applicant') && Auth::canViewProject((int)$r['project_id']);
    }

    public static function canReview(): bool
    {
        return Auth::is('admin', 'controller');
    }

    /** New draft (one open draft per project), prefilled from the last returned/reviewed report. */
    public static function createDraft(int $projectId, int $userId): int
    {
        if ($d = DB::value('SELECT id FROM progress_reports WHERE project_id = ? AND status = "draft"', [$projectId])) return (int)$d;
        if (DB::value('SELECT id FROM progress_reports WHERE project_id = ? AND status = "submitted"', [$projectId])) {
            throw new \RuntimeException('گزارش قبلی هنوز در انتظار بررسی مشاور است.');
        }
        $prev = DB::one('SELECT * FROM progress_reports WHERE project_id = ? AND status IN ("returned","reviewed") ORDER BY id DESC LIMIT 1', [$projectId]);
        return DB::tx(function () use ($projectId, $userId, $prev) {
            $no = 1 + (int)DB::value('SELECT MAX(report_no) FROM progress_reports WHERE project_id = ?', [$projectId]);
            $id = DB::insert('progress_reports', ['project_id' => $projectId, 'report_no' => $no, 'report_date' => date('Y-m-d'), 'status' => 'draft',
                'created_by' => $userId, 'created_at' => now_utc()]);
            $old = [];
            if ($prev) foreach (DB::all('SELECT * FROM progress_report_items WHERE report_id = ?', [$prev['id']]) as $it) $old[$it['wbs_code']] = $it;
            $returned = $prev && $prev['status'] === 'returned';
            foreach (DB::all('SELECT pw.wbs_code, pw.approved_progress FROM project_wbs pw JOIN wbs_items w ON w.code = pw.wbs_code
                              WHERE pw.project_id = ? AND w.is_leaf = 1 ORDER BY w.sort_order', [$projectId]) as $w) {
                $o = $old[$w['wbs_code']] ?? [];
                DB::insert('progress_report_items', ['report_id' => $id, 'wbs_code' => $w['wbs_code'], 'prev_progress' => $w['approved_progress'],
                    'claimed_progress' => $returned ? ($o['claimed_progress'] ?? null) : null, 'actual_start' => $o['actual_start'] ?? null,
                    'actual_finish' => $o['actual_finish'] ?? null, 'note' => $returned ? ($o['note'] ?? null) : null]);
            }
            if ($returned) { // carry evidence over without re-upload (same stored files and hashes)
                foreach (DB::all('SELECT * FROM progress_report_files WHERE report_id = ?', [$prev['id']]) as $f) {
                    unset($f['id']);
                    $f['report_id'] = $id;
                    DB::insert('progress_report_files', $f);
                }
            }
            return $id;
        });
    }

    public static function items(int $reportId): array
    {
        return DB::all('SELECT i.*, w.title, w.evidence_hint, w.evidence_type, w.parent_code, pw.weight FROM progress_report_items i
                        JOIN progress_reports r ON r.id = i.report_id JOIN wbs_items w ON w.code = i.wbs_code
                        LEFT JOIN project_wbs pw ON pw.project_id = r.project_id AND pw.wbs_code = i.wbs_code
                        WHERE i.report_id = ? ORDER BY w.sort_order', [$reportId]);
    }

    public static function files(int $reportId): array
    {
        $out = [];
        foreach (DB::all('SELECT * FROM progress_report_files WHERE report_id = ? ORDER BY id', [$reportId]) as $f) $out[(string)$f['wbs_code']][] = $f;
        return $out;
    }

    public static function addFile(array $r, ?string $wbs, array $upload, int $userId, bool $bot = false): void
    {
        $s = $bot ? FileStore::storeFile($upload['tmp_name'], $upload['name'], 'progress/p' . $r['project_id'])
            : FileStore::storeUpload($upload, 'progress/p' . $r['project_id']);
        DB::insert('progress_report_files', ['report_id' => $r['id'], 'wbs_code' => $wbs ?: null, 'original_name' => $s['name'], 'stored_path' => $s['path'],
            'size' => $s['size'], 'mime' => mb_substr($s['mime'], 0, 120), 'sha256' => $s['sha256'], 'uploaded_by' => $userId, 'created_at' => now_utc()]);
    }

    /** Fill the draft from an uploaded MSP (validated against the base). Returns number of items updated. */
    public static function fromMsp(array $r, array $upload, int $userId, bool $bot = false): int
    {
        $tasks = MspBase::validate($upload['tmp_name']);
        $s = $bot ? FileStore::storeFile($upload['tmp_name'], $upload['name'], 'progress/p' . $r['project_id'])
            : FileStore::storeUpload($upload, 'progress/p' . $r['project_id']);
        $n = 0;
        foreach (DB::all('SELECT id, wbs_code FROM progress_report_items WHERE report_id = ?', [$r['id']]) as $it) {
            $t = $tasks[$it['wbs_code']] ?? null;
            if (!$t) continue;
            $data = [];
            if ($t['pct'] !== null) $data['claimed_progress'] = max(0, min(100, $t['pct']));
            if ($t['actual_start']) $data['actual_start'] = $t['actual_start'];
            if ($t['actual_finish']) $data['actual_finish'] = $t['actual_finish'];
            if ($data) { DB::update('progress_report_items', $data, 'id = ?', [$it['id']]); $n++; }
        }
        DB::update('progress_reports', ['source' => 'msp', 'msp_file' => $s['path'], 'msp_sha256' => $s['sha256']], 'id = ?', [$r['id']]);
        DB::insert('progress_report_files', ['report_id' => $r['id'], 'wbs_code' => null, 'original_name' => $s['name'], 'stored_path' => $s['path'],
            'size' => $s['size'], 'mime' => mb_substr($s['mime'], 0, 120), 'sha256' => $s['sha256'], 'uploaded_by' => $userId, 'created_at' => now_utc()]);
        return $n;
    }

    /** Problems that block submission. */
    public static function submitProblems(array $r): array
    {
        $files = self::files((int)$r['id']);
        $p = [];
        $any = false;
        foreach (self::items((int)$r['id']) as $it) {
            if ($it['claimed_progress'] === null) continue;
            $any = true;
            if ((float)$it['claimed_progress'] > (float)$it['prev_progress'] + 0.001 && empty($files[$it['wbs_code']])) {
                $p[] = 'بند ' . $it['wbs_code'] . ' (' . $it['title'] . '): برای افزایش پیشرفت، سند مثبته بارگذاری کنید.';
            }
        }
        if (!$any) $p[] = 'برای هیچ بندی درصد پیشرفت وارد نشده است.';
        return $p;
    }

    public static function signatureHash(array $r, int $userId, string $at, ?int $otpId): string
    {
        $items = DB::all('SELECT wbs_code, claimed_progress, actual_start, actual_finish, note FROM progress_report_items WHERE report_id = ? ORDER BY wbs_code', [$r['id']]);
        $files = DB::all('SELECT wbs_code, sha256 FROM progress_report_files WHERE report_id = ? ORDER BY id', [$r['id']]);
        return hash('sha256', json_encode([$r['id'], $r['project_id'], $r['report_no'], $items, $files, $userId, $at, $otpId], JSON_UNESCAPED_UNICODE));
    }

    public static function submit(array $r, int $userId, ?int $otpId): string
    {
        $at = now_utc();
        $sig = self::signatureHash($r, $userId, $at, $otpId);
        $n = DB::run('UPDATE progress_reports SET status = "submitted", submitted_by = ?, submitted_at = ?, otp_id = ?, signature_hash = ? WHERE id = ? AND status = "draft"',
            [$userId, $at, $otpId, $sig, $r['id']])->rowCount();
        if (!$n) throw new \RuntimeException('این گزارش قبلاً ارسال شده است.');
        AuditLog::write('progress_report.submit', 'progress_report', (int)$r['id'], ['signature' => $sig, 'otp' => $otpId]);
        $code = (string)DB::value('SELECT code FROM projects WHERE id = ?', [$r['project_id']]);
        Notify::role(['controller'], "گزارش پیشرفت شماره {$r['report_no']} نیروگاه $code برای بررسی ارسال شد.", false);
        self::recalc((int)$r['project_id']);
        return $sig;
    }

    /** $approved: wbs => % (null = not decided), $notes: wbs => text */
    public static function review(array $r, bool $accept, array $approved, array $notes, string $note, int $userId): void
    {
        if ($r['status'] !== 'submitted') throw new \RuntimeException('فقط گزارش ارسال‌شده قابل بررسی است.');
        DB::tx(function () use ($r, $accept, $approved, $notes, $note, $userId) {
            foreach (DB::all('SELECT id, wbs_code, claimed_progress FROM progress_report_items WHERE report_id = ?', [$r['id']]) as $it) {
                $v = latin_digits(trim((string)($approved[$it['wbs_code']] ?? '')));
                DB::update('progress_report_items', ['approved_progress' => $accept && $v !== '' && is_numeric($v) ? max(0, min(100, (float)$v)) : null,
                    'review_note' => mb_substr(trim((string)($notes[$it['wbs_code']] ?? '')), 0, 500) ?: null], 'id = ?', [$it['id']]);
            }
            DB::update('progress_reports', ['status' => $accept ? 'reviewed' : 'returned', 'reviewed_by' => $userId, 'reviewed_at' => now_utc(), 'review_note' => $note], 'id = ?', [$r['id']]);
        });
        AuditLog::write($accept ? 'progress_report.review' : 'progress_report.return', 'progress_report', (int)$r['id'], ['note' => $note]);
        $code = (string)DB::value('SELECT code FROM projects WHERE id = ?', [$r['project_id']]);
        Notify::projectApplicants((int)$r['project_id'], "گزارش پیشرفت شماره {$r['report_no']} نیروگاه $code " . ($accept ? 'بررسی و تأیید شد.' : 'برای اصلاح برگشت داده شد: ' . $note));
        self::recalc((int)$r['project_id']);
        ProgressService::snapshot((int)$r['project_id']);
    }

    private static function recalc(int $projectId): void
    {
        ProgressService::recalcProject($projectId);
    }

    /** Latest approved and claimed % per WBS leaf from progress reports (used by ProgressService). */
    public static function latest(int $projectId, string $wbs): array
    {
        $appr = DB::value('SELECT i.approved_progress FROM progress_report_items i JOIN progress_reports r ON r.id = i.report_id
                           WHERE r.project_id = ? AND i.wbs_code = ? AND r.status = "reviewed" AND i.approved_progress IS NOT NULL ORDER BY r.reviewed_at DESC, r.id DESC LIMIT 1', [$projectId, $wbs]);
        $claim = DB::value('SELECT i.claimed_progress FROM progress_report_items i JOIN progress_reports r ON r.id = i.report_id
                            WHERE r.project_id = ? AND i.wbs_code = ? AND r.status IN ("submitted","reviewed") AND i.claimed_progress IS NOT NULL ORDER BY r.submitted_at DESC, r.id DESC LIMIT 1', [$projectId, $wbs]);
        return [$appr === null || $appr === false ? null : (float)$appr, $claim === null || $claim === false ? null : (float)$claim];
    }
}
