<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\View;
use App\Services\FileStore;
use App\Services\MspBase;
use App\Services\Otp;
use App\Services\ProgressReportService as PR;

/** Online progress report + MSP upload + evidence files; locked after the applicant's confirmation. */
final class ProgressReportController
{
    private function project(string $id): array
    {
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$p['id'])) abort(403);
        return $p;
    }

    private function report(string $id): array
    {
        $r = DB::one('SELECT r.*, p.code, p.name, s.full_name AS submitter, v.full_name AS reviewer FROM progress_reports r JOIN projects p ON p.id = r.project_id
                      LEFT JOIN users s ON s.id = r.submitted_by LEFT JOIN users v ON v.id = r.reviewed_by WHERE r.id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$r['project_id'])) abort(403);
        if (Auth::is('inspector')) abort(403);
        return $r;
    }

    public function index(string $pid): void
    {
        Auth::require();
        $p = $this->project($pid);
        $list = DB::all('SELECT r.*, u.full_name AS submitter FROM progress_reports r LEFT JOIN users u ON u.id = r.submitted_by WHERE r.project_id = ? ORDER BY r.id DESC', [$p['id']]);
        View::render('progress/index', compact('p', 'list') + ['title' => 'گزارش‌های پیشرفت: ' . $p['name'], 'tab' => 'progress']);
    }

    public function queue(): void
    {
        Auth::require('admin', 'controller', 'employer');
        $list = DB::all('SELECT r.*, p.code, p.name, u.full_name AS submitter FROM progress_reports r JOIN projects p ON p.id = r.project_id
                         LEFT JOIN users u ON u.id = r.submitted_by WHERE r.status = "submitted" ORDER BY r.submitted_at');
        View::render('progress/queue', ['title' => 'گزارش‌های پیشرفت در انتظار بررسی', 'list' => $list]);
    }

    public function create(string $pid): void
    {
        $u = Auth::require('admin', 'controller', 'applicant');
        $p = $this->project($pid);
        try {
            $id = PR::createDraft((int)$p['id'], (int)$u['id']);
        } catch (\Throwable $e) {
            flash('warning', $e->getMessage());
            redirect('projects/' . $p['id'] . '/progress');
        }
        redirect('progress/' . $id);
    }

    public function show(string $id): void
    {
        Auth::require();
        $r = $this->report($id);
        View::render('progress/show', ['r' => $r, 'items' => PR::items((int)$r['id']), 'files' => PR::files((int)$r['id']), 'canEdit' => PR::canEdit($r),
            'canReview' => PR::canReview() && $r['status'] === 'submitted', 'problems' => $r['status'] === 'draft' ? PR::submitProblems($r) : [],
            'otpEnabled' => Otp::enabled(), 'title' => 'گزارش پیشرفت شماره ' . $r['report_no'] . ' — ' . $r['name']]);
    }

    public function save(string $id): void
    {
        $u = Auth::require('admin', 'controller', 'applicant');
        $r = $this->report($id);
        if (!PR::canEdit($r)) abort(409, 'گزارش ارسال‌شده قابل ویرایش نیست.');
        $errors = [];
        foreach (DB::all('SELECT id, wbs_code FROM progress_report_items WHERE report_id = ?', [$r['id']]) as $it) {
            $c = $it['wbs_code'];
            if (!isset($_POST['p'][$c])) continue;
            $pct = latin_digits(trim((string)$_POST['p'][$c]));
            $s = trim((string)($_POST['s'][$c] ?? ''));
            $f = trim((string)($_POST['f'][$c] ?? ''));
            if ($pct !== '' && (!is_numeric($pct) || $pct < 0 || $pct > 100)) { $errors[] = "بند $c: درصد باید بین ۰ تا ۱۰۰ باشد."; continue; }
            $sd = $s === '' ? null : Jalali::parse($s);
            $fd = $f === '' ? null : Jalali::parse($f);
            if (($s !== '' && !$sd) || ($f !== '' && !$fd)) { $errors[] = "بند $c: تاریخ نامعتبر است."; continue; }
            DB::update('progress_report_items', ['claimed_progress' => $pct === '' ? null : (float)$pct, 'actual_start' => $sd, 'actual_finish' => $fd,
                'note' => mb_substr(trim((string)($_POST['n'][$c] ?? '')), 0, 1000) ?: null], 'id = ?', [$it['id']]);
        }
        DB::update('progress_reports', ['note' => mb_substr(trim((string)post('note')), 0, 5000) ?: null, 'report_date' => Jalali::parse((string)post('report_date')) ?: $r['report_date']], 'id = ?', [$r['id']]);
        // evidence files: ev[wbs][] (multiple per row) and ev_general[]
        $n = 0;
        $leaves = array_column(DB::all('SELECT wbs_code FROM progress_report_items WHERE report_id = ?', [$r['id']]), 'wbs_code');
        foreach ($this->uploads('ev') as [$wbs, $file]) {
            if (!in_array($wbs, $leaves, true)) continue;
            try { PR::addFile($r, $wbs, $file, (int)$u['id']); $n++; } catch (\Throwable $e) { $errors[] = $file['name'] . ': ' . $e->getMessage(); }
        }
        foreach ($this->uploads('ev_general') as [, $file]) {
            try { PR::addFile($r, null, $file, (int)$u['id']); $n++; } catch (\Throwable $e) { $errors[] = $file['name'] . ': ' . $e->getMessage(); }
        }
        AuditLog::write('progress_report.save', 'progress_report', (int)$r['id'], ['files' => $n]);
        flash($errors ? 'warning' : 'success', $errors ? implode(' | ', $errors) : 'ذخیره شد' . ($n ? ' (' . fa_digits($n) . ' فایل بارگذاری شد)' : '') . '.');
        redirect('progress/' . $r['id']);
    }

    /** Flatten $_FILES[$key] (either [wbs][i] or [i]) to [[wbs|null, file]]. */
    private function uploads(string $key): array
    {
        $f = $_FILES[$key] ?? null;
        if (!$f || !is_array($f['name'])) return [];
        $out = [];
        $walk = function ($names, array $path) use (&$walk, &$out, $f) {
            foreach ($names as $k => $v) {
                $pp = [...$path, $k];
                if (is_array($v)) { $walk($v, $pp); continue; }
                $get = function (string $field) use ($f, $pp) { $x = $f[$field]; foreach ($pp as $p) $x = $x[$p]; return $x; };
                if ($get('error') === UPLOAD_ERR_NO_FILE) continue;
                $out[] = [count($pp) > 1 ? (string)$pp[0] : null, ['name' => $v, 'tmp_name' => $get('tmp_name'), 'error' => $get('error'), 'size' => $get('size'), 'type' => $get('type')]];
            }
        };
        $walk($f['name'], []);
        return $out;
    }

    public function msp(string $id): void
    {
        $u = Auth::require('admin', 'controller', 'applicant');
        $r = $this->report($id);
        if (!PR::canEdit($r)) abort(409);
        $f = $_FILES['msp'] ?? null;
        try {
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new \RuntimeException('فایل XML انتخاب نشده است.');
            if (strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'xml') throw new \RuntimeException('فایل mpp مستقیم خوانده نمی‌شود؛ در MS Project با File → Save As نوع XML ذخیره کنید.');
            $n = PR::fromMsp($r, $f, (int)$u['id']);
            AuditLog::write('progress_report.msp', 'progress_report', (int)$r['id'], ['items' => $n]);
            flash('success', 'فایل MSP با ساختار مبنا مطابقت داشت؛ ' . fa_digits($n) . ' بند از آن پر شد. اسناد مثبته را برای هر بند بارگذاری کنید.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('progress/' . $r['id']);
    }

    public function deleteFile(string $id, string $fid): void
    {
        Auth::require('admin', 'controller', 'applicant');
        $r = $this->report($id);
        if (!PR::canEdit($r)) abort(409);
        $f = DB::one('SELECT * FROM progress_report_files WHERE id = ? AND report_id = ?', [(int)$fid, $r['id']]) ?? abort(404);
        DB::run('DELETE FROM progress_report_files WHERE id = ?', [$f['id']]);
        AuditLog::write('progress_report.file_remove', 'progress_report', (int)$r['id'], ['file' => $f['original_name'], 'sha256' => $f['sha256']]);
        flash('info', 'فایل از گزارش برداشته شد.');
        redirect('progress/' . $r['id']);
    }

    public function file(string $fid): void
    {
        Auth::require();
        $f = DB::one('SELECT * FROM progress_report_files WHERE id = ?', [(int)$fid]) ?? abort(404);
        $this->report((string)$f['report_id']);
        FileStore::send($f['stored_path'], $f['original_name'], $f['sha256'], str_starts_with((string)$f['mime'], 'image/') || $f['mime'] === 'application/pdf');
    }

    public function otp(string $id): void
    {
        $u = Auth::require('admin', 'controller', 'applicant');
        $r = $this->report($id);
        $res = Otp::send((string)$u['mobile'], 'progress_submit', 'progress_report', (int)$r['id'], (int)$u['id'], 'تأیید گزارش پیشرفت');
        flash($res['ok'] ? 'info' : 'danger', $res['message']);
        redirect('progress/' . $r['id'] . '#submit');
    }

    public function submit(string $id): void
    {
        $u = Auth::require('admin', 'controller', 'applicant');
        $r = $this->report($id);
        if (!PR::canEdit($r)) abort(409);
        if (!post('confirm')) {
            flash('danger', 'برای ارسال، تیک تأیید صحت اطلاعات و اسناد را بزنید.');
            redirect('progress/' . $r['id'] . '#submit');
        }
        if ($p = PR::submitProblems($r)) {
            flash('danger', implode(' | ', $p));
            redirect('progress/' . $r['id'] . '#submit');
        }
        $otpId = null;
        if (Otp::enabled()) {
            $otpId = Otp::verify('progress_submit', 'progress_report', (int)$r['id'], (string)post('otp'));
            if (!$otpId) {
                flash('danger', 'کد تأیید پیامکی نادرست یا منقضی است.');
                redirect('progress/' . $r['id'] . '#submit');
            }
        }
        try {
            PR::submit($r, (int)$u['id'], $otpId);
            flash('success', 'گزارش تأیید و برای مشاور ارسال شد؛ از این پس قابل ویرایش نیست.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('progress/' . $r['id']);
    }

    public function review(string $id): void
    {
        $u = Auth::require('admin', 'controller');
        $r = $this->report($id);
        $accept = post('decision') === 'accept';
        $note = trim((string)post('review_note'));
        if (!$accept && mb_strlen($note) < 5) {
            flash('danger', 'دلیل برگشت را بنویسید.');
            redirect('progress/' . $r['id'] . '#review');
        }
        try {
            PR::review($r, $accept, (array)($_POST['a'] ?? []), (array)($_POST['rn'] ?? []), $note, (int)$u['id']);
            flash('success', $accept ? 'بررسی ثبت شد و پیشرفت تأییدشده در محاسبات اعمال شد.' : 'گزارش برای اصلاح به متقاضی برگشت داده شد.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('progress/' . $r['id']);
    }

    public function mspTemplate(string $pid): void
    {
        Auth::require();
        $p = $this->project($pid);
        $xml = MspBase::forProject($p);
        header('Content-Type: application/xml; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"WBS-{$p['code']}.xml\"; filename*=UTF-8''" . rawurlencode('MSP-مبنا-' . $p['code'] . '.xml'));
        echo $xml;
    }

    public function replaceBase(): void
    {
        Auth::require('admin');
        $f = $_FILES['base'] ?? null;
        try {
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new \RuntimeException('فایل انتخاب نشده است.');
            $t = MspBase::replace($f['tmp_name']);
            \App\Services\Seeder::wbs();
            AuditLog::write('msp_base.replace', 'settings', null, ['tasks' => count($t), 'sha256' => hash_file('sha256', MspBase::path())]);
            flash('success', 'فایل MSP مبنا جایگزین شد (' . fa_digits(count($t)) . ' فعالیت).');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('wbs');
    }

    public function baseFile(): void
    {
        Auth::require();
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="WBS_Solar_Progress_Monitoring.xml"');
        readfile(MspBase::path());
    }
}
