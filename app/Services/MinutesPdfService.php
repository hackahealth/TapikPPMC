<?php
declare(strict_types=1);

namespace App\Services;

/** Render the same resolved, previously stored inspection minutes as Word/print.
 * Optional maintained PHP>=8.3 renderer; all record strings are escaped, never HTML/URLs.
 */
final class MinutesPdfService
{
    private const FONT_DIR = '/vendor/tecnickcom/tc-lib-pdf-font/target/fonts';
    public const MAX_INPUT_BYTES = 262144;

    public static function available(): bool
    {
        $fonts = APP_ROOT . self::FONT_DIR;
        foreach (['ctype','curl','filter','hash','json','mbstring','openssl','pcre','xml','zlib'] as $ext) {
            if (!extension_loaded($ext)) return false;
        }
        return PHP_VERSION_ID >= 80300
            && is_file(APP_ROOT . '/vendor/autoload.php')
            && is_file($fonts . '/core/helvetica.json')
            && is_file($fonts . '/dejavu/dejavusans.json')
            && is_file($fonts . '/dejavu/dejavusansb.json');
    }

    private static function txt(mixed $value): string
    {
        return nl2br(htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }

    /** Static markup built exclusively from escaped plain-text fields. */
    public static function markup(array $doc, string $number): string
    {
        if (strlen(json_encode($doc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_INPUT_BYTES) {
            throw new \LengthException('minutes_pdf_input_too_large');
        }
        $e = self::txt(...);
        $html = '<div dir="rtl" style="font-family:dejavusans;font-size:10pt;text-align:right;">';
        if ($doc['logo'] !== '') $html .= '<p style="font-size:10pt;">'.$e($doc['logo']).'</p>';
        $html .= '<h1 style="font-size:16pt;color:#12334d;">'.$e($doc['title']).'</h1><p>شماره صورتجلسه: '.$e($number).'</p>';
        $table = '<table border="1" cellpadding="4" cellspacing="0" style="width:100%;border-color:#9ca8b1;">';
        $html .= $table;
        foreach ($doc['header'] as $row) {
            $html .= '<tr><td style="width:65%;">'.$e($row[1]).'</td><td style="width:35%;background-color:#edf2f6;"><b>'.$e($row[0]).'</b></td></tr>';
        }
        $html .= '</table><h2 style="font-size:13pt;color:#12334d;">'.$e($doc['rows_title']).'</h2>'.$table;
        $html .= '<thead><tr style="background-color:#edf2f6;"><th style="width:53%;">مشاهدات</th><th style="width:38%;">شرح کار / WBS</th><th style="width:9%;">ردیف</th></tr></thead>';
        foreach ($doc['rows'] as $row) {
            $html .= '<tr><td style="width:53%;">'.$e($row[3]).'</td><td style="width:38%;">'.$e($row[1]).($row[2]!=='' ? '<br>'.$e($row[2]) : '').'</td><td style="width:9%;">'.$e($row[0]).'</td></tr>';
        }
        $html .= '</table>';
        if ($doc['footer']) {
            $html .= '<h2 style="font-size:13pt;color:#12334d;">'.$e($doc['footer_title']).'</h2>'.$table;
            foreach ($doc['footer'] as $row) $html .= '<tr><td style="width:65%;">'.$e($row[1]).'</td><td style="width:35%;">'.$e($row[0]).'</td></tr>';
            $html .= '</table>';
        }
        if ($doc['signatures']) {
            foreach (array_chunk($doc['signatures'],4) as $group) {
                $width = round(100/count($group),2).'%';
                $html .= $table.'<thead><tr style="background-color:#edf2f6;">';
                foreach (array_reverse($group) as $label) $html .= '<th style="width:'.$width.';">'.$e($label).'</th>';
                $html .= '</tr></thead><tr>';
                foreach ($group as $unused) $html .= '<td style="height:16mm;width:'.$width.';">محل امضا</td>';
                $html .= '</tr></table>';
            }
        }
        return $html.'</div>';
    }

    public static function render(array $doc, string $number): string
    {
        if (!self::available()) throw new \RuntimeException('minutes_pdf_renderer_unavailable');
        $html = self::markup($doc,$number);
        // Never allow the external library to inspect user-provided HTML, URLs, paths or fonts.
        $fonts = realpath(APP_ROOT . self::FONT_DIR);
        if (!defined('K_PATH_FONTS')) define('K_PATH_FONTS',$fonts);
        if (K_PATH_FONTS !== $fonts) throw new \RuntimeException('minutes_pdf_font_path_conflict');
        require_once APP_ROOT.'/vendor/autoload.php';
        $pdf = new \Com\Tecnick\Pdf\Tcpdf(subsetfont:true,fileOptions:['allowedHosts'=>[], 'allowedPaths'=>[], 'markupAllowedPaths'=>[]]);
        $pdf->setRTL(true);
        $pdf->setTitle((string)$doc['title']);
        $font = $pdf->font->insert($pdf->pon,'dejavusans','',10);
        $pdf->addPage(['margin'=>['PL'=>15,'PR'=>15,'CT'=>15,'CB'=>15]]);
        $pdf->page->addContent($font['out']);
        $pdf->addHTMLCell(html:$html,posx:15,posy:15,width:180);
        $bytes = $pdf->getOutPDFString();
        if (!str_starts_with($bytes,'%PDF-')) throw new \RuntimeException('minutes_pdf_render_error');
        return $bytes;
    }
}
