<?php
declare(strict_types=1);

namespace App\Core;

use ZipArchive;

/** Minimal dependency-free XLSX reader/writer (first sheet, values only). */
final class Xlsx
{
    /** @return list<list<string>> */
    public static function read(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \RuntimeException('فایل اکسل قابل باز شدن نیست.');
        }
        $shared = [];
        if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $sx = self::xml($xml);
            foreach ($sx->si as $si) {
                $shared[] = self::richText($si);
            }
        }
        $sheetPath = self::firstSheetPath($zip);
        $xml = $zip->getFromName($sheetPath);
        $zip->close();
        if ($xml === false) {
            throw new \RuntimeException('برگه‌ای در فایل اکسل پیدا نشد.');
        }
        $sx = self::xml($xml);
        $rows = [];
        foreach ($sx->sheetData->row as $row) {
            $r = [];
            $next = 0;
            foreach ($row->c as $c) {
                $ref = (string)$c['r'];
                $col = $ref !== '' ? self::colIndex($ref) : $next;
                $next = $col + 1;
                $t = (string)$c['t'];
                if ($t === 's') {
                    $v = $shared[(int)$c->v] ?? '';
                } elseif ($t === 'inlineStr') {
                    $v = self::richText($c->is);
                } elseif ($t === 'b') {
                    $v = ((string)$c->v) === '1' ? 'TRUE' : 'FALSE';
                } else {
                    $v = (string)$c->v;
                    if ($v !== '' && is_numeric($v) && str_contains($v, 'E')) {
                        $v = rtrim(rtrim(sprintf('%.10F', (float)$v), '0'), '.');
                    }
                }
                $r[$col] = trim($v);
            }
            if (!$r) {
                continue;
            }
            $max = max(array_keys($r));
            $line = [];
            for ($i = 0; $i <= $max; $i++) {
                $line[] = $r[$i] ?? '';
            }
            $rowIdx = (int)$row['r'];
            $rows[$rowIdx > 0 ? $rowIdx : count($rows) + 1] = $line;
        }
        ksort($rows);
        return array_values($rows);
    }

    private static function xml(string $s): \SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($s, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        libxml_use_internal_errors($prev);
        if ($x === false) {
            throw new \RuntimeException('ساختار فایل اکسل معتبر نیست.');
        }
        return $x;
    }

    private static function richText(\SimpleXMLElement $node): string
    {
        if (isset($node->t)) {
            return (string)$node->t;
        }
        $s = '';
        foreach ($node->r as $r) {
            $s .= (string)$r->t;
        }
        return $s;
    }

    private static function firstSheetPath(ZipArchive $zip): string
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($wb && $rels) {
            $w = self::xml($wb);
            $w->registerXPathNamespace('m', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $sheets = $w->xpath('//m:sheets/m:sheet');
            if ($sheets) {
                $rid = (string)$sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $r = self::xml($rels);
                foreach ($r->Relationship as $rel) {
                    if ((string)$rel['Id'] === $rid) {
                        $t = ltrim((string)$rel['Target'], '/');
                        return str_starts_with($t, 'xl/') ? $t : 'xl/' . $t;
                    }
                }
            }
        }
        return 'xl/worksheets/sheet1.xml';
    }

    private static function colIndex(string $ref): int
    {
        preg_match('/^[A-Z]+/', strtoupper($ref), $m);
        $n = 0;
        foreach (str_split($m[0] ?? 'A') as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    private static function colName(int $i): string
    {
        $s = '';
        $i++;
        while ($i > 0) {
            $m = ($i - 1) % 26;
            $s = chr(65 + $m) . $s;
            $i = intdiv($i - 1, 26);
        }
        return $s;
    }

    /** Build an XLSX file (RTL sheet, bold header row) and return its binary content. */
    public static function build(array $header, array $rows, string $sheetName = 'Sheet1'): string
    {
        $esc = fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0" rightToLeft="1"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<cols>';
        foreach ($header as $i => $h) {
            $w = max(10, min(45, mb_strlen((string)$h) + 6));
            $sheet .= sprintf('<col min="%d" max="%d" width="%d" customWidth="1"/>', $i + 1, $i + 1, $w);
        }
        $sheet .= '</cols><sheetData>';
        $all = array_merge([$header], $rows);
        foreach ($all as $ri => $row) {
            $sheet .= '<row r="' . ($ri + 1) . '">';
            foreach (array_values($row) as $ci => $v) {
                $ref = self::colName($ci) . ($ri + 1);
                $style = $ri === 0 ? ' s="1"' : '';
                if ($ri > 0 && (is_int($v) || is_float($v))) {
                    $sheet .= "<c r=\"$ref\"$style><v>" . $v . '</v></c>';
                } elseif ($v === null || $v === '') {
                    continue;
                } else {
                    $sheet .= "<c r=\"$ref\" t=\"inlineStr\"$style><is><t xml:space=\"preserve\">" . $esc($v) . '</t></is></c>';
                }
            }
            $sheet .= '</row>';
        }
        $sheet .= '</sheetData></worksheet>';

        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $esc(mb_substr($sheetName, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Tahoma"/></font><font><b/><sz val="11"/><name val="Tahoma"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFDDEBF7"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs></styleSheet>',
            'xl/worksheets/sheet1.xml' => $sheet,
        ];
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bin = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $bin;
    }

    public static function download(string $filename, array $header, array $rows, string $sheet = 'Sheet1'): never
    {
        $bin = self::build($header, $rows, $sheet);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename=\"export.xlsx\"; filename*=UTF-8''" . rawurlencode($filename));
        header('Content-Length: ' . strlen($bin));
        echo $bin;
        exit;
    }

    /** Read CSV (UTF-8 with/without BOM, or Windows-1256). */
    public static function readCsv(string $path): array
    {
        $raw = (string)file_get_contents($path);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = (string)@iconv('Windows-1256', 'UTF-8//IGNORE', $raw);
        }
        $rows = [];
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $raw);
        rewind($fh);
        $first = fgets($fh) ?: '';
        $delim = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
        rewind($fh);
        while (($r = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
            if ($r === [null]) {
                continue;
            }
            $rows[] = array_map(fn($v) => trim((string)$v), $r);
        }
        fclose($fh);
        return $rows;
    }
}
