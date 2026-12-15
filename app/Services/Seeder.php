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
