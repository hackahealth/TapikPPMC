<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\View;
use App\Services\FileStore;
use App\Services\VisitService as VS;

final class VisitController
{
    public function index(): void
    {
        Auth::require('admin', 'controller', 'employer');
        $where = '1=1';
        $params = [];
        if (($s = query('status')) && isset(VS::STATUSES[$s])) { $where .= ' AND v.status = ?'; $params[] = $s; }
        $visits = DB::all("SELECT v.*, p.code, p.name, p.investor, u.full_name AS inspector,
                           (SELECT COUNT(*) FROM visit_media m WHERE m.visit_id = v.id) AS media_n
                           FROM visits v JOIN projects p ON p.id = v.project_id JOIN users u ON u.id = v.inspector_id
                           WHERE $where ORDER BY v.id DESC LIMIT 300", $params);
        View::render('visits/index', ['title' => 'بازدیدهای میدانی', 'visits' => $visits, 'p' => null]);
    }

    public function project(string $pid): void
    {
        Auth::require();
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)$pid]) ?? abort(404);
        if (!Auth::canViewProject((int)$p['id'])) abort(403);
        $statusFilter = Auth::is('applicant') ? ' AND v.status = "approved"' : '';
        $visits = DB::all("SELECT v.*, p.code, p.name, p.investor, u.full_name AS inspector,
                           (SELECT COUNT(*) FROM visit_media m WHERE m.visit_id = v.id) AS media_n
                           FROM visits v JOIN projects p ON p.id = v.project_id JOIN users u ON u.id = v.inspector_id
                           WHERE v.project_id = ? $statusFilter ORDER BY v.id DESC", [$p['id']]);
        $plans = DB::all('SELECT vp.*, u.full_name AS inspector FROM visit_plans vp LEFT JOIN users u ON u.id = vp.inspector_id
                          WHERE vp.project_id = ? AND vp.planned_date >= ? ORDER BY vp.planned_date LIMIT 10', [$p['id'], date('Y-m-d')]);
        View::render('visits/index', ['title' => 'بازدیدها: ' . $p['name'], 'visits' => $visits, 'p' => $p, 'plans' => $plans]);
    }

    private function find(string $id): array
    {
        $v = DB::one('SELECT v.*, p.code, p.name, p.investor, p.polygon_geojson, p.lat AS plat, p.lng AS plng, u.full_name AS inspector, r.full_name AS reviewer
                      FROM visits v JOIN projects p ON p.id = v.project_id JOIN users u ON u.id = v.inspector_id LEFT JOIN users r ON r.id = v.reviewed_by
                      WHERE v.id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$v['project_id']) && (int)$v['inspector_id'] !== Auth::id()) abort(403);
        if (Auth::is('applicant') && $v['status'] !== 'approved') abort(403);
        return $v;
    }

    public function show(string $id): void
    {
        Auth::require();
        $v = $this->find($id);
        $qFilter = Auth::is('admin', 'controller') || (int)$v['inspector_id'] === Auth::id() ? '' : ' AND quarantine IN ("none","approved")';
        $media = DB::all("SELECT * FROM visit_media WHERE visit_id = ? $qFilter ORDER BY id", [$v['id']]);
        $checks = DB::all('SELECT c.*, w.title AS wbs_title FROM visit_checks c JOIN wbs_items w ON w.code = c.wbs_code
                           WHERE c.visit_id = ? AND (c.result <> "na" OR c.observed_progress IS NOT NULL OR c.note <> "") ORDER BY w.sort_order, c.id', [$v['id']]);
        View::render('visits/show', compact('v', 'media', 'checks') + ['title' => 'بازدید ' . $v['code'], 'withMap' => true]);
    }

    public function review(string $id): void
    {
        $u = Auth::require('admin', 'controller');
        $v = $this->find($id);
        $approve = post('decision') === 'approve';
        if ($v['status'] === 'quarantined' && $approve && !Auth::is('admin')) abort(403, 'تأیید بازدید خارج از محدوده فقط با مدیر سامانه است.');
        VS::review($v, $approve, trim((string)post('note')), (int)$u['id']);
        flash('success', $approve ? 'بازدید تأیید شد و در پروفایل پروژه قرار گرفت.' : 'بازدید رد شد.');
        redirect('visits/' . $v['id']);
    }

    public function quarantine(): void
    {
        Auth::require('admin', 'controller');
        $items = DB::all('SELECT m.*, p.code, p.name, u.full_name AS uploader, v.status AS visit_status FROM visit_media m
                          JOIN projects p ON p.id = m.project_id JOIN users u ON u.id = m.user_id LEFT JOIN visits v ON v.id = m.visit_id
                          WHERE m.quarantine = "pending" ORDER BY m.id');
        View::render('visits/quarantine', ['title' => 'قرنطینه مدارک خارج از محدوده', 'items' => $items]);
    }

    public function decide(string $id): void
    {
        $u = Auth::require('admin');
        $m = DB::one('SELECT * FROM visit_media WHERE id = ? AND quarantine = "pending"', [(int)$id]) ?? abort(404);
        VS::decideMedia((int)$m['id'], post('decision') === 'approve', (int)$u['id'], (string)post('note'));
        flash('success', 'تصمیم ثبت شد.');
        redirect(post('back') === 'visit' && $m['visit_id'] ? 'visits/' . $m['visit_id'] : 'quarantine');
    }

    public function media(string $id): void
    {
        Auth::require();
        $m = DB::one('SELECT * FROM visit_media WHERE id = ?', [(int)$id]) ?? abort(404);
        $own = (int)$m['user_id'] === Auth::id();
        if (!$own && !Auth::canViewProject((int)$m['project_id'])) abort(403);
        if (!$own && !Auth::is('admin', 'controller') && !in_array($m['quarantine'], ['none', 'approved'], true)) abort(403);
        if (!$m['stored_path']) abort(404);
        FileStore::send($m['stored_path'], $m['original_name'] ?: 'media', $m['sha256'], true);
    }
}
