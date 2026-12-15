<?php use App\Core\Settings; ?><!doctype html>
<html lang="fa" dir="rtl">
<head><?= App\Core\View::partial('partials/head', ['title' => $title ?? '']) ?>
<style>body{background:#fff;font-size:12px}.page{max-width:1000px;margin:auto;padding:24px}table{font-size:11px}h1{font-size:18px}h2{font-size:15px;margin-top:18px}
@media print{.noprint{display:none!important}.page{padding:0}a{text-decoration:none;color:#000}}</style>
</head>
<body><div class="page">
<div class="noprint mb-3 d-flex gap-2"><button onclick="print()" class="btn btn-primary btn-sm">چاپ / ذخیره PDF</button><button onclick="history.back()" class="btn btn-outline-secondary btn-sm">بازگشت</button></div>
<div class="d-flex justify-content-between border-bottom pb-2 mb-3"><div><b><?= e(Settings::get('org_name') ?: 'مشاور کنترل پروژه') ?></b><br><span class="text-muted">کارفرما: <?= e(Settings::get('employer_name') ?: 'شرکت برق منطقه‌ای یزد') ?></span></div>
<div class="text-start text-muted">تاریخ تهیه: <?= jdatetime(now_utc()) ?></div></div>
<?= $content ?>
<div class="border-top mt-4 pt-2 text-muted small text-center"><?= e(Settings::siteName()) ?> · طراحی و توسعه: یعقوب طیبی</div>
</div></body></html>
