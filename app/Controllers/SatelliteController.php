<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\View;
use App\Services\FileStore;
use App\Services\SatelliteService as SS;

final class SatelliteController
{
    private function project(string $id): array
    {
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$p['id'])) abort(403);
        return $p;
    }

    public function index(string $pid): void
    {
        Auth::require();
        $p = $this->project($pid);
        $images = DB::all('SELECT * FROM satellite_images WHERE project_id = ? AND stored_path <> "" ORDER BY captured_at DESC', [$p['id']]);
        View::render('satellite/index', compact('p', 'images') + ['title' => 'تصاویر ماهواره‌ای: ' . $p['name'], 'withMap' => true, 'bbox' => SS::bbox($p), 'configured' => SS::configured()]);
    }

    public function fetch(string $pid): void
    {
        $u = Auth::require('admin', 'controller');
        $p = $this->project($pid);
        try {
            $r = SS::fetchSentinel($p, max(5, min(120, (int)post('days', 30))), (int)$u['id']);
            flash('success', !empty($r['skipped']) ? 'تصویر ' . fa_digits(Jalali::format($r['date'])) . ' قبلاً دریافت شده است.' : 'تصویر Sentinel-2 تاریخ ' . fa_digits(Jalali::format($r['date'])) . ' دریافت شد.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('projects/' . $p['id'] . '/satellite');
    }

    public function upload(string $pid): void
    {
        $u = Auth::require('admin', 'controller');
        $p = $this->project($pid);
        $date = Jalali::parse((string)post('captured_at'));
        $src = (string)post('source');
        $f = $_FILES['file'] ?? null;
        try {
            if (!$date || !isset(SS::SOURCES[$src])) throw new \RuntimeException('تاریخ تصویر و منبع را وارد کنید.');
            $info = $f && $f['error'] === UPLOAD_ERR_OK ? @getimagesize($f['tmp_name']) : false;
            if (!$info || !in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) throw new \RuntimeException('تصویر PNG یا JPG بارگذاری کنید.');
            $bbox = SS::bbox($p);
            $b = trim((string)post('bbox'));
            if ($b !== '' && count(array_filter(explode(',', latin_digits($b)), 'is_numeric')) === 4) $bbox = array_map('floatval', explode(',', latin_digits($b)));
            if (!$bbox) throw new \RuntimeException('محدوده تصویر مشخص نیست؛ ابتدا موقعیت نیروگاه را ثبت کنید یا bbox وارد کنید.');
            $s = FileStore::storeUpload($f, 'satellite/p' . $p['id']);
            $res = latin_digits((string)post('resolution_m'));
            $id = DB::insert('satellite_images', ['project_id' => $p['id'], 'source' => $src, 'captured_at' => $date, 'resolution_m' => is_numeric($res) ? (float)$res : null,
                'stored_path' => $s['path'], 'sha256' => $s['sha256'], 'bbox' => implode(',', $bbox), 'note' => mb_substr((string)post('note'), 0, 250),
                'created_by' => $u['id'], 'created_at' => now_utc()]);
            AuditLog::write('satellite.upload', 'project', (int)$p['id'], ['image' => $id, 'source' => $src, 'sha256' => $s['sha256']]);
            flash('success', 'تصویر ثبت شد.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('projects/' . $p['id'] . '/satellite');
    }

    public function reportReview(string $id): void
    {
        $u = Auth::require('admin','controller');
        $i = DB::one('SELECT * FROM satellite_images WHERE id=?',[(int)$id]) ?? abort(404);
        $p = $this->project((string)$i['project_id']);
        $decision = (string)post('decision');
        if (!in_array($decision,['approved','rejected'],true)) abort(400);
        DB::update('satellite_images',['report_status'=>$decision,'report_reviewed_by'=>$u['id'],'report_reviewed_at'=>now_utc()],'id=?',[$i['id']]);
        AuditLog::write('satellite.report_review','project',(int)$p['id'],['image'=>(int)$i['id'],'before'=>$i['report_status'],'after'=>$decision],(int)$u['id']);
        flash('success',$decision==='approved'?'تصویر برای درج در گزارش تأیید شد.':'تصویر برای گزارش رد شد.');
        redirect('projects/'.$p['id'].'/satellite');
    }

    public function image(string $id): void
    {
        Auth::require();
        $i = DB::one('SELECT * FROM satellite_images WHERE id = ?', [(int)$id]) ?? abort(404);
        if (!Auth::canViewProject((int)$i['project_id'])) abort(403);
        FileStore::send($i['stored_path'], basename($i['stored_path']), $i['sha256'], true);
    }
}
