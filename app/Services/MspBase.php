<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * The consultant's base MS Project file (WBS + weights in Number1 + required evidence in Text1).
 * Applicants download it, fill dates / % complete in MS Project and upload it back (File → Save As → XML).
 * Uploads are rejected if the structure (tasks, WBS codes, names, levels, weights, evidence text) was changed.
 */
final class MspBase
{
    private const NS = 'http://schemas.microsoft.com/project';

    public static function path(): string
    {
        $custom = APP_ROOT . '/storage/msp/base.xml';
        return is_file($custom) ? $custom : APP_ROOT . '/app/Data/wbs_base.xml';
    }

    public static function isCustom(): bool
    {
        return is_file(APP_ROOT . '/storage/msp/base.xml');
    }

    private static function load(string $path): \DOMDocument
    {
        $raw = (string)file_get_contents($path);
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $raw !== '' && $doc->loadXML($raw, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement?->localName !== 'Project' || $doc->documentElement->namespaceURI !== self::NS) {
            throw new \RuntimeException('فایل، XML نرم‌افزار MS Project نیست. در MS Project از File → Save As نوع «XML Format (*.xml)» را انتخاب کنید.');
        }
        return $doc;
    }

    private static function norm(string $s): string
    {
        $s = str_replace(['ي', 'ك', "\u{200C}", "\u{00A0}"], ['ی', 'ک', ' ', ' '], $s);
        return trim((string)preg_replace('/\s+/u', ' ', latin_digits($s)));
    }

    private static function date(?string $s): ?string
    {
        return $s && preg_match('/^\d{4}-\d{2}-\d{2}/', $s) ? substr($s, 0, 10) : null;
    }

    /**
     * @return array<string, array{uid:string,wbs:string,name:string,level:int,summary:bool,weight:?float,evidence:string,start:?string,finish:?string,pct:?float,actual_start:?string,actual_finish:?string}>
     *         keyed by WBS code
     */
    public static function parse(string $path): array
    {
        $doc = self::load($path);
        $x = new \DOMXPath($doc);
        $x->registerNamespace('p', self::NS);
        $fid = [];
        foreach ($x->query('/p:Project/p:ExtendedAttributes/p:ExtendedAttribute') as $ea) {
            $fid[$x->evaluate('string(p:FieldName)', $ea)] = $x->evaluate('string(p:FieldID)', $ea);
        }
        $num1 = $fid['Number1'] ?? '188743767';
        $txt1 = $fid['Text1'] ?? '188743731';
        $out = [];
        foreach ($x->query('/p:Project/p:Tasks/p:Task') as $t) {
            $g = fn(string $k) => trim($x->evaluate("string(p:$k)", $t));
            if ($g('IsNull') === '1') continue;
            $wbs = $g('WBS') ?: $g('OutlineNumber');
            $level = (int)$g('OutlineLevel');
            if ($level === 0) $wbs = '0';
            $w = null;
            $ev = '';
            foreach ($x->query('p:ExtendedAttribute', $t) as $ea) {
                $id = $x->evaluate('string(p:FieldID)', $ea);
                $val = $x->evaluate('string(p:Value)', $ea);
                if ($id === $num1) $w = (float)$val;
                if ($id === $txt1) $ev = $val;
            }
            $pct = $g('PercentComplete');
            $out[$wbs] = ['uid' => $g('UID'), 'wbs' => $wbs, 'name' => $g('Name'), 'level' => $level, 'summary' => $g('Summary') === '1', 'weight' => $w, 'evidence' => $ev,
                'start' => self::date($g('Start')), 'finish' => self::date($g('Finish')), 'pct' => $pct === '' ? null : (float)$pct,
                'actual_start' => self::date($g('ActualStart')), 'actual_finish' => self::date($g('ActualFinish'))];
        }
        if (!$out) throw new \RuntimeException('در فایل MS Project فعالیتی پیدا نشد.');
        return $out;
    }

    /** Differences between an uploaded file and the base structure; empty = structure unchanged. */
    public static function compare(array $base, array $up): array
    {
        $err = [];
        foreach ($base as $code => $b) {
            if ((string)$code === '0') continue;
            $u = $up[$code] ?? null;
            if (!$u) { $err[] = "فعالیت $code «{$b['name']}» حذف شده است."; continue; }
            if (self::norm($u['name']) !== self::norm($b['name'])) $err[] = "نام فعالیت $code تغییر کرده است: «{$u['name']}»";
            if ($u['level'] !== $b['level']) $err[] = "سطح فعالیت $code تغییر کرده است.";
            if ($b['weight'] !== null && ($u['weight'] === null || abs($u['weight'] - $b['weight']) > 0.0001)) $err[] = "وزن فعالیت $code (ستون Number1) تغییر کرده است.";
            if (self::norm($u['evidence']) !== self::norm($b['evidence'])) $err[] = "اسناد مثبته فعالیت $code (ستون Text1) تغییر کرده است.";
        }
        foreach ($up as $code => $u) {
            if ((string)$code !== '0' && !isset($base[$code])) $err[] = "فعالیت اضافه $code «{$u['name']}» در فایل هست؛ ساختار مبنا نباید تغییر کند.";
        }
        return $err;
    }

    /** Parse + validate an upload against the base. Throws with all differences. */
    public static function validate(string $path): array
    {
        $up = self::parse($path);
        $err = self::compare(self::parse(self::path()), $up);
        if ($err) {
            throw new \RuntimeException("ساختار فایل با MSP مبنا مطابقت ندارد (فقط تاریخ‌ها و درصد پیشرفت قابل تغییر است): " . implode(' • ', array_slice($err, 0, 15))
                . (count($err) > 15 ? ' • و ' . (count($err) - 15) . ' مورد دیگر' : ''));
        }
        return $up;
    }

    /** Evidence text (Text1) of each WBS code in the base file. */
    public static function evidenceHints(): array
    {
        try {
            return array_filter(array_map(fn($t) => $t['evidence'], self::parse(self::path())), 'strlen');
        } catch (\Throwable) {
            return [];
        }
    }

    /** Base file for one project: project name in the header, approved plan dates filled in where available. */
    public static function forProject(array $p): string
    {
        $doc = self::load(self::path());
        $x = new \DOMXPath($doc);
        $x->registerNamespace('p', self::NS);
        foreach (['Title' => 'برنامه زمان‌بندی ' . $p['name'] . ' (' . $p['code'] . ')'] as $tag => $val) {
            foreach ($x->query("/p:Project/p:$tag") as $n) $n->textContent = $val;
        }
        foreach ($x->query('/p:Project/p:Tasks/p:Task[p:OutlineLevel="0"]/p:Name') as $n) $n->textContent = $p['name'];
        $plan = [];
        foreach (DB::all('SELECT wbs_code, planned_start, planned_finish FROM project_wbs WHERE project_id = ? AND planned_start IS NOT NULL', [$p['id']]) as $r) {
            $plan[$r['wbs_code']] = $r;
        }
        if ($plan) {
            foreach ($x->query('/p:Project/p:Tasks/p:Task') as $t) {
                $code = trim($x->evaluate('string(p:WBS)', $t));
                if (!isset($plan[$code]) || $x->evaluate('string(p:Summary)', $t) === '1') continue;
                foreach (['Start' => $plan[$code]['planned_start'] . 'T08:00:00', 'Finish' => $plan[$code]['planned_finish'] . 'T16:00:00'] as $tag => $val) {
                    foreach ($x->query("p:$tag", $t) as $n) $n->textContent = $val;
                }
                foreach ($x->query('p:Duration', $t) as $n) $n->parentNode->removeChild($n);
                foreach ($x->query('p:ManualStart|p:ManualFinish', $t) as $n) $n->parentNode->removeChild($n);
            }
        }
        return (string)$doc->saveXML();
    }

    /** Replace the base file (admin). The WBS codes must exist in the system WBS. */
    public static function replace(string $tmp): array
    {
        $tasks = self::parse($tmp);
        $codes = array_column(DB::all('SELECT code FROM wbs_items'), 'code');
        $missing = array_diff(array_map("strval", array_filter(array_keys($tasks), fn($c) => (string)$c !== "0")), $codes);
        if ($missing) throw new \RuntimeException('این کدهای WBS در سامانه تعریف نشده‌اند: ' . implode('، ', array_slice($missing, 0, 10)));
        @mkdir(APP_ROOT . '/storage/msp', 0750, true);
        if (!copy($tmp, APP_ROOT . '/storage/msp/base.xml')) throw new \RuntimeException('ذخیره فایل مبنا ممکن نشد.');
        return $tasks;
    }
}
