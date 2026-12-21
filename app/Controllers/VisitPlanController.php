<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\View;
use App\Services\VisitPlanService as VPS;

final class VisitPlanController
{
    private function period(): string
    {
        $p = latin_digits((string)(query('period') ?? post('period') ?? ''));
        return preg_match('/^1[34]\d{2}-(0[1-9]|1[0-2])$/', $p) ? $p : VPS::period(1);
    }

    public function index(): void
    {
        Auth::require('admin', 'controller', 'employer');
        $period = $this->period();
        $rows = DB::all('SELECT vp.*, p.code, p.name, p.investor, p.county, p.lat, p.lng, u.full_name AS inspector
                         FROM visit_plans vp JOIN projects p ON p.id = vp.project_id LEFT JOIN users u ON u.id = vp.inspector_id
                         WHERE vp.period = ? ORDER BY u.full_name, vp.planned_date, p.county', [$period]);
        $inspectors = DB::all('SELECT id, full_name FROM users WHERE role = "inspector" AND is_active = 1 ORDER BY full_name');
        $projects = DB::all('SELECT id, code, name, investor FROM projects WHERE monitoring_paused=0 ORDER BY row_no, id');
        $periods = [VPS::period(-1), VPS::period(0), VPS::period(1), VPS::period(2)];
        $counts = array_count_values(array_column($rows, 'status'));
        View::render('visit_plans/index', compact('period', 'rows', 'inspectors', 'projects', 'periods', 'counts') + [
            'title' => 'برنامه بازدید ' . VPS::label($period), 'workDays' => VPS::workingDays($period), 'withMap' => true]);
    }

    public function generate(): void
    {
        $u = Auth::require('admin', 'controller');
        $period = $this->period();
        try {
            $n = VPS::generate($period, (int)$u['id']);
            flash('success', 'پیش‌نویس برنامه با ' . fa_digits($n) . ' بازدید ساخته شد. پس از بررسی، تأیید کنید.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('visit-plans?period=' . $period);
    }

    public function approve(): void
    {
        $u = Auth::require('admin', 'controller');
        $period = $this->period();
        $n = VPS::approve($period, (int)$u['id']);
        flash($n ? 'success' : 'warning', $n ? fa_digits($n) . ' بازدید تأیید و به بازرسان اطلاع داده شد.' : 'پیش‌نویسی برای تأیید وجود ندارد.');
        redirect('visit-plans?period=' . $period);
    }

    public function store(): void
    {
        $u = Auth::require('admin', 'controller');
        $period = $this->period();
        $date = Jalali::parse((string)post('planned_date'));
        $pid = (int)post('project_id');
        if (!$date || !DB::value('SELECT id FROM projects WHERE monitoring_paused=0 AND id = ?', [$pid])) {
            flash('danger', 'نیروگاه و تاریخ را درست وارد کنید.');
            redirect('visit-plans?period=' . $period);
        }
        [$jy, $jm] = Jalali::fromGregorian((int)substr($date, 0, 4), (int)substr($date, 5, 2), (int)substr($date, 8, 2));
        $period = sprintf('%04d-%02d', $jy, $jm);
        $id = DB::insert('visit_plans', ['period' => $period, 'project_id' => $pid, 'inspector_id' => ((int)post('inspector_id')) ?: null, 'planned_date' => $date,
            'priority' => 1, 'status' => 'draft', 'auto' => 0, 'note' => mb_substr((string)post('note'), 0, 250) ?: 'دستی', 'created_at' => now_utc()]);
        AuditLog::write('visit_plan.add', 'visit_plan', $id, ['project' => $pid, 'date' => $date], (int)$u['id']);
        flash('success', 'بازدید به پیش‌نویس افزوده شد.');
        redirect('visit-plans?period=' . $period);
    }

    public function update(string $id): void
    {
        $u = Auth::require('admin', 'controller');
        $row = DB::one('SELECT * FROM visit_plans WHERE id = ?', [(int)$id]) ?? abort(404);
        $data = [];
        if (post('action') === 'cancel') {
            $data['status'] = 'cancelled';
        } else {
            if ($d = Jalali::parse((string)post('planned_date'))) $data['planned_date'] = $d;
            if (post('inspector_id') !== null) $data['inspector_id'] = ((int)post('inspector_id')) ?: null;
            $data['auto'] = 0;
        }
        DB::update('visit_plans', $data, 'id = ?', [$row['id']]);
        AuditLog::write('visit_plan.update', 'visit_plan', (int)$row['id'], $data, (int)$u['id']);
        if ($row['status'] === 'approved' && !empty($data['inspector_id'] ?? $row['inspector_id'])) {
            $p = DB::one('SELECT name FROM projects WHERE id = ?', [$row['project_id']]);
            \App\Services\Notify::user((int)($data['inspector_id'] ?? $row['inspector_id']), 'تغییر برنامه بازدید: ' . $p['name'] . ' — ' .
                (($data['status'] ?? '') === 'cancelled' ? 'لغو شد' : fa_digits(Jalali::format($data['planned_date'] ?? $row['planned_date']))));
        }
        flash('success', 'ذخیره شد.');
        redirect('visit-plans?period=' . $row['period']);
    }

    public function export(): void
    {
        Auth::require('admin', 'controller', 'employer');
        $period = $this->period();
        $rows = DB::all('SELECT vp.*, p.code, p.name, p.investor, p.county, u.full_name AS inspector FROM visit_plans vp JOIN projects p ON p.id = vp.project_id
                         LEFT JOIN users u ON u.id = vp.inspector_id WHERE vp.period = ? ORDER BY vp.planned_date, u.full_name', [$period]);
        $data = [];
        foreach ($rows as $r) $data[] = [Jalali::format($r['planned_date']), jweekday($r['planned_date']), $r['inspector'] ?? '', $r['code'], $r['name'], $r['investor'], $r['county'], VPS::STATUSES[$r['status']], $r['note']];
        \App\Core\Xlsx::download('visit-plan-' . $period . '.xlsx', ['تاریخ', 'روز', 'بازرس', 'کد', 'نیروگاه', 'متقاضی', 'شهرستان', 'وضعیت', 'توضیح'], $data, 'Plan');
    }
}
