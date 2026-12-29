<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\Settings;

/**
 * Monthly reports. Numbers and tables come only from reviewed/approved records (snapshot at creation),
 * narrative sections are written by the controller, optionally drafted by the AI service.
 */
final class ReportService
{
    public const STATUSES = ['draft' => 'پیش‌نویس', 'review' => 'در انتظار تأیید', 'approved' => 'تأییدشده', 'published' => 'منتشرشده'];
    public const STATUS_COLORS = ['draft' => 'secondary', 'review' => 'warning text-dark', 'approved' => 'primary', 'published' => 'success'];
    public const SOURCES = [
        'profile' => 'مشخصات نیروگاه', 'progress' => 'پیشرفت وزنی و انحراف', 'documents' => 'مدارک بررسی‌شده در دوره', 'visits' => 'بازدیدهای دوره',
        'warnings' => 'هشدارهای باز نیروگاه', 'forecast' => 'پیش‌بینی بهره‌برداری نیروگاه', 'scurve' => 'منحنی S (برنامه/واقعی)',
        'monthly_photos' => 'تصاویر بازدیدهای تأییدشده ماه', 'monthly_satellite' => 'تصاویر ماهواره‌ای تأییدشده',
        'portfolio' => 'وضعیت کلی پروژه‌ها', 'forecast6' => 'پیش‌بینی مگاوات ۶ ماه', 'warnings_all' => 'همه هشدارهای باز',
    ];

    public static function range(string $period): array
    {
        $d = VisitPlanService::days($period);
        return [$d[0], end($d)];
    }

    public static function sections(array $template): array
    {
        $s = json_decode((string)$template['sections_json'], true);
        if (!is_array($s)) return [];
        // Never retroactively add newly introduced image sections to a frozen old report.
        if (in_array($template['status'] ?? '', ['approved','published'], true)) {
            $data = json_decode((string)($template['data_json'] ?? ''), true) ?: [];
            $s = array_values(array_filter($s, fn($v)=>!in_array($v['source'] ?? '', ['monthly_photos','monthly_satellite'],true) || array_key_exists($v['key'],$data)));
        }
        // Keep frozen historical report titles intact. For a snapshot that
        // contains a prior-period reference, remove the misleading monthly label.
        $data = json_decode((string)($template['data_json'] ?? ''), true) ?: [];
        foreach ($s as &$section) {
            if (($section['source']??'')!=='monthly_satellite' || ($section['title']??'')!=='تصاویر ماهواره‌ای تأییدشده ماه') continue;
            foreach ($data[$section['key']]['images']??[] as $image) {
                if (!empty($image['reference'])) {
                    $section['title']='تصاویر ماهواره‌ای تأییدشده';
                    break;
                }
            }
        }
        unset($section);
        return $s;
    }

    /** Snapshot of all auto data for a report. */
    public static function buildData(?array $p, string $period, array $sections): array
    {
        [$from, $to] = self::range($period);
        $data = ['_meta' => ['period' => $period, 'from' => $from, 'to' => $to, 'built_at' => now_utc()]];
        foreach ($sections as $s) {
            if (($s['type'] ?? '') !== 'auto') continue;
            $src = $s['source'] ?? '';
            $data[$s['key']] = match ($src) {
                'profile' => self::profile($p),
                'progress' => self::progress($p, $to),
                'documents' => self::documents($p, $from, $to),
                'visits' => self::visits($p, $from, $to),
                'monthly_photos' => ReportMediaService::collect('photo', $p, $from, $to),
                'monthly_satellite' => ReportMediaService::collect('satellite', $p, $from, $to),
                'warnings' => self::warnings($p),
                'forecast' => self::forecast($p),
                'scurve' => self::scurve($p),
                'portfolio' => self::portfolio(),
                'forecast6' => self::forecast6(),
                'warnings_all' => self::warnings(null),
                default => ['note' => 'منبع داده نامعتبر'],
            };
        }
        return $data;
    }

    private static function tbl(array $head, array $rows, string $note = ''): array
    {
        return ['head' => $head, 'rows' => $rows, 'note' => $note];
    }

    private static function profile(?array $p): array
    {
        if (!$p) return self::tbl([], []);
        $rows = [
            ['کد نیروگاه', $p['code']], ['متقاضی', $p['investor']], ['ظرفیت (مگاوات)', fa_digits((float)$p['capacity_mw'])],
            ['ظرفیت در بهره‌برداری', fa_digits((float)$p['operating_mw'])], ['شهرستان', (string)$p['county']], ['پست اتصال', trim($p['substation'] . ' ' . ($p['voltage_kv'] ? fa_digits((float)$p['voltage_kv']) . ' کیلوولت' : ''))],
            ['شماره مجوز', (string)$p['permit_no']], ['نوع قرارداد', (string)$p['contract_type']], ['اعتبار مجوز اتصال', (string)$p['connection_permit_validity']],
            ['پیمانکار EPC', (string)$p['epc_contractor']], ['وضعیت', ProjectService::STATUSES[$p['status']] ?? $p['status']],
            ['تاریخ بهره‌برداری برنامه', $p['cod_planned'] ? fa_digits(Jalali::format($p['cod_planned'])) : '—'],
        ];
        if ($p['lat']) {
            $rows[] = ['موقعیت (UTM)', \App\Core\Utm::label((float)$p['lat'], (float)$p['lng'])];
        }
        return self::tbl(['عنوان', 'مقدار'], $rows);
    }

    private static function progress(?array $p, string $to): array
    {
        if (!$p) return self::tbl([], []);
        $sum = ProgressService::summary((int)$p['id'], min($to, date('Y-m-d')));
        $titles = array_column(DB::all('SELECT code, title FROM wbs_items WHERE level = 1'), 'title', 'code');
        $g = [];
        foreach ($sum['leaves'] as $l) {
            $k = explode('.', $l['code'])[0];
            $g[$k] ??= ['w' => 0.0, 'a' => 0.0, 'pl' => null, 'c' => 0.0];
            $g[$k]['w'] += (float)$l['weight'];
            $g[$k]['a'] += (float)$l['weight'] * (float)$l['approved_progress'] / 100;
            $g[$k]['c'] += (float)$l['weight'] * (float)$l['claimed_progress'] / 100;
            if ($l['planned_progress'] !== null) $g[$k]['pl'] = ($g[$k]['pl'] ?? 0) + (float)$l['weight'] * $l['planned_progress'] / 100;
        }
        $rows = [];
        foreach ($g as $k => $x) {
            $rows[] = [$k, $titles[$k] ?? $k, num($x['w'], 2), num($x['c'], 2), num($x['a'], 2), $x['pl'] === null ? '—' : num($x['pl'], 2), $x['pl'] === null ? '—' : num($x['a'] - $x['pl'], 2)];
        }
        $rows[] = ['', 'جمع', num(array_sum(array_column($g, 'w')), 2), num($sum['claimed'], 2), num($sum['actual'], 2), $sum['planned'] === null ? '—' : num($sum['planned'], 2), $sum['planned'] === null ? '—' : num($sum['actual'] - $sum['planned'], 2)];
        $worst = array_filter($sum['leaves'], fn($l) => $l['deviation'] !== null && $l['deviation'] < -0.1);
        usort($worst, fn($a, $b) => $a['deviation'] <=> $b['deviation']);
        $data = self::tbl(['کد', 'بخش', 'وزن ٪', 'ادعای متقاضی ٪', 'پیشرفت تأییدشده ٪', 'برنامه ٪', 'انحراف ٪'], $rows,
            'SPI: ' . ($sum['spi'] === null ? 'برنامه پایه تأییدشده ندارد' : num($sum['spi'], 2)));
        $data['kpi'] = ['actual' => $sum['actual'], 'planned' => $sum['planned'], 'claimed' => $sum['claimed'], 'spi' => $sum['spi']];
        $data['worst'] = array_map(fn($l) => ['code' => $l['code'], 'title' => $l['title'], 'deviation' => round($l['deviation'], 2), 'approved' => (float)$l['approved_progress'], 'planned' => $l['planned_progress']], array_slice($worst, 0, 8));
        return $data;
    }

    private static function documents(?array $p, string $from, string $to): array
    {
        $rows = [];
        foreach (DB::all('SELECT d.mdl_code, d.title, d.wbs_code, r.rev_no, r.review_code, r.review_note, r.approved_progress, r.reviewed_at
                          FROM document_revisions r JOIN documents d ON d.id = r.document_id
                          WHERE d.project_id = ? AND r.status = "reviewed" AND r.reviewed_at BETWEEN ? AND ? ORDER BY r.reviewed_at', [$p['id'] ?? 0, $from, $to . ' 23:59:59']) as $r) {
            $rows[] = [(string)$r['mdl_code'], $r['title'], $r['wbs_code'], fa_digits($r['rev_no']), $r['review_code'] . ' — ' . (DocumentService::CODES[$r['review_code']] ?? ''), $r['approved_progress'] === null ? '—' : num($r['approved_progress']) . '٪', jdate($r['reviewed_at'])];
        }
        return self::tbl(['کد MDL', 'عنوان', 'WBS', 'بازنگری', 'نتیجه', 'پیشرفت', 'تاریخ'], $rows, $rows ? '' : 'در این دوره مدرکی بررسی نشده است.');
    }

    private static function visits(?array $p, string $from, string $to): array
    {
        $rows = [];
        $notes = [];
        foreach (DB::all('SELECT v.*, u.full_name FROM visits v JOIN users u ON u.id = v.inspector_id WHERE v.project_id = ? AND v.status = "approved" AND v.checkin_at BETWEEN ? AND ? ORDER BY v.checkin_at',
            [$p['id'] ?? 0, $from, $to . ' 23:59:59']) as $v) {
            $n = (int)DB::value('SELECT COUNT(*) FROM visit_media WHERE visit_id = ? AND quarantine IN ("none","approved")', [$v['id']]);
            $nok = DB::all('SELECT c.note, w.title FROM visit_checks c JOIN wbs_items w ON w.code = c.wbs_code WHERE c.visit_id = ? AND c.result = "nok"', [$v['id']]);
            $rows[] = [jdate($v['checkin_at']), $v['full_name'], $v['inside'] ? 'داخل محدوده' : 'خارج (تأیید مدیر)', fa_digits($n), fa_digits(count($nok)), $v['rep_confirmed_at'] ? 'تأیید شد' : '—'];
            $notes[] = ['date' => Jalali::format($v['checkin_at']), 'summary' => (string)$v['summary'], 'nonconformities' => array_map(fn($x) => $x['title'] . ': ' . $x['note'], $nok)];
        }
        $t = self::tbl(['تاریخ', 'بازرس', 'حضور', 'تصویر/فیلم', 'عدم انطباق', 'تأیید نماینده متقاضی'], $rows, $rows ? '' : 'در این دوره بازدید تأییدشده‌ای ثبت نشده است.');
        $t['details'] = $notes;
        return $t;
    }

    private static function warnings(?array $p): array
    {
        $rows = [];
        $sql = 'SELECT w.*, p.code, p.investor FROM warnings w JOIN projects p ON p.id = w.project_id WHERE w.resolved_at IS NULL' . ($p ? ' AND w.project_id = ?' : '') . ' ORDER BY w.level = "red" DESC, p.row_no';
        foreach (DB::all($sql, $p ? [$p['id']] : []) as $w) {
            $r = [$w['level'] === 'red' ? 'قرمز' : 'زرد', WarningService::RULES[$w['rule']] ?? $w['rule'], $w['message'], jdate($w['first_seen'])];
            if (!$p) array_unshift($r, $w['code'] . ' ' . $w['investor']);
            $rows[] = $r;
        }
        $head = ['سطح', 'نوع', 'شرح', 'از تاریخ'];
        if (!$p) array_unshift($head, 'نیروگاه');
        return self::tbl($head, $rows, $rows ? '' : 'هشدار بازی وجود ندارد.');
    }

    private static function forecast(?array $p): array
    {
        $f = $p ? DB::one('SELECT * FROM forecasts WHERE project_id = ?', [$p['id']]) : null;
        if (!$f) return self::tbl([], [], 'پیش‌بینی محاسبه نشده یا نیروگاه در بهره‌برداری است.');
        return self::tbl(['شاخص', 'مقدار'], [
            ['تاریخ پیش‌بینی بهره‌برداری', jdate($f['forecast_cod'])], ['احتمال', ForecastService::CATEGORIES[$f['category']]],
            ['روش نرخ پیشرفت اخیر', jdate($f['method_rate'])], ['روش SPI', jdate($f['method_spi'])], ['روش گلوگاه‌ها', jdate($f['method_gate'])],
            ['ظرفیت باقی‌مانده (مگاوات)', num($f['remaining_mw'], 2)], ['ملاحظات', (string)$f['notes']],
            ['تاریخ برنامه', $p['cod_planned'] ? jdate($p['cod_planned']) : '—'],
        ]);
    }

    private static function scurve(?array $p): array
    {
        if (!$p) return self::tbl([], []);
        $plan = ProgressService::plannedCurve((int)$p['id']);
        $act = DB::all('SELECT snap_date, actual FROM progress_snapshots WHERE project_id = ? ORDER BY snap_date', [$p['id']]);
        $rows = [];
        $am = [];
        foreach ($act as $a) $am[substr($a['snap_date'], 0, 7)] = (float)$a['actual'];
        foreach ($plan as [$d, $v]) $rows[] = [jdate($d), num($v, 1), isset($am[substr($d, 0, 7)]) ? num($am[substr($d, 0, 7)], 1) : '—'];
        $t = self::tbl(['ماه', 'برنامه ٪', 'واقعی ٪'], $rows, $rows ? '' : 'برنامه زمانی تأییدشده ندارد.');
        $t['chart'] = ['plan' => $plan, 'actual' => array_map(fn($a) => [$a['snap_date'], (float)$a['actual']], $act)];
        return $t;
    }

    private static function portfolio(): array
    {
        $rows = [];
        $tot = ['n' => 0, 'mw' => 0.0, 'op' => 0.0];
        $by = [];
        foreach (DB::all('SELECT p.*, f.forecast_cod, f.category FROM projects p LEFT JOIN forecasts f ON f.project_id = p.id WHERE p.monitoring_paused=0 ORDER BY p.row_no, p.id') as $p) {
            $s = ProgressService::summary((int)$p['id']);
            $rows[] = [$p['code'], $p['investor'], num($p['capacity_mw'], 2), num($p['operating_mw'], 2), ProjectService::STATUSES[$p['status']] ?? $p['status'],
                num($s['actual'], 1), $s['planned'] === null ? '—' : num($s['planned'], 1), $s['spi'] === null ? '—' : num($s['spi'], 2), $p['forecast_cod'] ? jdate($p['forecast_cod']) : '—'];
            $tot['n']++; $tot['mw'] += (float)$p['capacity_mw']; $tot['op'] += (float)$p['operating_mw'];
            $by[$p['status']] = ($by[$p['status']] ?? 0) + 1;
        }
        $t = self::tbl(['کد', 'متقاضی', 'ظرفیت', 'در بهره‌برداری', 'وضعیت', 'پیشرفت ٪', 'برنامه ٪', 'SPI', 'پیش‌بینی بهره‌برداری'], $rows,
            num($tot['n']) . ' نیروگاه، ' . num($tot['mw'], 1) . ' مگاوات، در بهره‌برداری ' . num($tot['op'], 1) . ' مگاوات.');
        $t['kpi'] = ['plants' => $tot['n'], 'mw' => round($tot['mw'], 2), 'operating_mw' => round($tot['op'], 2), 'by_status' => array_combine(array_map(fn($k) => ProjectService::STATUSES[$k] ?? $k, array_keys($by)), array_values($by))];
        return $t;
    }

    private static function forecast6(): array
    {
        $rows = [];
        foreach (ForecastService::byMonth(6) as $m) {
            $rows[] = [$m['label'], num($m['certain'], 1), num($m['likely'], 1), num($m['unlikely'], 1), num($m['certain'] + $m['likely'], 1)];
        }
        return self::tbl(['ماه', 'قطعی (MW)', 'محتمل (MW)', 'کم‌احتمال (MW)', 'قطعی + محتمل'], $rows);
    }

    public static function create(?array $p, string $period, array $template, int $userId): int
    {
        $sections = self::sections($template);
        $data = self::buildData($p, $period, $sections);
        $content = [];
        foreach ($sections as $s) if (($s['type'] ?? '') === 'text') $content[$s['key']] = '';
        $title = ($template['scope'] === 'overall' ? 'گزارش ماهانه پیشرفت پروژه‌های نیروگاه خورشیدی' : 'گزارش ماهانه پیشرفت ' . $p['name']) . ' — ' . VisitPlanService::label($period);
        $id = DB::insert('reports', ['project_id' => $p['id'] ?? null, 'template_id' => $template['id'], 'period' => $period, 'title' => $title, 'status' => 'draft',
            'data_json' => json_encode($data, JSON_UNESCAPED_UNICODE), 'content_json' => json_encode($content, JSON_UNESCAPED_UNICODE),
            'prepared_by' => $userId, 'created_at' => now_utc()]);
        AuditLog::write('report.create', 'report', $id, ['period' => $period, 'project' => $p['id'] ?? null], $userId);
        return $id;
    }

    public static function refresh(array $r): void
    {
        $t = DB::one('SELECT * FROM report_templates WHERE id = ?', [$r['template_id']]);
        $p = $r['project_id'] ? DB::one('SELECT * FROM projects WHERE id = ?', [$r['project_id']]) : null;
        DB::update('reports', ['data_json' => json_encode(self::buildData($p, $r['period'], self::sections($t)), JSON_UNESCAPED_UNICODE), 'updated_at' => now_utc()], 'id = ?', [$r['id']]);
    }

    /** API refresh: lock the report, never write narrative, approval state or project data. */
    public static function refreshDraft(int $id, string $scope, int $userId, int $tokenId): array
    {
        if (!in_array($scope, ['media', 'all'], true)) throw new \DomainException('bad_scope');
        return DB::tx(function () use ($id, $scope, $userId, $tokenId) {
            $r = DB::one('SELECT * FROM reports WHERE id=? FOR UPDATE', [$id]);
            if (!$r) throw new \DomainException('not_found');
            if (!self::canView($r)) throw new \DomainException('forbidden');
            if ($r['status'] !== 'draft') throw new \DomainException('not_editable');
            $t = DB::one('SELECT * FROM report_templates WHERE id=?', [$r['template_id']]);
            $p = $r['project_id'] ? DB::one('SELECT * FROM projects WHERE id=?', [$r['project_id']]) : null;
            if (!$t || ($r['project_id'] && !$p)) throw new \DomainException('missing_source');
            $before = json_decode((string)$r['data_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($before)) throw new \DomainException('invalid_snapshot');
            $next = $before;
            $sections = self::sections($t);
            if ($scope === 'all') {
                $next = self::buildData($p, $r['period'], $sections);
                // Compare without volatile build time, making unchanged refreshes idempotent.
                if (isset($before['_meta']['built_at'])) $next['_meta']['built_at'] = $before['_meta']['built_at'];
            } else {
                [$from, $to] = self::range($r['period']);
                foreach ($sections as $s) {
                    if (($s['type'] ?? '') !== 'auto') continue;
                    $source = $s['source'] ?? '';
                    if ($source === 'monthly_photos' || $source === 'monthly_satellite') {
                        $next[$s['key']] = ReportMediaService::collect($source === 'monthly_photos' ? 'photo' : 'satellite', $p, $from, $to);
                    } elseif ($source === 'visits') {
                        $next[$s['key']] = self::visits($p, $from, $to);
                    }
                }
            }
            $changed = [];
            foreach (array_unique(array_merge(array_keys($before), array_keys($next))) as $key) {
                if (($before[$key] ?? null) !== ($next[$key] ?? null)) $changed[] = $key;
            }
            if ($changed) {
                if ($scope === 'all') $next['_meta']['built_at'] = now_utc();
                else $next['_meta']['media_refreshed_at'] = now_utc();
                DB::update('reports', ['data_json'=>json_encode($next, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at'=>now_utc()], 'id=? AND status="draft"', [$id]);
                AuditLog::write('report.api_refresh', 'report', $id, ['scope'=>$scope,'sections'=>$changed,'token'=>$tokenId], $userId);
            }
            return ['ok'=>true,'id'=>$id,'status'=>'draft','scope'=>$scope,'updated'=>$changed];
        });
    }

    /** AI draft of narrative sections from the report's approved data. Returns [key => text]. */
    public static function draft(array $r, ?string $only = null): array
    {
        $t = DB::one('SELECT * FROM report_templates WHERE id = ?', [$r['template_id']]);
        $p = $r['project_id'] ? DB::one('SELECT * FROM projects WHERE id = ?', [$r['project_id']]) : null;
        $data = json_decode((string)$r['data_json'], true) ?: [];
        $content = json_decode((string)$r['content_json'], true) ?: [];
        $compact = [];
        foreach ($data as $k => $v) {
            if ($k === '_meta') continue;
            $compact[$k] = array_intersect_key($v, array_flip(['head', 'rows', 'note', 'kpi', 'worst', 'details']));
            if (isset($compact[$k]['rows']) && count($compact[$k]['rows']) > 60) $compact[$k]['rows'] = array_slice($compact[$k]['rows'], 0, 60);
        }
        $system = 'شما کارشناس ارشد کنترل پروژه در شرکت مشاور هستید و گزارش رسمی ماهانه پیشرفت نیروگاه‌های خورشیدی را برای کارفرما (شرکت برق منطقه‌ای یزد) می‌نویسید. '
            . 'فقط بر اساس داده‌های داده‌شده بنویسید؛ عدد یا رویدادی از خود نسازید و اگر داده‌ای نیست صریحاً بگویید «اطلاعاتی ثبت نشده است». '
            . 'لحن رسمی و اداری فارسی، جملات کوتاه، بدون عنوان و بدون Markdown؛ هر بند در یک پاراگراف. اصطلاحات: کارفرما = برق منطقه‌ای یزد، مشاور = ما، متقاضی = سرمایه‌گذار نیروگاه، پیمانکار = پیمانکار EPC متقاضی. '
            . 'به ابزار یا روش تهیه متن اشاره نکنید.';
        $out = [];
        foreach (self::sections($t) as $s) {
            if (($s['type'] ?? '') !== 'text' || ($only && $s['key'] !== $only)) continue;
            $prompt = "دوره گزارش: " . VisitPlanService::label($r['period']) . "\n"
                . ($p ? "نیروگاه: {$p['name']} ({$p['code']})، متقاضی: {$p['investor']}، ظرفیت {$p['capacity_mw']} مگاوات\n" : "گزارش کلی همه نیروگاه‌های تحت نظارت\n")
                . "بخش موردنیاز: {$s['title']}\nراهنمای بخش: " . ($s['hint'] ?? '') . "\n"
                . "متن فعلی کارشناس (در صورت وجود، اصلاح و تکمیل شود): " . ($content[$s['key']] ?? '') . "\n\n"
                . "داده‌های تأییدشده (JSON):\n" . json_encode($compact, JSON_UNESCAPED_UNICODE);
            $out[$s['key']] = AiClient::complete($system, $prompt, 2000);
        }
        if ($out) {
            DB::update('reports', ['content_json' => json_encode(array_merge($content, $out), JSON_UNESCAPED_UNICODE), 'ai_provider' => AiClient::provider(), 'updated_at' => now_utc()], 'id = ?', [$r['id']]);
            AuditLog::write('report.ai_draft', 'report', (int)$r['id'], ['sections' => array_keys($out)]);
        }
        return $out;
    }

    public static function hash(array $r): string
    {
        return hash('sha256', $r['id'] . '|' . $r['period'] . '|' . $r['data_json'] . '|' . $r['content_json']);
    }

    public static function canView(array $r): bool
    {
        if (\App\Core\Auth::is('admin', 'controller')) return true;
        if ($r['status'] !== 'published') return false;
        if (\App\Core\Auth::is('employer')) return true;
        return $r['project_id'] && \App\Core\Auth::canViewProject((int)$r['project_id']) && \App\Core\Auth::is('applicant');
    }

    public static function approverOptions(): array
    {
        return DB::all('SELECT id,full_name,role FROM users WHERE is_active=1 AND role IN ("admin","controller") ORDER BY full_name,id');
    }

    public static function configuredApprover(): ?array
    {
        $id = (int)Settings::get('report_approver_user_id','0');
        if (!$id) return null;
        return DB::one('SELECT id,full_name,role FROM users WHERE id=? AND is_active=1 AND role IN ("admin","controller")', [$id]);
    }

    public static function canApprove(array $r, array $u): bool
    {
        if (($r['status'] ?? '') !== 'review') return false;
        $assigned = (int)($r['review_assignee_id'] ?? 0);
        return $assigned ? (int)$u['id'] === $assigned && in_array($u['role'],['admin','controller'],true) : $u['role'] === 'admin';
    }

    public static function signers(array $r): array
    {
        $approved = !empty($r['approved_at']);
        $pending = !empty($r['review_assignee_id']) ? ($r['assignee_name'] ?? '') : (self::configuredApprover()['full_name'] ?? '');
        return [
            ['تهیه‌کننده', (string)(Settings::get('report_preparer') ?: $r['preparer'])],
            ['تأییدکننده', (string)($approved ? (($r['approved_name'] ?? '') ?: ($r['approver'] ?? '')) : $pending)],
        ];
    }
}
