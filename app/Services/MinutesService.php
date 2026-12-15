<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Docx;
use App\Core\Jalali;
use App\Core\Settings;

/**
 * Inspection minutes (صورتجلسه بازدید) built from an admin-editable template.
 * Definition JSON: title, logo_label, header[], rows_title, rows[], footer[], signatures[].
 * Each visit keeps a snapshot of the template it was filled with, so later template edits never change old minutes.
 */
final class MinutesService
{
    /** Auto-filled values a header/footer field can take. '' = typed by the inspector. */
    public const SOURCES = [
        ''                 => 'ورود دستی',
        'project.name'     => 'نام نیروگاه',
        'project.capacity' => 'ظرفیت (مگاوات)',
        'project.location' => 'محل (شهرستان / آدرس)',
        'project.substation' => 'پست محل اتصال',
        'project.investor' => 'سرمایه‌گذار',
        'project.code'     => 'کد نیروگاه',
        'visit.no'         => 'شماره صورتجلسه',
        'visit.date'       => 'تاریخ بازدید',
        'visit.time'       => 'ساعت بازدید',
        'visit.inspector'  => 'ناظر بازدیدکننده',
        'visit.rep'        => 'نماینده سرمایه‌گذار',
        'visit.photos'     => 'تعداد تصاویر ثبت‌شده',
        'visit.utm'        => 'مختصات UTM ورود',
    ];

    public static function defaultDefinition(): array
    {
        $rows = [
            ['وضعیت خرید تجهیزات کارگاهی', '2.1.1'],
            ['وضعیت استقرار نیروی انسانی، تامین ماشین آلات و آب و برق و سیستم بهداشتی', '2.1.2'],
            ['وضعیت ایجاد جاده دسترسی', '2.2.1'],
            ['تسطیح زمین نیروگاه', '2.2.2'],
            ['محصورسازی سایت (فنس کشی / دیوارکشی)', '2.2.3'],
            ['وضعیت تجهیزات نیروگاه موجود در کارگاه (استراکچر و سازه ها، پنل، اینورتر، ترانسفورماتور)', '3.1.3'],
            ['عملیات عمرانی (فونداسیون ها، ساختمان پست، کانال کشی و سایر)', '3.2.1'],
            ['نصب سازه های نگهدارنده پنل‌های خورشیدی (اجرا و تراز نمودن آنها)', '3.2.2'],
            ['نصب پنل‌ها', '3.2.3'],
            ['نصب اینورترها', '3.2.4'],
            ['وضعیت خط اتصال', '3.2.7'],
            ['وضعیت کابل کشی و نصب فیدر و پست داخلی نیروگاه و اجرای سیستم زمین، مخابراتی و برق اضطراری', '3.2.5'],
            ['وضعیت تجهیزات کنترلی، حفاظتی، مانیتورینگ، وایرینگ نیروگاه', '3.2.8'],
            ['وضعیت احداث پست بلافصل نیروگاهی', '3.2.6'],
            ['وضعیت بازرسی و آزمون عملکردی تجهیزات', '4.1'],
            ['تست و راه اندازی نیروگاه', '4.3'],
        ];
        return [
            'title' => 'صورتجلسه بازدید از ساختگاه نیروگاه خورشیدی',
            'logo_label' => 'آرم مشاور',
            'header' => [
                ['label' => 'نام ساختگاه', 'source' => 'project.name'],
                ['label' => 'ظرفیت ساختگاه (مگاوات)', 'source' => 'project.capacity'],
                ['label' => 'محل ساختگاه', 'source' => 'project.location'],
                ['label' => 'شماره صورتجلسه', 'source' => 'visit.no'],
                ['label' => 'تاریخ بازدید', 'source' => 'visit.date'],
                ['label' => 'ساعت بازدید', 'source' => 'visit.time'],
                ['label' => 'ناظر بازدید کننده', 'source' => 'visit.inspector'],
                ['label' => 'نماینده سرمایه گذار', 'source' => 'visit.rep'],
                ['label' => 'پست محل اتصال', 'source' => 'project.substation'],
            ],
            'rows_title' => 'مشاهدات و موارد ثبت‌شده در بازدید',
            'rows' => array_map(fn($r) => ['label' => $r[0], 'wbs' => $r[1]], $rows),
            'footer_title' => 'مستندات بازدید',
            'footer' => [
                ['label' => 'تعداد تصاویر ثبت‌شده (با درج لیبل ساعت و تاریخ) — عدد', 'source' => 'visit.photos'],
                ['label' => 'سایر مستندات', 'source' => ''],
            ],
            'signatures' => ['ناظر', 'نماینده سرمایه گذار'],
        ];
    }

    /** Clean a definition coming from the editor or an imported JSON file. */
    public static function normalize(array $d): array
    {
        $str = fn($v, $max = 255) => mb_substr(trim((string)$v), 0, $max);
        $fields = function ($list) use ($str) {
            $out = [];
            foreach ((array)$list as $f) {
                $l = $str($f['label'] ?? '');
                if ($l === '') continue;
                $src = (string)($f['source'] ?? '');
                $out[] = ['label' => $l, 'source' => isset(self::SOURCES[$src]) ? $src : ''];
            }
            return $out;
        };
        $rows = [];
        foreach ((array)($d['rows'] ?? []) as $r) {
            $l = $str($r['label'] ?? '', 500);
            if ($l === '') continue;
            $w = $str($r['wbs'] ?? '', 20);
            $rows[] = ['label' => $l, 'wbs' => preg_match('/^[0-9.]+$/', $w) ? $w : ''];
        }
        return [
            'title' => $str($d['title'] ?? '') ?: 'صورتجلسه بازدید',
            'logo_label' => $str($d['logo_label'] ?? ''),
            'header' => $fields($d['header'] ?? []),
            'rows_title' => $str($d['rows_title'] ?? '') ?: 'مشاهدات',
            'rows' => $rows,
            'footer_title' => $str($d['footer_title'] ?? ''),
            'footer' => $fields($d['footer'] ?? []),
            'signatures' => array_values(array_filter(array_map(fn($s) => $str($s, 100), (array)($d['signatures'] ?? [])), 'strlen')),
        ];
    }

    public static function seed(): void
    {
        if ((int)DB::value('SELECT COUNT(*) FROM minutes_templates')) return;
        DB::insert('minutes_templates', ['name' => 'صورتجلسه بازدید ساختگاه (پیش‌فرض)', 'definition_json' => json_encode(self::defaultDefinition(), JSON_UNESCAPED_UNICODE),
            'is_active' => 1, 'updated_at' => now_utc()]);
    }

    public static function active(): ?array
    {
        $t = DB::one('SELECT * FROM minutes_templates WHERE is_active = 1 ORDER BY id DESC LIMIT 1');
        if ($t) $t['def'] = json_decode((string)$t['definition_json'], true) ?: [];
        return $t;
    }

    /** Minutes row of a visit; created from the active template on first access. */
    public static function forVisit(array $visit): ?array
    {
        $m = DB::one('SELECT * FROM visit_minutes WHERE visit_id = ?', [$visit['id']]);
        if (!$m) {
            $t = self::active();
            if (!$t) return null;
            $seq = 1 + (int)DB::value('SELECT COUNT(*) FROM visit_minutes vm JOIN visits v ON v.id = vm.visit_id WHERE v.project_id = ?', [$visit['project_id']]);
            $code = (string)DB::value('SELECT code FROM projects WHERE id = ?', [$visit['project_id']]);
            DB::insert('visit_minutes', ['visit_id' => $visit['id'], 'template_id' => $t['id'], 'definition_json' => $t['definition_json'],
                'values_json' => '{}', 'minutes_no' => $code . '-' . $seq, 'created_at' => now_utc()]);
            $m = DB::one('SELECT * FROM visit_minutes WHERE visit_id = ?', [$visit['id']]);
        }
        $m['def'] = json_decode((string)$m['definition_json'], true) ?: [];
        $m['values'] = json_decode((string)$m['values_json'], true) ?: [];
        return $m;
    }

    /** Values of the auto-filled sources for one visit. */
    public static function autoValues(array $visit, array $minutes): array
    {
        $p = DB::one('SELECT * FROM projects WHERE id = ?', [$visit['project_id']]) ?? [];
        $insp = (string)DB::value('SELECT full_name FROM users WHERE id = ?', [$visit['inspector_id']]);
        $photos = (int)DB::value('SELECT COUNT(*) FROM visit_media WHERE visit_id = ? AND type = "photo" AND quarantine <> "rejected"', [$visit['id']]);
        $local = strtotime($visit['checkin_at'] . ' UTC');
        [$jy, $jm, $jd] = Jalali::fromGregorian((int)date('Y', $local), (int)date('n', $local), (int)date('j', $local));
        return [
            'project.name' => (string)($p['name'] ?? ''),
            'project.capacity' => isset($p['capacity_mw']) ? rtrim(rtrim((string)$p['capacity_mw'], '0'), '.') : '',
            'project.location' => trim(($p['county'] ?? '') . (!empty($p['location_desc']) ? ' — ' . $p['location_desc'] : '')),
            'project.substation' => (string)($p['substation'] ?? ''),
            'project.investor' => (string)($p['investor'] ?? ''),
            'project.code' => (string)($p['code'] ?? ''),
            'visit.no' => (string)$minutes['minutes_no'],
            'visit.date' => sprintf('%04d/%02d/%02d', $jy, $jm, $jd),
            'visit.time' => date('H:i', $local),
            'visit.inspector' => $insp,
            'visit.rep' => (string)($visit['rep_confirm_name'] ?: ($p['applicant_rep_name'] ?? '')),
            'visit.photos' => (string)$photos,
            'visit.utm' => \App\Core\Utm::label((float)$visit['checkin_lat'], (float)$visit['checkin_lng']),
        ];
    }

    /** Resolved document: [title, logo, header[[label,value]], rows_title, rows[[no,label,wbs,text]], footer_title, footer[[label,value]], signatures[]] */
    public static function resolve(array $visit, array $m): array
    {
        $d = $m['def'];
        $vals = $m['values'];
        $auto = self::autoValues($visit, $m);
        $f = function (string $sec) use ($d, $vals, $auto) {
            $out = [];
            foreach ($d[$sec] ?? [] as $i => $x) {
                $typed = (string)($vals[$sec][$i] ?? '');
                $out[] = [$x['label'], $typed !== '' ? $typed : ($x['source'] !== '' ? ($auto[$x['source']] ?? '') : ''), $x['source']];
            }
            return $out;
        };
        $rows = [];
        foreach ($d['rows'] ?? [] as $i => $r) {
            $rows[] = [$i + 1, $r['label'], $r['wbs'] ?? '', (string)($vals['rows'][$i] ?? '')];
        }
        return ['title' => $d['title'] ?? '', 'logo' => $d['logo_label'] ?? '', 'header' => $f('header'), 'rows_title' => $d['rows_title'] ?? '',
            'rows' => $rows, 'footer_title' => $d['footer_title'] ?? '', 'footer' => $f('footer'), 'signatures' => $d['signatures'] ?? []];
    }

    public static function save(array $m, array $post): void
    {
        $clean = fn($a, $max) => array_map(fn($v) => mb_substr(trim((string)$v), 0, $max), (array)$a);
        $vals = ['header' => $clean($post['header'] ?? [], 255), 'rows' => $clean($post['rows'] ?? [], 3000), 'footer' => $clean($post['footer'] ?? [], 1000)];
        DB::update('visit_minutes', ['values_json' => json_encode($vals, JSON_UNESCAPED_UNICODE), 'updated_at' => now_utc()], 'id = ?', [$m['id']]);
    }

    public static function docx(array $doc): string
    {
        $d = new Docx((string)(Settings::get('report_font') ?: 'B Nazanin'));
        if ($doc['logo'] !== '') $d->paragraph(Settings::get('org_name') ?: $doc['logo'], true, 'left', 20);
        $d->title($doc['title']);
        $d->table(['عنوان', 'مقدار'], array_map(fn($h) => [$h[0], $h[1] ?: '…………'], $doc['header']), [35, 65]);
        $d->heading($doc['rows_title'], 2);
        $d->table(['ردیف', 'شرح کار', 'مشاهدات'], array_map(fn($r) => [(string)$r[0], $r[1], $r[3]], $doc['rows']), [8, 42, 50]);
        if ($doc['footer']) {
            if ($doc['footer_title'] !== '') $d->heading($doc['footer_title'], 2);
            $d->table(['عنوان', 'مقدار'], array_map(fn($h) => [$h[0], $h[1] ?: '…………'], $doc['footer']), [50, 50]);
        }
        if ($doc['signatures']) {
            $d->table($doc['signatures'], [array_fill(0, count($doc['signatures']), "\n\nمحل امضا\n")]);
        }
        return $d->build(Settings::siteName());
    }
}
