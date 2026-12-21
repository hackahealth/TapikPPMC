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

    /** Photo & video gallery of all visits of a plant. */
    public function gallery(string $pid): void
    {
        Auth::require();
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)$pid]) ?? abort(404);
        if (!Auth::canViewProject((int)$p['id'])) abort(403);
        $type = in_array(query('type'), ['photo', 'video'], true) ? query('type') : null;
        $groups = [];
        foreach (VS::gallery((int)$p['id'], $type) as $m) {
            $k = (int)$m['visit_id'];
            $groups[$k] ??= ['visit_id' => $k, 'date' => $m['checkin_at'], 'inspector' => $m['inspector'], 'status' => $m['visit_status'], 'media' => []];
            $groups[$k]['media'][] = $m;
        }
        View::render('visits/gallery', ['title' => 'گالری عکس و فیلم: ' . $p['name'], 'p' => $p, 'groups' => $groups, 'type' => $type]);
    }

    /** Add photos/videos to a visit from the panel (several files at once). */
    public function upload(string $id): void
    {
        $u = Auth::require();
        $v = $this->find($id);
        if (!VS::canAddMedia($v)) abort(403);
        $files = $_FILES['files'] ?? null;
        $ok = 0; $q = 0; $ai = 0; $errors = [];
        $n = $files ? count((array)$files['name']) : 0;
        for ($i = 0; $i < $n; $i++) {
            $err = (int)$files['error'][$i];
            $name = (string)$files['name'][$i];
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            if ($err !== UPLOAD_ERR_OK) { $errors[] = $name . ': حجم بیش از حد مجاز هاست'; continue; }
            try {
                $r = VS::attach($v, (int)$u['id'], $files['tmp_name'][$i], $name, (string)post('caption'), null, null, post('wbs_code') ?: null, 'web', null, post('prestamped') === '1');
                $ok++;
                if ($r['quarantine'] === 'pending') $q++;
                if ($r['type'] === 'audio' && post('audio_report') === '1' && \App\Services\AudioReport::configured()) {
                    try {
                        @set_time_limit(300);
                        \App\Services\AudioReport::process((int)$r['id'], (int)$u['id']);
                        $ai++;
                    } catch (\Throwable $e) {
                        $errors[] = $name . ' (تبدیل صدا): ' . $e->getMessage();
                    }
                }
            } catch (\Throwable $e) {
                $errors[] = $name . ': ' . $e->getMessage();
            }
        }
        if ($ok) flash('success', fa_digits((string)$ok) . ' فایل اضافه شد' . ($q ? '؛ ' . fa_digits((string)$q) . ' مورد تا تأیید مدیر در قرنطینه است' : '')
            . ($ai ? '؛ گزارش صوتی به پیش‌نویس گزارش بازدید تبدیل شد' : '') . '.');
        // remember the watermark choice for this user (used by the bot and the API too)
        $ps = post('prestamped') === '1' ? 1 : 0;
        if ($ps !== (int)$u['photos_prestamped']) DB::update('users', ['photos_prestamped' => $ps], 'id = ?', [$u['id']]);
        if ($errors) flash('danger', implode(' — ', $errors));
        if (!$ok && !$errors) flash('warning', 'فایلی انتخاب نشده است.');
        redirect('visits/' . $v['id'] . '#gallery');
    }

    /** Turn a voice report of a visit into the draft written report (Gemini). */
    public function transcribe(string $id): void
    {
        $u = Auth::require();
        $m = DB::one('SELECT * FROM visit_media WHERE id = ? AND type = "audio"', [(int)$id]) ?? abort(404);
        $v = $m['visit_id'] ? $this->find((string)$m['visit_id']) : abort(404);
        if (!VS::canAddMedia($v)) abort(403);
        try {
            @set_time_limit(300);
            $r = \App\Services\AudioReport::process((int)$m['id'], (int)$u['id']);
            flash('success', 'متن صدا استخراج شد' . ($r['applied'] ? ' و گزارش بازدید (پیش‌نویس) به‌روز شد.' : '.'));
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('visits/' . $v['id']);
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
        FileStore::send($m['stored_path'], $m['original_name'] ?: 'media', $m['sha256'], $m['type'] !== 'file');
    }
}
