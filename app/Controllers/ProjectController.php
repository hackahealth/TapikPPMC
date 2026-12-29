<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\View;
use App\Core\Xlsx;
use App\Services\ProjectService;

final class ProjectController
{
    /** SQL WHERE fragment restricting projects to the user's scope. */
    public static function scopeWhere(string $alias = 'p'): array
    {
        $scope = Auth::projectScope();
        if ($scope === null) {
            return ['1=1', []];
        }
        if (!$scope) {
            return ['1=0', []];
        }
        return ["$alias.id IN (" . implode(',', array_fill(0, count($scope), '?')) . ')', $scope];
    }

    private function filtered(): array
    {
        [$where, $params] = self::scopeWhere();
        if ($q = query('q')) {
            $where .= ' AND (p.name LIKE ? OR p.investor LIKE ? OR p.code LIKE ? OR p.permit_no LIKE ? OR p.substation LIKE ?)';
            array_push($params, ...array_fill(0, 5, '%' . $q . '%'));
        }
        if ($c = query('county')) {
            $where .= ' AND p.county = ?';
            $params[] = $c;
        }
        if (($s = query('status')) && isset(ProjectService::STATUSES[$s])) {
            $where .= ' AND p.status = ?';
            $params[] = $s;
        }
        if ($t = query('contract_type')) {
            $where .= ' AND p.contract_type = ?';
            $params[] = $t;
        }
        return DB::all("SELECT p.*, (SELECT COALESCE(SUM(pw.weight * pw.approved_progress)/100,0) FROM project_wbs pw
                         JOIN wbs_items w ON w.code = pw.wbs_code AND w.is_leaf = 1 WHERE pw.project_id = p.id) AS progress
                        FROM projects p WHERE $where ORDER BY p.row_no IS NULL, p.row_no, p.id", $params);
    }

    public function index(): void
    {
        Auth::require();
        $projects = $this->filtered();
        [$where, $params] = self::scopeWhere();
        $counties = array_column(DB::all("SELECT DISTINCT county FROM projects p WHERE $where AND county IS NOT NULL ORDER BY county", $params), 'county');
        $types = array_column(DB::all("SELECT DISTINCT contract_type FROM projects p WHERE $where AND contract_type IS NOT NULL ORDER BY contract_type", $params), 'contract_type');
        View::render('projects/index', compact('projects', 'counties', 'types') + ['title' => 'فهرست نیروگاه‌ها']);
    }

    public function export(): void
    {
        Auth::require();
        $rows = array_map([ProjectService::class, 'exportRow'], $this->filtered());
        $name = 'فهرست-نیروگاه‌ها-' . Jalali::format(date('Y-m-d'), 'Y-m-d');
        if (query('format') === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header("Content-Disposition: attachment; filename=\"projects.csv\"; filename*=UTF-8''" . rawurlencode($name . '.csv'));
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ProjectService::headers(), ',', '"', '\\');
            foreach ($rows as $r) {
                fputcsv($out, $r, ',', '"', '\\');
            }
            exit;
        }
        Xlsx::download($name . '.xlsx', ProjectService::headers(), $rows, 'نیروگاه‌ها');
    }

    public function template(): void
    {
        Auth::require('admin', 'controller');
        $sample = [1, '', '', 'ص/1404/100/0000', 'تابلوی سبز بورس انرژی', 'نام شرکت متقاضی', 'اردکان', '', 'نام پست', 20, 10, 0,
            '1405/12/29', 'نام رابط', '09120000000', '', '', '', 31.9, 54.1, '1405/01/15', '1406/06/31', ProjectService::STATUSES['development'], ''];
        Xlsx::download('قالب-ورود-نیروگاه‌ها.xlsx', ProjectService::headers(), [$sample], 'نیروگاه‌ها');
    }

    public function importForm(): void
    {
        Auth::require('admin', 'controller');
        View::render('projects/import', ['title' => 'ورود نیروگاه‌ها از اکسل', 'preview' => null]);
    }

    public function importPreview(): void
    {
        Auth::require('admin', 'controller');
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
            flash('danger', 'فایلی انتخاب نشده یا بارگذاری ناموفق بود.');
            redirect('projects/import');
        }
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        try {
            $rows = match ($ext) {
                'xlsx' => Xlsx::read($f['tmp_name']),
                'csv', 'txt' => Xlsx::readCsv($f['tmp_name']),
                default => throw new \RuntimeException('فقط فایل xlsx یا csv پذیرفته می‌شود. فایل xls قدیمی را در اکسل با فرمت xlsx ذخیره کنید.'),
            };
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
            redirect('projects/import');
        }
        // header = first row that maps at least 2 known columns (title rows above the table are skipped)
        $map = [];
        $headerIdx = null;
        foreach (array_slice($rows, 0, 10, true) as $i => $r) {
            $m = ProjectService::mapHeader($r);
            if (count($m) >= 2) {
                $map = $m;
                $headerIdx = $i;
                break;
            }
        }
        if ($headerIdx === null) {
            flash('danger', 'سطر عنوان ستون‌ها شناسایی نشد. از قالب نمونه استفاده کنید.');
            redirect('projects/import');
        }
        $items = [];
        foreach (array_slice($rows, $headerIdx + 1) as $n => $raw) {
            if (!array_filter($raw, fn($v) => trim((string)$v) !== '')) {
                continue;
            }
            [$d, $errors] = ProjectService::parseRow($raw, $map);
            $existing = $errors ? null : ProjectService::findExisting($d);
            $items[] = [
                'line' => $headerIdx + $n + 2,
                'data' => $d,
                'errors' => $errors,
                'action' => $errors ? 'error' : ($existing ? 'update' : 'create'),
                'existing_id' => $existing['id'] ?? null,
                'existing_code' => $existing['code'] ?? null,
            ];
        }
        $token = bin2hex(random_bytes(12));
        file_put_contents(APP_ROOT . "/storage/tmp/import_$token.json", json_encode(['user' => Auth::id(), 'items' => $items, 'file' => $f['name']], JSON_UNESCAPED_UNICODE));
        View::render('projects/import', [
            'title' => 'پیش‌نمایش ورود از اکسل',
            'preview' => $items,
            'mapped' => array_values($map),
            'token' => $token,
            'fileName' => $f['name'],
        ]);
    }

    public function importConfirm(): void
    {
        Auth::require('admin', 'controller');
        $token = preg_replace('/[^a-f0-9]/', '', (string)post('token'));
        $file = APP_ROOT . "/storage/tmp/import_$token.json";
        $payload = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!$payload || (int)$payload['user'] !== Auth::id()) {
            flash('danger', 'اطلاعات پیش‌نمایش منقضی شده است. دوباره فایل را بارگذاری کنید.');
            redirect('projects/import');
        }
        $overwriteEmpty = post('overwrite_empty') === '1';
        $created = $updated = $skipped = 0;
        DB::tx(function () use ($payload, $overwriteEmpty, &$created, &$updated, &$skipped) {
            foreach ($payload['items'] as $it) {
                if ($it['action'] === 'error') {
                    $skipped++;
                    continue;
                }
                $d = $it['data'];
                $existing = ProjectService::findExisting($d);
                if ($existing) {
                    if (!$overwriteEmpty) {
                        $d = array_filter($d, fn($v) => $v !== null);
                    }
                    unset($d['code']);
                    ProjectService::update((int)$existing['id'], $d);
                    $updated++;
                } else {
                    ProjectService::create($d);
                    $created++;
                }
            }
        });
        @unlink($file);
        AuditLog::write('project.import', 'project', null, ['file' => $payload['file'], 'created' => $created, 'updated' => $updated, 'skipped' => $skipped]);
        flash('success', sprintf('ورود انجام شد: %s نیروگاه جدید، %s به‌روزرسانی، %s ردیف دارای خطا رد شد.', fa_digits($created), fa_digits($updated), fa_digits($skipped)));
        redirect('projects');
    }

    private function find(string $id): array
    {
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [(int)$id]);
        if (!$p) {
            abort(404);
        }
        if (!Auth::canViewProject((int)$p['id'])) {
            abort(403);
        }
        return $p;
    }

    public function show(string $id): void
    {
        Auth::require();
        $p = $this->find($id);
        $wbs = DB::all('SELECT w.*, pw.weight AS pweight, pw.approved_progress, pw.claimed_progress
                        FROM wbs_items w LEFT JOIN project_wbs pw ON pw.wbs_code = w.code AND pw.project_id = ?
                        ORDER BY w.sort_order', [$p['id']]);
        $liaison = DB::one('SELECT l.mobile,u.full_name FROM project_liaisons l JOIN users u ON u.id=l.user_id
            JOIN project_members m ON m.project_id=l.project_id AND m.user_id=l.owner_id WHERE l.project_id=? AND u.mobile=l.mobile AND u.is_active=1',[$p['id']]);
        $members = DB::all('SELECT u.id, u.full_name, u.role, u.mobile, u.organization FROM project_members m
                            JOIN users u ON u.id = m.user_id WHERE m.project_id = ? ORDER BY u.role, u.full_name', [$p['id']]);
        $allUsers = Auth::canManageProjects()
            ? DB::all("SELECT id, full_name, role, organization FROM users WHERE is_active = 1 AND role IN ('inspector','applicant') ORDER BY role, full_name")
            : [];
        $log = DB::all("SELECT a.*, u.full_name FROM activity_log a LEFT JOIN users u ON u.id = a.user_id
                        WHERE a.entity = 'project' AND a.entity_id = ? ORDER BY a.id DESC LIMIT 20", [(string)$p['id']]);
        $progress = ProjectService::progress((int)$p['id']);
        View::render('projects/show', compact('p', 'wbs', 'members', 'liaison', 'allUsers', 'log', 'progress') + ['title' => $p['name'], 'withMap' => true]);
    }

    public function approveAdminProgress(string $id): void
    {
        $u = Auth::require('admin');
        $p = $this->find($id);
        $values = post('progress',[]);
        $items = [];
        $reason = (string)post('reason','');
        if (is_array($values)) {
            foreach ($values as $w=>$raw) {
                if (!is_string($raw)) { flash('danger','درصد نامعتبر است.'); redirect('projects/'.$p['id'].'#admin-progress'); }
                $s = trim(latin_digits($raw));
                if ($s === '') continue;
                if (!is_numeric($s)) { flash('danger','درصد نامعتبر است.'); redirect('projects/'.$p['id'].'#admin-progress'); }
                $items[] = ['wbs'=>(string)$w,'progress'=>(float)$s,'reason'=>$reason];
            }
        }
        $visit = trim(latin_digits((string)post('visit_id','')));
        if ($visit !== '' && !ctype_digit($visit)) { flash('danger','شناسه بازدید نامعتبر است.'); redirect('projects/'.$p['id'].'#admin-progress'); }
        try {
            $r = \App\Services\AdminProgressService::approve((int)$p['id'],$u,null,[
                'date'=>latin_digits((string)post('date','')), 'visit_id'=>$visit === '' ? null : (int)$visit,
                'request_id'=>(string)post('request_id',''), 'confirm'=>post('confirm') === '1', 'items'=>$items]);
            flash('success','پیشرفت مدیریتی ثبت شد: '.num($r['progress']['actual'],2).'٪');
        } catch (\DomainException $e) { flash('danger','ثبت انجام نشد: '.$e->getMessage()); }
        redirect('projects/'.$p['id'].'#admin-progress');
    }

    public function create(): void
    {
        Auth::require('admin', 'controller');
        View::render('projects/form', ['withMap' => true, 'title' => 'ثبت نیروگاه جدید', 'p' => ['geofence_margin_m' => 200, 'status' => 'development'], 'errors' => []]);
    }

    public function edit(string $id): void
    {
        Auth::require('admin', 'controller');
        $p = $this->find($id);
        View::render('projects/form', ['withMap' => true, 'title' => 'ویرایش شناسنامه: ' . $p['name'], 'p' => $p, 'errors' => []]);
    }

    private function formData(?int $id = null): array
    {
        $d = [];
        $errors = [];
        $str = ['code', 'name', 'investor', 'permit_no', 'contract_type', 'county', 'location_desc', 'substation',
            'connection_permit_validity', 'employer_rep_name', 'applicant_rep_name', 'applicant_rep_mobile', 'epc_contractor', 'notes'];
        foreach ($str as $f) {
            $v = post($f);
            $d[$f] = ($v === null || $v === '') ? null : mb_substr((string)$v, 0, $f === 'notes' ? 5000 : 250);
        }
        foreach (['voltage_kv', 'capacity_mw', 'operating_mw', 'lat', 'lng'] as $f) {
            $v = str_replace([',', '٬'], '', latin_digits((string)post($f, '')));
            if ($v === '') {
                $d[$f] = null;
            } elseif (is_numeric($v)) {
                $d[$f] = (float)$v;
            } else {
                $d[$f] = null;
                $errors[$f] = 'مقدار عددی معتبر وارد کنید.';
            }
        }
        $d['geofence_margin_m'] = max(0, min(5000, (int)latin_digits((string)post('geofence_margin_m', '200'))));
        $d['row_no'] = ($r = latin_digits((string)post('row_no', ''))) !== '' && ctype_digit($r) ? (int)$r : null;
        $d['employer_rep_mobile'] = normalize_mobile(post('employer_rep_mobile')) ?: null;
        foreach (['start_date', 'cod_planned', 'forecast_override_date'] as $f) {
            $v = (string)post($f, '');
            $d[$f] = $v === '' ? null : Jalali::parse($v);
            if ($v !== '' && $d[$f] === null) {
                $errors[$f] = 'تاریخ را به شکل ۱۴۰۵/۰۸/۲۳ وارد کنید.';
            }
        }
        $status = (string)post('status');
        $d['status'] = isset(ProjectService::STATUSES[$status]) ? $status : 'development';

        $poly = trim((string)post('polygon_geojson', ''));
        if ($poly !== '') {
            $g = json_decode($poly, true);
            $geom = $g['geometry'] ?? $g;
            if (($geom['type'] ?? '') !== 'Polygon' || count($geom['coordinates'][0] ?? []) < 4) {
                $errors['polygon_geojson'] = 'محدوده نیروگاه معتبر نیست.';
            } else {
                $d['polygon_geojson'] = json_encode(['type' => 'Polygon', 'coordinates' => $geom['coordinates']]);
                $d['area_ha'] = ProjectService::polygonAreaHa($d['polygon_geojson']);
                if ($d['lat'] === null || $d['lng'] === null) { // centroid
                    $ring = $geom['coordinates'][0];
                    if ($ring[0] == end($ring)) {
                        array_pop($ring);
                    }
                    $d['lng'] = array_sum(array_column($ring, 0)) / count($ring);
                    $d['lat'] = array_sum(array_column($ring, 1)) / count($ring);
                }
            }
        } else {
            $d['polygon_geojson'] = null;
            $d['area_ha'] = null;
        }
        if (empty($d['investor'])) $errors['investor'] = 'نام متقاضی الزامی است.';
        if (!isset($errors['capacity_mw']) && ($d['capacity_mw'] === null || $d['capacity_mw'] <= 0)) $errors['capacity_mw'] = 'ظرفیت قراردادی الزامی است.';
        if ($d['lat'] !== null && ($d['lat'] < 24 || $d['lat'] > 40)) $errors['lat'] = 'عرض جغرافیایی خارج از ایران است.';
        if ($d['lng'] !== null && ($d['lng'] < 44 || $d['lng'] > 64)) $errors['lng'] = 'طول جغرافیایی خارج از ایران است.';
        if ($d['code']) {
            if (!preg_match('/^[A-Za-z0-9\-_.]{2,30}$/', $d['code'])) {
                $errors['code'] = 'کد فقط حروف لاتین، عدد و خط تیره.';
            } elseif (DB::value('SELECT id FROM projects WHERE code = ? AND id <> ?', [$d['code'], $id ?? 0])) {
                $errors['code'] = 'این کد قبلاً ثبت شده است.';
            }
        } elseif ($id) {
            unset($d['code']);
        }
        $d['monitoring_paused'] = (int)(bool)post('monitoring_paused');
        return [$d, $errors];
    }

    private function handleLogo(int $id): ?string
    {
        $f = $_FILES['logo'] ?? null;
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 1024 * 1024) {
            flash('warning', 'لوگو بارگذاری نشد (حداکثر ۱ مگابایت).');
            return null;
        }
        $info = @getimagesize($f['tmp_name']);
        $ext = match ($info['mime'] ?? '') {
            'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', default => null,
        };
        if (!$ext) {
            flash('warning', 'لوگو باید PNG، JPG یا WEBP باشد.');
            return null;
        }
        $name = 'logos/p' . $id . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], APP_ROOT . '/storage/uploads/' . $name)) {
            flash('warning', 'ذخیره لوگو ناموفق بود. دسترسی پوشه storage را بررسی کنید.');
            return null;
        }
        AuditLog::write('project.logo', 'project', $id, ['sha256' => hash_file('sha256', APP_ROOT . '/storage/uploads/' . $name)]);
        return $name;
    }

    public function store(): void
    {
        Auth::require('admin', 'controller');
        [$d, $errors] = $this->formData();
        if ($errors) {
            View::render('projects/form', ['withMap' => true, 'title' => 'ثبت نیروگاه جدید', 'p' => $d + $_POST, 'errors' => $errors]);
            return;
        }
        $id = ProjectService::create($d);
        if ($logo = $this->handleLogo($id)) {
            DB::update('projects', ['logo_path' => $logo], 'id = ?', [$id]);
        }
        flash('success', 'نیروگاه ثبت شد.');
        redirect('projects/' . $id);
    }

    public function update(string $id): void
    {
        Auth::require('admin', 'controller');
        $p = $this->find($id);
        [$d, $errors] = $this->formData((int)$p['id']);
        if ($errors) {
            View::render('projects/form', ['withMap' => true, 'title' => 'ویرایش شناسنامه: ' . $p['name'], 'p' => array_merge($p, $_POST), 'errors' => $errors]);
            return;
        }
        if (!$d['name']) {
            $d['name'] = ProjectService::defaultName($d);
        }
        if ($logo = $this->handleLogo((int)$p['id'])) {
            $d['logo_path'] = $logo;
        }
        ProjectService::update((int)$p['id'], $d);
        if (Auth::is('admin') && post('approve_location')) {
            ProjectService::approveLocation($this->find($id),(int)Auth::id());
        }
        flash('success', 'شناسنامه نیروگاه ذخیره شد.');
        redirect('projects/' . $p['id']);
    }

    public function logo(string $id): void
    {
        Auth::require();
        $p = $this->find($id);
        $path = $p['logo_path'] ? APP_ROOT . '/storage/uploads/' . $p['logo_path'] : null;
        if (!$path || !is_file($path) || str_contains($p['logo_path'], '..')) {
            abort(404);
        }
        $mime = match (pathinfo($path, PATHINFO_EXTENSION)) { 'png' => 'image/png', 'webp' => 'image/webp', default => 'image/jpeg' };
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    public function members(string $id): void
    {
        Auth::require('admin', 'controller');
        $p = $this->find($id);
        $ids = array_map('intval', (array)($_POST['user_ids'] ?? []));
        DB::tx(function () use ($p, $ids) {
            DB::run("DELETE m FROM project_members m JOIN users u ON u.id = m.user_id
                     WHERE m.project_id = ? AND u.role IN ('inspector','applicant')", [$p['id']]);
            foreach ($ids as $uid) {
                if (DB::value("SELECT 1 FROM users WHERE id = ? AND role IN ('inspector','applicant')", [$uid])) {
                    DB::insert('project_members', ['project_id' => $p['id'], 'user_id' => $uid, 'created_at' => now_utc()]);
                }
            }
        });
        AuditLog::write('project.members', 'project', (int)$p['id'], ['user_ids' => $ids]);
        flash('success', 'اعضای پروژه به‌روزرسانی شد.');
        redirect('projects/' . $p['id'] . '#members');
    }
}
