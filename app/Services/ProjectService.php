<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Jalali;

final class ProjectService
{
    public const STATUSES = [
        'development'  => 'پیشبرد (مجوزها و تامین مالی)',
        'site_prep'    => 'تجهیز کارگاه',
        'construction' => 'ساخت نیروگاه',
        'grid'         => 'اتصال به شبکه',
        'partial'      => 'بهره‌برداری جزئی',
        'operating'    => 'در بهره‌برداری',
        'suspended'    => 'متوقف',
    ];

    public const STATUS_COLORS = [
        'development' => 'secondary', 'site_prep' => 'info', 'construction' => 'primary', 'grid' => 'warning',
        'partial' => 'teal', 'operating' => 'success', 'suspended' => 'danger',
    ];

    /** field => [header label, type, aliases] — the same set is used for template, import and export. */
    public const COLUMNS = [
        'row_no'                     => ['ردیف', 'int', ['شماره ردیف', 'ردیف فهرست']],
        'code'                       => ['کد پروژه', 'str', ['کد']],
        'name'                       => ['نام نیروگاه', 'str', ['نام پروژه', 'عنوان']],
        'permit_no'                  => ['شماره پروانه احداث', 'str', ['شماره پروانه', 'پروانه احداث']],
        'contract_type'              => ['نوع قرارداد', 'str', []],
        'investor'                   => ['سرمایه‌گذار (متقاضی)', 'str', ['سرمایه گذار', 'سرمایه‌گذار', 'متقاضی', 'نام سرمایه گذار']],
        'county'                     => ['شهرستان', 'str', []],
        'location_desc'              => ['آدرس / محل', 'str', ['آدرس', 'محل']],
        'substation'                 => ['پست محل اتصال', 'str', ['پست اتصال', 'پست']],
        'voltage_kv'                 => ['ولتاژ kV', 'num', ['ولتاژ', 'ولتاژ اتصال', 'kv']],
        'capacity_mw'                => ['ظرفیت قراردادی MW', 'num', ['ظرفیت', 'ظرفیت قراردادی', 'ظرفیت (مگاوات)', 'mw']],
        'operating_mw'               => ['در بهره‌برداری MW', 'num', ['در بهره برداری', 'ظرفیت در بهره‌برداری', 'بهره برداری']],
        'connection_permit_validity' => ['اعتبار مجوز اتصال', 'str', ['تاریخ اعتبار مجوز اتصال', 'اعتبار مجوز']],
        'applicant_rep_name'         => ['رابط', 'str', ['رابط متقاضی', 'نماینده متقاضی', 'نام رابط']],
        'applicant_rep_mobile'       => ['تلفن', 'str', ['تلفن رابط', 'موبایل رابط', 'شماره تماس', 'موبایل']],
        'employer_rep_name'          => ['نماینده کارفرما', 'str', []],
        'employer_rep_mobile'        => ['موبایل نماینده کارفرما', 'str', []],
        'epc_contractor'             => ['پیمانکار EPC', 'str', ['پیمانکار', 'پیمانکار epc']],
        'lat'                        => ['عرض جغرافیایی', 'num', ['lat', 'latitude', 'عرض']],
        'lng'                        => ['طول جغرافیایی', 'num', ['lng', 'lon', 'longitude', 'طول']],
        'start_date'                 => ['تاریخ شروع', 'date', ['شروع']],
        'cod_planned'                => ['تاریخ بهره‌برداری برنامه‌ای', 'date', ['تاریخ بهره برداری', 'cod']],
        'status'                     => ['وضعیت', 'status', []],
        'notes'                      => ['توضیحات', 'str', []],
    ];

    private static function norm(string $s): string
    {
        $s = str_replace(["\u{200C}", 'ي', 'ك', '‌', '(', ')', '_', '-'], [' ', 'ی', 'ک', ' ', ' ', ' ', ' ', ' '], latin_digits($s));
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }

    /** Map header row → [colIndex => field]. */
    public static function mapHeader(array $header): array
    {
        $lookup = [];
        foreach (self::COLUMNS as $field => [$label, , $aliases]) {
            foreach ([$label, ...$aliases] as $a) {
                $lookup[self::norm($a)] = $field;
            }
        }
        $map = [];
        foreach ($header as $i => $h) {
            $k = self::norm((string)$h);
            if ($k !== '' && isset($lookup[$k]) && !in_array($lookup[$k], $map, true)) {
                $map[$i] = $lookup[$k];
            }
        }
        return $map;
    }

    /** Convert one raw row into DB values + list of problems. */
    public static function parseRow(array $raw, array $map): array
    {
        $d = [];
        $errors = [];
        foreach ($map as $i => $field) {
            $v = trim(latin_digits((string)($raw[$i] ?? '')));
            $type = self::COLUMNS[$field][1];
            if ($v === '' || $v === '-' || $v === '—') {
                $d[$field] = null;
                continue;
            }
            switch ($type) {
                case 'int':
                    $d[$field] = ctype_digit($v) ? (int)$v : null;
                    break;
                case 'num':
                    $n = str_replace([',', '٬', ' '], '', $v);
                    if (is_numeric($n)) {
                        $d[$field] = (float)$n;
                    } else {
                        $d[$field] = null;
                        $errors[] = self::COLUMNS[$field][0] . ' عددی نیست: ' . $v;
                    }
                    break;
                case 'date':
                    $g = Jalali::parse($v);
                    if ($g === null) {
                        $errors[] = self::COLUMNS[$field][0] . ' تاریخ معتبر نیست: ' . $v;
                    }
                    $d[$field] = $g;
                    break;
                case 'status':
                    $key = array_search($v, self::STATUSES, true);
                    if ($key === false && isset(self::STATUSES[$v])) {
                        $key = $v;
                    }
                    if ($key === false) {
                        foreach (self::STATUSES as $k => $lbl) {
                            if (self::norm($lbl) === self::norm($v) || str_contains(self::norm($lbl), self::norm($v))) {
                                $key = $k;
                                break;
                            }
                        }
                    }
                    $d[$field] = $key ?: null;
                    break;
                default:
                    $d[$field] = mb_substr($v, 0, 250);
            }
        }
        if (empty($d['investor'])) {
            $errors[] = 'نام سرمایه‌گذار (متقاضی) خالی است.';
        }
        if (!isset($d['capacity_mw']) || $d['capacity_mw'] === null) {
            $errors[] = 'ظرفیت قراردادی خالی است.';
        }
        if (isset($d['lat']) && $d['lat'] !== null && ($d['lat'] < 24 || $d['lat'] > 40)) {
            $errors[] = 'عرض جغرافیایی خارج از محدوده ایران است.';
        }
        if (isset($d['lng']) && $d['lng'] !== null && ($d['lng'] < 44 || $d['lng'] > 64)) {
            $errors[] = 'طول جغرافیایی خارج از محدوده ایران است.';
        }
        if (!empty($d['permit_no']) && str_contains($d['permit_no'], 'نامشخص')) {
            $d['permit_no'] = null;
        }
        if (!empty($d['employer_rep_mobile'])) {
            $d['employer_rep_mobile'] = normalize_mobile($d['employer_rep_mobile']);
        }
        return [$d, $errors];
    }

    /** Find existing project for an import row: code → permit number → row number. */
    public static function findExisting(array $d): ?array
    {
        if (!empty($d['code'])) {
            $p = DB::one('SELECT * FROM projects WHERE code = ?', [$d['code']]);
            if ($p) return $p;
        }
        if (!empty($d['permit_no'])) {
            $p = DB::one('SELECT * FROM projects WHERE permit_no = ?', [$d['permit_no']]);
            if ($p) return $p;
        }
        if (empty($d['code']) && empty($d['permit_no']) && !empty($d['row_no'])) {
            return DB::one('SELECT * FROM projects WHERE row_no = ?', [$d['row_no']]);
        }
        return null;
    }

    public static function nextCode(?int $rowNo = null): string
    {
        if ($rowNo) {
            $c = sprintf('YZ-PV-%03d', $rowNo);
            if (!DB::value('SELECT 1 FROM projects WHERE code = ?', [$c])) {
                return $c;
            }
        }
        $max = (int)DB::value("SELECT MAX(CAST(SUBSTRING(code, 7) AS UNSIGNED)) FROM projects WHERE code LIKE 'YZ-PV-%'");
        return sprintf('YZ-PV-%03d', $max + 1);
    }

    public static function defaultName(array $d): string
    {
        $cap = isset($d['capacity_mw']) ? rtrim(rtrim(number_format((float)$d['capacity_mw'], 3, '.', ''), '0'), '.') : '';
        return trim('نیروگاه خورشیدی ' . ($cap !== '' ? $cap . ' مگاواتی ' : '') . ($d['investor'] ?? ''));
    }

    public static function inferStatus(array $d): string
    {
        $op = (float)($d['operating_mw'] ?? 0);
        $cap = (float)($d['capacity_mw'] ?? 0);
        if ($op > 0 && $cap > 0 && $op >= $cap) return 'operating';
        if ($op > 0) return 'partial';
        return 'development';
    }

    public static function create(array $d, bool $log = true): int
    {
        $d['code'] = !empty($d['code']) ? $d['code'] : self::nextCode($d['row_no'] ?? null);
        $d['name'] = !empty($d['name']) ? $d['name'] : self::defaultName($d);
        $d['status'] = !empty($d['status']) ? $d['status'] : self::inferStatus($d);
        $d['capacity_mw'] = $d['capacity_mw'] ?? 0;
        $d['created_at'] = now_utc();
        $d['created_by'] = Auth::id();
        $d = array_intersect_key($d, array_flip(self::dbFields()));
        $id = DB::insert('projects', $d);
        self::copyWbs($id);
        if (!empty($d['forecast_override_date'])) ForecastService::refresh($id);
        if ($log) {
            AuditLog::write('project.create', 'project', $id, ['code' => $d['code'], 'name' => $d['name']]);
        }
        return $id;
    }

    public const GEOMETRY = ['lat','lng','polygon_geojson','geofence_margin_m','area_ha'];

    public static function locationLocked(array $p): bool
    {
        if (!empty($p['location_approved_at'])) return true;
        if ($p['lat'] === null && $p['lng'] === null && empty($p['polygon_geojson'])) return false;
        return (bool)DB::value("SELECT EXISTS(SELECT 1 FROM visits WHERE project_id=? AND (status IN ('approved','submitted') OR checkout_at IS NOT NULL))
            OR EXISTS(SELECT 1 FROM progress_reports WHERE project_id=? AND status <> 'draft')
            OR EXISTS(SELECT 1 FROM reports WHERE project_id=? AND status <> 'draft')",array_fill(0,3,$p['id']));
    }

    public static function approveLocation(array $p,int $uid): bool
    {
        if ($p['lat']===null || $p['lng']===null) return false;
        $ok=DB::update('projects',['location_approved_at'=>now_utc(),'location_approved_by'=>$uid],
            'id=? AND lat=? AND lng=? AND location_approved_at IS NULL',[$p['id'],$p['lat'],$p['lng']]);
        if ($ok) AuditLog::write('location.approved','project',$p['id'],['lat'=>$p['lat'],'lng'=>$p['lng']],$uid);
        return (bool)$ok;
    }

    public static function update(int $id, array $d, bool $log = true): array
    {
        $old = DB::one('SELECT * FROM projects WHERE id = ?', [$id]) ?? [];
        $d = array_intersect_key($d, array_flip(self::dbFields()));
        unset($d['created_at'], $d['created_by']);
        $geo = array_flip(self::GEOMETRY);
        if (array_intersect_key($d,$geo) && self::locationLocked($old)) $d=array_diff_key($d,$geo);
        $changes = [];
        foreach ($d as $k => $v) {
            $ov = $old[$k] ?? null;
            if ((string)$ov !== (string)$v && !(is_numeric($ov) && is_numeric($v) && (float)$ov == (float)$v)) {
                $changes[$k] = [$ov, $v];
            }
        }
        if ($changes) {
            $d['updated_at'] = now_utc();
            if (array_intersect_key($changes,$geo)) {
                if (!DB::update('projects',$d,'id=? AND location_approved_at IS NULL',[$id])) return [];
            } else {
                DB::update('projects',array_diff_key($d,$geo),'id = ?',[$id]);
            }
            if (!empty($changes['monitoring_paused'][1])) {
                DB::run("UPDATE visit_plans SET status='cancelled' WHERE project_id=? AND status IN ('approved','draft') AND planned_date>=?",[$id,date('Y-m-d')]);
                DB::run('UPDATE warnings SET resolved_at=? WHERE project_id=? AND resolved_at IS NULL',[now_utc(),$id]);
                DB::run('DELETE FROM forecasts WHERE project_id=?',[$id]);
            }
            if ($log) {
                AuditLog::write('project.update', 'project', $id, ['changes' => $changes]);
            }
        }
        if (array_intersect_key($changes, array_flip(['cod_planned','forecast_override_date','status','monitoring_paused','capacity_mw','operating_mw','connection_permit_validity']))) {
            ForecastService::refresh($id);
        }
        return $changes;
    }

    public static function dbFields(): array
    {
        return ['code', 'row_no', 'name', 'logo_path', 'investor', 'permit_no', 'contract_type', 'county', 'location_desc',
            'substation', 'voltage_kv', 'capacity_mw', 'operating_mw', 'connection_permit_validity', 'lat', 'lng',
            'polygon_geojson', 'area_ha', 'geofence_margin_m', 'employer_rep_name', 'employer_rep_mobile', 'applicant_rep_name',
            'applicant_rep_mobile', 'epc_contractor', 'start_date', 'cod_planned', 'forecast_override_date', 'status', 'monitoring_paused', 'notes', 'created_by', 'created_at'];
    }

    public static function copyWbs(int $projectId): void
    {
        DB::run('INSERT IGNORE INTO project_wbs (project_id, wbs_code, weight)
                 SELECT ?, code, weight FROM wbs_items', [$projectId]);
    }

    /** Values for export / template in COLUMNS order. */
    public static function exportRow(array $p): array
    {
        $out = [];
        foreach (self::COLUMNS as $field => [, $type]) {
            $v = $p[$field] ?? null;
            if ($v === null || $v === '') {
                $out[] = '';
                continue;
            }
            $out[] = match ($type) {
                'int' => (int)$v,
                'num' => (float)$v,
                'date' => Jalali::format($v),
                'status' => self::STATUSES[$v] ?? $v,
                default => (string)$v,
            };
        }
        return $out;
    }

    public static function headers(): array
    {
        return array_map(fn($c) => $c[0], array_values(self::COLUMNS));
    }

    /** Weighted approved progress (%) of a project from leaf WBS items. */
    public static function progress(int $projectId): float
    {
        return (float)DB::value( // same as ProgressService::summary()['actual']
            'SELECT COALESCE(SUM(pw.weight * pw.approved_progress) / 100, 0)
             FROM project_wbs pw JOIN wbs_items w ON w.code = pw.wbs_code AND w.is_leaf = 1
             WHERE pw.project_id = ?', [$projectId]);
    }

    /** Polygon area in hectares from GeoJSON (spherical approximation). */
    public static function polygonAreaHa(?string $geojson): ?float
    {
        if (!$geojson) return null;
        $g = json_decode($geojson, true);
        $geom = $g['geometry'] ?? $g;
        if (($geom['type'] ?? '') !== 'Polygon' || empty($geom['coordinates'][0])) return null;
        $ring = $geom['coordinates'][0];
        $R = 6378137.0;
        $area = 0.0;
        $n = count($ring);
        for ($i = 0; $i < $n - 1; $i++) {
            [$lng1, $lat1] = $ring[$i];
            [$lng2, $lat2] = $ring[$i + 1];
            $area += deg2rad($lng2 - $lng1) * (2 + sin(deg2rad($lat1)) + sin(deg2rad($lat2)));
        }
        return round(abs($area * $R * $R / 2) / 10000, 2);
    }
}
