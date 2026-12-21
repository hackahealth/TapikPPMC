<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\View;
use App\Services\ProjectService;

final class DashboardController
{
    public function index(): void
    {
        Auth::require();
        [$where, $params] = ProjectController::scopeWhere();
        $where .= " AND p.monitoring_paused=0";
        $projects = DB::all("SELECT id, code, name, investor, county, capacity_mw, operating_mw, status, lat, lng
                             FROM projects p WHERE $where ORDER BY row_no, id", $params);

        $total = count($projects);
        $cap = array_sum(array_map(fn($p) => (float)$p['capacity_mw'], $projects));
        $op = array_sum(array_map(fn($p) => (float)$p['operating_mw'], $projects));
        $byStatus = array_fill_keys(array_keys(ProjectService::STATUSES), ['n' => 0, 'mw' => 0.0]);
        $byCounty = [];
        foreach ($projects as $p) {
            $byStatus[$p['status']]['n']++;
            $byStatus[$p['status']]['mw'] += (float)$p['capacity_mw'];
            $c = $p['county'] ?: 'نامشخص';
            $byCounty[$c] ??= ['n' => 0, 'cap' => 0.0, 'op' => 0.0];
            $byCounty[$c]['n']++;
            $byCounty[$c]['cap'] += (float)$p['capacity_mw'];
            $byCounty[$c]['op'] += (float)$p['operating_mw'];
        }
        uasort($byCounty, fn($a, $b) => $b['cap'] <=> $a['cap']);
        $located = array_values(array_filter($projects, fn($p) => $p['lat'] !== null && $p['lng'] !== null));
        $withoutLocation = $total - count($located);

        if (Auth::is('inspector')) {
            redirect('inspect');
        }
        $scope = Auth::projectScope();
        $forecast6 = \App\Services\ForecastService::byMonth(6, $scope);
        $sc = $scope === null ? '' : ($scope ? ' AND w.project_id IN (' . implode(',', $scope) . ')' : ' AND 1=0');
        $warnings = DB::all("SELECT w.*, p.code, p.investor, p.id AS pid FROM warnings w JOIN projects p ON p.id = w.project_id
                             WHERE w.resolved_at IS NULL $sc ORDER BY w.level = 'red' DESC, w.first_seen LIMIT 40");
        $warnCount = DB::one("SELECT SUM(level='red') red, SUM(level='yellow') yellow, COUNT(DISTINCT CASE WHEN level='red' THEN project_id END) red_p FROM warnings w WHERE resolved_at IS NULL $sc");
        $avgProgress = (float)DB::value("SELECT AVG(x.a) FROM (SELECT pw.project_id, SUM(pw.weight * pw.approved_progress)/100 a FROM project_wbs pw
                                         JOIN wbs_items wi ON wi.code = pw.wbs_code AND wi.is_leaf = 1 JOIN projects p ON p.id = pw.project_id WHERE $where GROUP BY pw.project_id) x", $params);
        $queue = Auth::is('admin', 'controller') ? [
            'docs' => (int)DB::value('SELECT COUNT(*) FROM documents WHERE status = "submitted"'),
            'visits' => (int)DB::value('SELECT COUNT(*) FROM visits WHERE status IN ("submitted","quarantined") AND checkout_at IS NOT NULL'),
            'quarantine' => (int)DB::value('SELECT COUNT(*) FROM visit_media WHERE quarantine = "pending"'),
            'schedules' => (int)DB::value('SELECT COUNT(*) FROM schedules WHERE status = "submitted"'),
        ] : null;
        $sixMw = array_sum(array_map(fn($m) => $m['certain'] + $m['likely'], $forecast6));
        View::render('dashboard/index', compact('projects', 'total', 'cap', 'op', 'byStatus', 'byCounty', 'located', 'withoutLocation',
            'forecast6', 'warnings', 'warnCount', 'avgProgress', 'queue', 'sixMw')
            + ['title' => 'داشبورد', 'withMap' => true, 'withChart' => true]);
    }

    public function warnings(): void
    {
        Auth::require();
        $scope = Auth::projectScope();
        $sc = $scope === null ? '' : ($scope ? ' AND w.project_id IN (' . implode(',', $scope) . ')' : ' AND 1=0');
        $open = query('all') !== '1';
        $rows = DB::all("SELECT w.*, p.code, p.investor, p.name FROM warnings w JOIN projects p ON p.id = w.project_id
                         WHERE " . ($open ? 'w.resolved_at IS NULL' : '1=1') . " $sc ORDER BY w.resolved_at IS NULL DESC, w.level = 'red' DESC, w.first_seen DESC LIMIT 500");
        View::render('dashboard/warnings', ['title' => 'هشدارهای زودهنگام', 'rows' => $rows, 'open' => $open]);
    }

    public function schedules(): void
    {
        Auth::require('admin', 'controller');
        $rows = DB::all('SELECT s.*, p.code, p.investor, u.full_name AS submitter FROM schedules s JOIN projects p ON p.id = s.project_id
                         LEFT JOIN users u ON u.id = s.submitted_by WHERE s.status = "submitted" ORDER BY s.submitted_at');
        View::render('dashboard/schedules', ['title' => 'برنامه‌های در انتظار تأیید', 'rows' => $rows]);
    }
}
