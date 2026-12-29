<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

final class Seeder
{
    public static function wbs(): int
    {
        $items = require APP_ROOT . '/app/Data/wbs.php';
        $codes = array_column($items, 0);
        $n = 0;
        foreach ($items as $i => [$code, $title, $weight, $evidence]) {
            $parts = explode('.', $code);
            $parent = count($parts) > 1 ? implode('.', array_slice($parts, 0, -1)) : null;
            $leaf = 1;
            foreach ($codes as $c) {
                if (str_starts_with($c, $code . '.')) {
                    $leaf = 0;
                    break;
                }
            }
            DB::run('INSERT INTO wbs_items (code, parent_code, title, weight, evidence_type, level, sort_order, is_leaf)
                     VALUES (?,?,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE title=VALUES(title), weight=VALUES(weight), evidence_type=VALUES(evidence_type),
                     level=VALUES(level), sort_order=VALUES(sort_order), is_leaf=VALUES(is_leaf), parent_code=VALUES(parent_code)',
                [$code, $parent, $title, $weight, $evidence, count($parts), $i + 1, $leaf]);
            $n++;
        }
        foreach (MspBase::evidenceHints() as $code => $hint) {
            DB::run('UPDATE wbs_items SET evidence_hint = ? WHERE code = ?', [mb_substr($hint, 0, 500), $code]);
        }
        return $n;
    }

    /**
     * Load a plant list file (CSV/XLSX, same columns as the Excel import). Returns [created, updated].
     * The contract list holds personal contact data, so it is not shipped in the repository.
     */
    public static function plants(string $path, string $name = ''): array
    {
        if (!is_file($path)) {
            return [0, 0];
        }
        $rows = strtolower(pathinfo($name ?: $path, PATHINFO_EXTENSION)) === 'xlsx' ? \App\Core\Xlsx::read($path) : \App\Core\Xlsx::readCsv($path);
        $header = array_shift($rows);
        $map = ProjectService::mapHeader($header);
        $created = $updated = 0;
        foreach ($rows as $raw) {
            [$d] = ProjectService::parseRow($raw, $map);
            if (empty($d['investor'])) {
                continue;
            }
            $existing = ProjectService::findExisting($d);
            if ($existing) {
                ProjectService::update((int)$existing['id'], array_filter($d, fn($v) => $v !== null), false);
                $updated++;
            } else {
                ProjectService::create($d, false);
                $created++;
            }
        }
        return [$created, $updated];
    }

    public static function mdl(): int
    {
        if ((int)DB::value('SELECT COUNT(*) FROM mdl_templates')) {
            return 0;
        }
        $n = 0;
        foreach (require APP_ROOT . '/app/Data/mdl.php' as $i => [$disc, $type, $title, $wbs, $min]) {
            DB::insert('mdl_templates', ['discipline' => $disc, 'doc_type' => $type, 'title' => $title, 'wbs_code' => $wbs,
                'capacity_min_mw' => $min, 'sort_order' => $i + 1]);
            $n++;
        }
        return $n;
    }

    public static function checklist(): int
    {
        if ((int)DB::value('SELECT COUNT(*) FROM checklist_items')) {
            return 0;
        }
        $n = 0;
        foreach (require APP_ROOT . '/app/Data/checklist.php' as $wbs => $items) {
            foreach ($items as $i => $text) {
                DB::insert('checklist_items', ['wbs_code' => $wbs, 'text' => $text, 'sort_order' => $i + 1]);
                $n++;
            }
        }
        return $n;
    }

    public static function reportTemplates(): void
    {
        if ((int)DB::value('SELECT COUNT(*) FROM report_templates')) {
            return;
        }
        $t = require APP_ROOT . '/app/Data/report_template.php';
        DB::insert('report_templates', ['name' => 'قالب پیشنهادی گزارش ماهانه نیروگاه', 'scope' => 'project',
            'sections_json' => json_encode($t['project'], JSON_UNESCAPED_UNICODE), 'is_approved' => 0, 'updated_at' => now_utc()]);
        DB::insert('report_templates', ['name' => 'قالب پیشنهادی گزارش ماهانه کل پروژه‌ها', 'scope' => 'overall',
            'sections_json' => json_encode($t['overall'], JSON_UNESCAPED_UNICODE), 'is_approved' => 0, 'updated_at' => now_utc()]);
    }

    /** Upgrade existing custom templates without replacing their text sections or ordering. */
    public static function upgradeReportMediaTemplates(): void
    {
        if (\App\Core\Settings::get('report_media_templates_236') === '1') return;
        $defaults = require APP_ROOT . '/app/Data/report_template.php';
        foreach (DB::all('SELECT * FROM report_templates') as $t) {
            $s = json_decode((string)$t['sections_json'], true);
            if (!is_array($s)) continue;
            $new = $s;
            foreach ($defaults[$t['scope']] ?? [] as $section) {
                if (!in_array($section['source'] ?? '', ['monthly_photos','monthly_satellite'], true)) continue;
                if (in_array($section['source'], array_column($new,'source'), true)) continue;
                while (in_array($section['key'], array_column($new,'key'), true)) $section['key'] .= '_';
                $new[] = $section;
            }
            if ($new !== $s) DB::update('report_templates', ['sections_json'=>json_encode($new,JSON_UNESCAPED_UNICODE), 'is_approved'=>0, 'updated_at'=>now_utc()], 'id=?', [$t['id']]);
        }
        // Populate only the new image sections for existing drafts; preserve all narrative and progress numbers.
        foreach (DB::all('SELECT r.*,t.sections_json FROM reports r JOIN report_templates t ON t.id=r.template_id WHERE r.status="draft"') as $r) {
            $data=json_decode((string)$r['data_json'],true) ?: [];
            $p=$r['project_id']?DB::one('SELECT * FROM projects WHERE id=?',[$r['project_id']]):null;
            if ($r['project_id'] && !$p) continue;
            [$from,$to]=ReportService::range($r['period']);
            $old=$data;
            foreach (ReportService::sections($r) as $s) if (in_array($s['source']??'',['monthly_photos','monthly_satellite'],true) && !array_key_exists($s['key'],$data)) {
                $data[$s['key']]=ReportMediaService::collect($s['source']==='monthly_photos'?'photo':'satellite',$p,$from,$to);
            }
            if ($data!==$old) DB::update('reports',['data_json'=>json_encode($data,JSON_UNESCAPED_UNICODE),'updated_at'=>now_utc()],'id=? AND status="draft"',[$r['id']]);
        }
        \App\Core\Settings::set('report_media_templates_236','1');
    }

    /** Refresh satellite-only snapshots of existing drafts after reference policy upgrade. */
    public static function upgradeReportSatelliteReferences(): void
    {
        if (\App\Core\Settings::get('report_satellite_references_237') === '1') return;
        foreach (DB::all('SELECT r.*,t.sections_json FROM reports r JOIN report_templates t ON t.id=r.template_id WHERE r.status="draft"') as $r) {
            $data=json_decode((string)$r['data_json'],true) ?: [];
            $old=$data;
            $p=$r['project_id']?DB::one('SELECT * FROM projects WHERE id=?',[$r['project_id']]):null;
            if ($r['project_id'] && !$p) continue;
            [$from,$to]=ReportService::range($r['period']);
            foreach (ReportService::sections($r) as $s) if (($s['source']??'')==='monthly_satellite') {
                $data[$s['key']]=ReportMediaService::collect('satellite',$p,$from,$to);
            }
            if ($data!==$old) DB::update('reports',['data_json'=>json_encode($data,JSON_UNESCAPED_UNICODE),'updated_at'=>now_utc()],'id=? AND status="draft"',[$r['id']]);
        }
        \App\Core\Settings::set('report_satellite_references_237','1');
    }

    public static function all(): array
    {
        $r = ['wbs' => self::wbs(), 'mdl' => self::mdl(), 'checklist' => self::checklist()];
        self::reportTemplates();
        MinutesService::seed();
        if (!\App\Core\Settings::get('bot_secret')) {
            \App\Core\Settings::set('bot_secret', bin2hex(random_bytes(16)));
        }
        return $r;
    }
}
