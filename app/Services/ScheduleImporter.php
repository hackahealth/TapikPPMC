<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Jalali;
use App\Core\Xlsx;

/**
 * Reads MS Project XML (File → Save As → XML), Primavera P6 XER / P6 XML and Excel schedules.
 * Returns task rows: [ref, name, wbs_guess, start, finish] (dates Y-m-d) and maps them to our WBS leaves.
 */
final class ScheduleImporter
{
    public static function parse(string $path, string $origName): array
    {
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if ($ext === 'mpp') {
            throw new \RuntimeException('فایل mpp مستقیم خوانده نمی‌شود. فایل MSP مبنا را از همین صفحه دریافت کنید، در MS Project تاریخ‌ها را وارد و با File → Save As نوع «XML Format (*.xml)» ذخیره و بارگذاری کنید.');
        }
        return match ($ext) {
            'xer' => self::xer($path),
            'xml' => self::xml($path),
            'xlsx' => self::excel(Xlsx::read($path)),
            'csv' => self::excel(Xlsx::readCsv($path)),
            default => throw new \RuntimeException('فرمت پشتیبانی‌شده: XML (MSP یا P6)، XER (Primavera) و XLSX/CSV.'),
        };
    }

    private static function d(?string $s): ?string
    {
        if (!$s) return null;
        $s = trim($s);
        if ($j = Jalali::parse(substr($s, 0, 10))) return $j;
        $t = strtotime($s);
        return $t ? date('Y-m-d', $t) : null;
    }

    private static function xml(string $path): array
    {
        $raw = (string)file_get_contents($path);
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($raw, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_use_internal_errors($prev);
        if (!$x) throw new \RuntimeException('فایل XML معتبر نیست.');
        $rows = [];
        $root = $x->getName();
        if ($root === 'Project' && isset($x->Tasks)) { // MS Project — must be the consultant's base file with unchanged structure
            MspBase::validate($path);
            foreach ($x->Tasks->Task as $t) {
                if ((string)$t->Summary === '1' && (string)$t->OutlineLevel === '0') continue;
                $texts = [];
                foreach ($t->ExtendedAttribute ?? [] as $ea) $texts[] = (string)$ea->Value;
                $rows[] = [
                    'ref' => (string)$t->UID, 'name' => (string)$t->Name, 'start' => self::d((string)$t->Start), 'finish' => self::d((string)$t->Finish),
                    'hints' => array_filter([(string)$t->WBS, (string)$t->OutlineNumber, ...$texts]), 'summary' => (string)$t->Summary === '1',
                ];
            }
            return $rows;
        }
        // Primavera P6 XML (APIBusinessObjects)
        $x->registerXPathNamespace('p', $x->getNamespaces(true)[''] ?? 'http://xmlns.oracle.com/Primavera/P6/V8.3/API/BusinessObjects');
        $wbs = [];
        foreach ($x->xpath('//p:WBS') ?: $x->xpath('//WBS') ?: [] as $w) {
            $wbs[(string)$w->ObjectId] = ['code' => (string)$w->Code, 'name' => (string)$w->Name, 'parent' => (string)$w->ParentObjectId];
        }
        $acts = $x->xpath('//p:Activity') ?: $x->xpath('//Activity') ?: [];
        if (!$acts) throw new \RuntimeException('در فایل XML فعالیتی (Task/Activity) پیدا نشد.');
        foreach ($acts as $a) {
            $w = $wbs[(string)$a->WBSObjectId] ?? null;
            $rows[] = [
                'ref' => (string)$a->Id, 'name' => (string)$a->Name,
                'start' => self::d((string)($a->PlannedStartDate ?: $a->StartDate)), 'finish' => self::d((string)($a->PlannedFinishDate ?: $a->FinishDate)),
                'hints' => array_filter([(string)$a->Id, $w['code'] ?? '', $w['name'] ?? '']), 'summary' => false,
            ];
        }
        return $rows;
    }

    private static function xer(string $path): array
    {
        $raw = (string)file_get_contents($path);
        if (!mb_check_encoding($raw, 'UTF-8')) $raw = (string)@iconv('Windows-1256', 'UTF-8//IGNORE', $raw);
        $tables = [];
        $cur = null;
        $fields = [];
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            $c = explode("\t", $line);
            if ($c[0] === '%T') { $cur = trim($c[1] ?? ''); $tables[$cur] = []; }
            elseif ($c[0] === '%F') { $fields = array_slice($c, 1); }
            elseif ($c[0] === '%R' && $cur) { $tables[$cur][] = array_combine(array_slice($fields, 0, count($c) - 1), array_slice(array_pad($c, count($fields) + 1, ''), 1, count($fields))) ?: []; }
        }
        if (empty($tables['TASK'])) throw new \RuntimeException('جدول TASK در فایل XER پیدا نشد.');
        $wbs = [];
        foreach ($tables['PROJWBS'] ?? [] as $w) $wbs[$w['wbs_id']] = $w;
        $rows = [];
        foreach ($tables['TASK'] as $t) {
            $w = $wbs[$t['wbs_id'] ?? ''] ?? [];
            $rows[] = [
                'ref' => $t['task_code'] ?? '', 'name' => $t['task_name'] ?? '',
                'start' => self::d($t['target_start_date'] ?? $t['early_start_date'] ?? null), 'finish' => self::d($t['target_end_date'] ?? $t['early_end_date'] ?? null),
                'hints' => array_filter([$t['task_code'] ?? '', $w['wbs_short_name'] ?? '', $w['wbs_name'] ?? '']), 'summary' => false,
            ];
        }
        return $rows;
    }

    private static function excel(array $rows): array
    {
        $out = [];
        $hdr = null;
        foreach ($rows as $r) {
            if ($hdr === null) {
                $h = array_map(fn($v) => mb_strtolower(trim((string)$v)), $r);
                $find = function (array $names) use ($h) { foreach ($h as $i => $v) foreach ($names as $n) if (str_contains($v, $n)) return $i; return null; };
                $ci = $find(['کد', 'code', 'wbs']);
                $si = $find(['شروع', 'start']);
                $fi = $find(['پایان', 'finish', 'end']);
                $ni = $find(['شرح', 'عنوان', 'name', 'title']);
                if ($ci !== null && $si !== null && $fi !== null) { $hdr = [$ci, $si, $fi, $ni]; }
                continue;
            }
            [$ci, $si, $fi, $ni] = $hdr;
            if (trim((string)($r[$ci] ?? '')) === '') continue;
            $out[] = ['ref' => (string)$r[$ci], 'name' => (string)($r[$ni] ?? ''), 'start' => self::excelDate($r[$si] ?? ''), 'finish' => self::excelDate($r[$fi] ?? ''),
                'hints' => [(string)$r[$ci]], 'summary' => false];
        }
        if (!$out) throw new \RuntimeException('ستون‌های «کد WBS»، «شروع» و «پایان» در فایل پیدا نشد. از قالب نمونه استفاده کنید.');
        return $out;
    }

    private static function excelDate(string $v): ?string
    {
        $v = trim(latin_digits($v));
        if (is_numeric($v) && (float)$v > 20000 && (float)$v < 80000) return date('Y-m-d', (int)(((float)$v - 25569) * 86400));
        return self::d($v);
    }

    /** Guess our WBS code for each row. */
    public static function map(array $rows): array
    {
        $codes = array_column(DB::all('SELECT code FROM wbs_items'), 'code');
        usort($codes, fn($a, $b) => strlen($b) <=> strlen($a));
        foreach ($rows as &$r) {
            $r['wbs'] = null;
            foreach ([...$r['hints'], $r['name']] as $h) {
                $h = latin_digits((string)$h);
                foreach ($codes as $c) {
                    if ($h === $c || preg_match('/(^|[^0-9.])' . preg_quote($c, '/') . '([^0-9.]|$)/', $h)) { $r['wbs'] = $c; break 2; }
                }
            }
        }
        return $rows;
    }

    /**
     * Turn mapped rows into leaf start/finish (parents spread to leaves without own dates).
     * @return array<string, array{0:string,1:string}>
     */
    public static function toLeaves(array $rows): array
    {
        $items = DB::all('SELECT code, is_leaf FROM wbs_items ORDER BY sort_order');
        $leaf = [];
        $parent = [];
        foreach ($rows as $r) {
            if (empty($r['wbs']) || !$r['start'] || !$r['finish']) continue;
            $isLeaf = (bool)array_filter($items, fn($i) => $i['code'] === $r['wbs'] && $i['is_leaf']);
            $cur = $isLeaf ? ($leaf[$r['wbs']] ?? null) : ($parent[$r['wbs']] ?? null);
            $val = [$cur ? min($cur[0], $r['start']) : $r['start'], $cur ? max($cur[1], $r['finish']) : $r['finish']];
            if ($isLeaf) {
                $leaf[$r['wbs']] = $val;
            } else {
                $parent[$r['wbs']] = $val;
            }
        }
        foreach ($items as $i) {
            if (!$i['is_leaf'] || isset($leaf[$i['code']])) continue;
            $parts = explode('.', $i['code']);
            while (count($parts) > 1) {
                array_pop($parts);
                $pc = implode('.', $parts);
                if (isset($parent[$pc])) { $leaf[$i['code']] = $parent[$pc]; break; }
            }
        }
        foreach ($leaf as $c => [$s, $f]) {
            if ($f < $s) $leaf[$c] = [$f, $s];
        }
        return $leaf;
    }
}
