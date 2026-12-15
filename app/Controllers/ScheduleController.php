<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\View;
use App\Core\Xlsx;
use App\Services\FileStore;
use App\Services\Notify;
use App\Services\Otp;
use App\Services\ProgressService as PRS;
use App\Services\ScheduleImporter as SI;

final class ScheduleController
{
    public const KINDS = ['baseline' => 'برنامه پایه', 'recovery' => 'برنامه جبرانی'];
    public const STATUSES = ['draft' => 'پیش‌نویس', 'submitted' => 'در انتظار تأیید', 'approved' => 'تأییدشده', 'rejected' => 'ردشده', 'superseded' => 'جایگزین‌شده'];
    public const STATUS_COLORS = ['draft' => 'secondary', 'submitted' => 'warning text-dark', 'approved' => 'success', 'rejected' => 'danger', 'superseded' => 'light text-dark border'];

    private function project(string $id): array
    {
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$p['id'])) abort(403);
        return $p;
    }

    private function canEdit(): bool
    {
        return Auth::is('admin', 'controller', 'applicant');
    }

    public function index(string $pid): void
    {
        Auth::require();
        $p = $this->project($pid);
        $sum = PRS::summary((int)$p['id']);
        $curve = PRS::plannedCurve((int)$p['id']);
        $snaps = DB::all('SELECT snap_date, actual, claimed, planned FROM progress_snapshots WHERE project_id = ? ORDER BY snap_date', [$p['id']]);
        $versions = DB::all('SELECT s.*, u.full_name AS submitter, r.full_name AS reviewer FROM schedules s LEFT JOIN users u ON u.id = s.submitted_by
                             LEFT JOIN users r ON r.id = s.reviewed_by WHERE s.project_id = ? ORDER BY s.id DESC', [$p['id']]);
        $active = PRS::activeSchedule((int)$p['id']);
        $baseline = PRS::baseline((int)$p['id']);
        $forecast = DB::one('SELECT * FROM forecasts WHERE project_id = ?', [$p['id']]);
        $warnings = DB::all('SELECT * FROM warnings WHERE project_id = ? AND resolved_at IS NULL ORDER BY level DESC', [$p['id']]);
        View::render('schedule/index', compact('p', 'sum', 'curve', 'snaps', 'versions', 'active', 'baseline', 'forecast', 'warnings')
            + ['title' => 'برنامه و انحراف: ' . $p['name'], 'withChart' => true]);
    }

    public function create(string $pid): void
    {
        Auth::require('admin', 'controller', 'applicant');
        $p = $this->project($pid);
        $kind = query('kind') === 'recovery' ? 'recovery' : 'baseline';
        if ($kind === 'recovery' && !PRS::baseline((int)$p['id'])) {
            flash('warning', 'برنامه جبرانی پس از تأیید برنامه پایه قابل ثبت است.');
            redirect('projects/' . $p['id'] . '/schedule');
        }
        $prefill = [];
        if ($src = PRS::activeSchedule((int)$p['id']) ?? DB::one('SELECT * FROM schedules WHERE project_id = ? ORDER BY id DESC LIMIT 1', [$p['id']])) {
            foreach (DB::all('SELECT * FROM schedule_items WHERE schedule_id = ?', [$src['id']]) as $it) $prefill[$it['wbs_code']] = [$it['planned_start'], $it['planned_finish']];
        }
        if (isset($_SESSION['sched_leaves'][$p['id']])) {
            $prefill = $_SESSION['sched_leaves'][$p['id']]['leaves'] + $prefill;
        }
        $this->renderForm($p, $kind, $prefill);
    }

    private function renderForm(array $p, string $kind, array $prefill, array $errors = []): void
    {
        $items = DB::all('SELECT w.*, pw.weight AS pweight FROM wbs_items w LEFT JOIN project_wbs pw ON pw.wbs_code = w.code AND pw.project_id = ? ORDER BY w.sort_order', [$p['id']]);
        View::render('schedule/form', compact('p', 'kind', 'prefill', 'items', 'errors') + ['title' => self::KINDS[$kind] . ': ' . $p['name'],
            'importInfo' => $_SESSION['sched_leaves'][$p['id']] ?? null]);
    }

    public function import(string $pid): void
    {
        Auth::require('admin', 'controller', 'applicant');
        $p = $this->project($pid);
        $kind = post('kind') === 'recovery' ? 'recovery' : 'baseline';
        $f = $_FILES['file'] ?? null;
        try {
            if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new \RuntimeException('فایلی انتخاب نشده است.');
            $rows = SI::map(SI::parse($f['tmp_name'], $f['name']));
            $stored = FileStore::storeUpload($f, 'schedules/p' . $p['id']);
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
            redirect('projects/' . $p['id'] . '/schedule/new?kind=' . $kind);
        }
        $_SESSION['sched_import'][$p['id']] = ['rows' => $rows, 'file' => $stored, 'kind' => $kind, 'source' => strtolower(pathinfo($f['name'], PATHINFO_EXTENSION))];
        $leaves = DB::all('SELECT code, title, is_leaf, level FROM wbs_items ORDER BY sort_order');
        View::render('schedule/map', compact('p', 'rows', 'leaves', 'kind') + ['title' => 'تطبیق فعالیت‌ها با WBS', 'fileName' => $f['name']]);
    }

    public function applyMap(string $pid): void
    {
        Auth::require('admin', 'controller', 'applicant');
        $p = $this->project($pid);
        $imp = $_SESSION['sched_import'][$p['id']] ?? null;
        if (!$imp) redirect('projects/' . $p['id'] . '/schedule/new');
        $map = (array)($_POST['map'] ?? []);
        foreach ($imp['rows'] as $i => &$r) $r['wbs'] = ($map[$i] ?? '') !== '' ? (string)$map[$i] : null;
        unset($r);
        $leaves = SI::toLeaves($imp['rows']);
        $_SESSION['sched_leaves'][$p['id']] = ['leaves' => $leaves, 'file' => $imp['file'], 'source' => $imp['source'],
            'matched' => count(array_filter($imp['rows'], fn($r) => $r['wbs'])), 'total' => count($imp['rows'])];
        flash('info', sprintf('%s فعالیت از %s با WBS تطبیق داده شد؛ تاریخ %s بند پایه پر شد. جدول را کنترل و ذخیره کنید.',
            fa_digits($_SESSION['sched_leaves'][$p['id']]['matched']), fa_digits(count($imp['rows'])), fa_digits(count($leaves))));
        redirect('projects/' . $p['id'] . '/schedule/new?kind=' . $imp['kind']);
    }

    public function store(string $pid): void
    {
        $u = Auth::require('admin', 'controller', 'applicant');
        $p = $this->project($pid);
        $kind = post('kind') === 'recovery' ? 'recovery' : 'baseline';
        $items = [];
        $errors = [];
        $leaves = DB::all('SELECT code, title FROM wbs_items WHERE is_leaf = 1 ORDER BY sort_order');
        foreach ($leaves as $l) {
            $s = trim((string)($_POST['s'][$l['code']] ?? ''));
            $f = trim((string)($_POST['f'][$l['code']] ?? ''));
            if ($s === '' && $f === '') { $errors[$l['code']] = 'تاریخ شروع و پایان الزامی است.'; continue; }
            $sd = Jalali::parse($s);
            $fd = Jalali::parse($f);
            if (!$sd || !$fd) { $errors[$l['code']] = 'تاریخ نامعتبر'; continue; }
            if ($fd < $sd) { $errors[$l['code']] = 'پایان قبل از شروع است.'; continue; }
            $items[$l['code']] = [$sd, $fd];
        }
        if ($errors) {
            $prefill = [];
            foreach ($leaves as $l) {
                $prefill[$l['code']] = [Jalali::parse((string)($_POST['s'][$l['code']] ?? '')) ?? '', Jalali::parse((string)($_POST['f'][$l['code']] ?? '')) ?? ''];
            }
            flash('danger', 'برای همه بندهای پایه WBS تاریخ شروع و پایان معتبر وارد کنید (' . fa_digits(count($errors)) . ' بند ناقص).');
            $this->renderForm($p, $kind, $prefill, $errors);
            return;
        }
        $imp = $_SESSION['sched_leaves'][$p['id']] ?? null;
        $version = 1 + (int)DB::value('SELECT COUNT(*) FROM schedules WHERE project_id = ? AND kind = ?', [$p['id'], $kind]);
        $cod = max(array_map(fn($x) => $x[1], $items));
        $id = DB::tx(function () use ($p, $kind, $version, $imp, $items, $cod, $u) {
            $id = DB::insert('schedules', ['project_id' => $p['id'], 'kind' => $kind, 'version' => $version, 'source' => $imp['source'] ?? 'manual',
                'source_file' => $imp['file']['path'] ?? null, 'status' => 'draft', 'note' => mb_substr((string)post('note'), 0, 3000), 'cod_date' => $cod,
                'submitted_by' => $u['id'], 'created_at' => now_utc()]);
            foreach ($items as $code => [$s, $f]) DB::insert('schedule_items', ['schedule_id' => $id, 'wbs_code' => $code, 'planned_start' => $s, 'planned_finish' => $f]);
            return $id;
        });
        unset($_SESSION['sched_leaves'][$p['id']], $_SESSION['sched_import'][$p['id']]);
        AuditLog::write('schedule.create', 'schedule', $id, ['project' => $p['code'], 'kind' => $kind, 'version' => $version, 'file_sha256' => $imp['file']['sha256'] ?? null]);
        flash('success', 'پیش‌نویس برنامه ذخیره شد. برای تأیید مشاور آن را امضا و ارسال کنید.');
        redirect('schedules/' . $id);
    }

    private function sched(string $id): array
    {
        $s = DB::one('SELECT s.*, p.code, p.name, p.capacity_mw FROM schedules s JOIN projects p ON p.id = s.project_id WHERE s.id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$s['project_id'])) abort(403);
        return $s;
    }

    public function show(string $id): void
    {
        Auth::require();
        $s = $this->sched($id);
        $items = DB::all('SELECT si.*, w.title, pw.weight FROM schedule_items si JOIN wbs_items w ON w.code = si.wbs_code
                          LEFT JOIN project_wbs pw ON pw.wbs_code = si.wbs_code AND pw.project_id = ? WHERE si.schedule_id = ? ORDER BY w.sort_order', [$s['project_id'], $s['id']]);
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [$s['project_id']]);
        View::render('schedule/show', compact('s', 'items', 'p') + ['title' => self::KINDS[$s['kind']] . ' نسخه ' . $s['version'], 'otpEnabled' => Otp::enabled()]);
    }

    public function file(string $id): void
    {
        Auth::require();
        $s = $this->sched($id);
        if (!$s['source_file']) abort(404);
        FileStore::send($s['source_file'], basename($s['source_file']));
    }

    public function otp(string $id): void
    {
        $u = Auth::require();
        $s = $this->sched($id);
        $r = Otp::send((string)$u['mobile'], 'schedule_submit', 'schedule', (int)$s['id'], (int)$u['id'], 'ارسال برنامه زمان‌بندی');
        flash($r['ok'] ? 'info' : 'danger', $r['message']);
        redirect('schedules/' . $s['id']);
    }

    public function submit(string $id): void
    {
        Auth::require('admin', 'controller', 'applicant');
        $s = $this->sched($id);
        if ($s['status'] !== 'draft') abort(409);
        $otpId = null;
        if (Otp::enabled()) {
            $otpId = Otp::verify('schedule_submit', 'schedule', (int)$s['id'], (string)post('otp'));
            if (!$otpId) {
                flash('danger', 'کد تایید نادرست یا منقضی است.');
                redirect('schedules/' . $s['id']);
            }
        }
        DB::update('schedules', ['status' => 'submitted', 'submitted_by' => Auth::id(), 'submitted_at' => now_utc()], 'id = ?', [$s['id']]);
        $items = DB::all('SELECT wbs_code, planned_start, planned_finish FROM schedule_items WHERE schedule_id = ? ORDER BY wbs_code', [$s['id']]);
        AuditLog::write('schedule.submit', 'schedule', (int)$s['id'], ['otp' => $otpId, 'items_sha256' => hash('sha256', json_encode($items))]);
        Notify::role(['controller'], "برنامه زمان‌بندی {$s['code']} برای تأیید ارسال شد.", false);
        flash('success', 'برنامه برای تأیید مشاور ارسال شد.');
        redirect('schedules/' . $s['id']);
    }

    public function review(string $id): void
    {
        Auth::require('admin', 'controller');
        $s = $this->sched($id);
        if ($s['status'] !== 'submitted') abort(409);
        $approve = post('decision') === 'approve';
        $note = trim((string)post('note'));
        if (!$approve && mb_strlen($note) < 5) {
            flash('danger', 'دلیل رد را بنویسید.');
            redirect('schedules/' . $s['id']);
        }
        self::applyReview($s, $approve, $note);
        flash('success', $approve ? 'برنامه تأیید شد و مبنای محاسبه انحراف قرار گرفت.' : 'برنامه رد شد.');
        redirect('schedules/' . $s['id']);
    }

    /** Approve/reject a submitted schedule (also used by the API / MCP). */
    public static function applyReview(array $s, bool $approve, string $note): void
    {
        DB::tx(function () use ($s, $approve, $note) {
            if ($approve) {
                DB::run('UPDATE schedules SET status = "superseded" WHERE project_id = ? AND kind = ? AND status = "approved"', [$s['project_id'], $s['kind']]);
                if ($s['kind'] === 'baseline') {
                    DB::run('UPDATE schedules SET status = "superseded" WHERE project_id = ? AND kind = "recovery" AND status = "approved"', [$s['project_id']]);
                }
            }
            DB::update('schedules', ['status' => $approve ? 'approved' : 'rejected', 'review_note' => $note, 'reviewed_by' => Auth::id(), 'reviewed_at' => now_utc()], 'id = ?', [$s['id']]);
            if ($approve) {
                DB::update('projects', ['cod_planned' => $s['cod_date']], 'id = ?', [$s['project_id']]);
                foreach (DB::all('SELECT * FROM schedule_items WHERE schedule_id = ?', [$s['id']]) as $it) {
                    DB::run('UPDATE project_wbs SET planned_start = ?, planned_finish = ? WHERE project_id = ? AND wbs_code = ?', [$it['planned_start'], $it['planned_finish'], $s['project_id'], $it['wbs_code']]);
                }
            }
        });
        AuditLog::write($approve ? 'schedule.approve' : 'schedule.reject', 'schedule', (int)$s['id'], ['note' => $note]);
        if ($approve) PRS::snapshot((int)$s['project_id']);
        Notify::projectApplicants((int)$s['project_id'], 'برنامه زمان‌بندی ' . $s['code'] . ($approve ? ' تأیید شد.' : ' رد شد: ' . $note));
    }

    public function template(string $pid): void
    {
        Auth::require();
        $p = $this->project($pid);
        $rows = [];
        foreach (DB::all('SELECT w.code, w.title, pw.weight FROM wbs_items w JOIN project_wbs pw ON pw.wbs_code = w.code AND pw.project_id = ? WHERE w.is_leaf = 1 ORDER BY w.sort_order', [$p['id']]) as $w) {
            $rows[] = [$w['code'], $w['title'], (float)$w['weight'], '', ''];
        }
        Xlsx::download('قالب-برنامه-زمان‌بندی-' . $p['code'] . '.xlsx', ['کد WBS', 'شرح', 'وزن ٪', 'شروع (۱۴۰۵/۰۱/۰۱)', 'پایان'], $rows, 'برنامه');
    }
}
