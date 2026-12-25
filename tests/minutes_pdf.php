<?php
declare(strict_types=1);
// Renderer fixture: no database, network, or production records.
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT.'/app/Services/MinutesPdfService.php';
use App\Services\MinutesPdfService as PDF;
$doc = [
    'title'=>'صورتجلسه بازدید نیروگاه خورشیدی آزمایشی',
    'logo'=>'نام سازمان آزمایشی',
    'header'=>[['تاریخ','۱۴۰۵/۱۰/۰۴'],['شناسه','LAB-001'],['درصد','0'],['خالی','']],
    'rows_title'=>'مشاهدات بازدید',
    'rows'=>[[1,'بازرسی کابل','WBS-A','متن فارسی و English 123'],[2,'پیشرفت','WBS-B','<img src="https://invalid.example/private">']],
    'footer_title'=>'موارد قابل پیگیری','footer'=>[['یادداشت','تست آزمایشگاهی']], 'signatures'=>['بازرس','مدیر'],
];
$markup=PDF::markup($doc,'LAB-0001');
if (str_contains($markup,'<img') || !str_contains($markup,'&lt;img') || !str_contains($markup,'>0<')) throw new RuntimeException('unescaped field or zero lost');
$large=$doc; $large['rows'][0][3]=str_repeat('x',PDF::MAX_INPUT_BYTES);
try { PDF::markup($large,'LAB'); throw new RuntimeException('input size accepted'); } catch (LengthException) {}
if (!PDF::available()) {
    try { PDF::render($doc,'LAB'); throw new RuntimeException('renderer unavailable but accepted'); } catch (RuntimeException $e) { if ($e->getMessage()!=='minutes_pdf_renderer_unavailable') throw $e; }
    echo "PDF renderer unavailable; fallback/markup checks OK\n";
    exit(0);
}
foreach (range(3,40) as $i) $doc['rows'][]=[$i,'مشاهده شماره '.$i,'WBS-'.$i,'توضیحات واقعی آزمایشی، بدون داده عملیاتی. پیشرفت مشاهده شده: ۰ درصد.'];
$pdf=PDF::render($doc,'LAB-0001');
if (!str_starts_with($pdf,'%PDF-') || strlen($pdf)<1000 || !str_contains($pdf,'%%EOF')) throw new RuntimeException('not PDF bytes');
if (isset($argv[1])) file_put_contents($argv[1],$pdf);
echo "Actual stored-minutes PDF fixture generated (".strlen($pdf)." bytes)\n";
