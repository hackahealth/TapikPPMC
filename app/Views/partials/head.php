<?php use App\Core\Csrf; use App\Core\Settings; ?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= Csrf::token() ?>">
<meta name="author" content="یعقوب طیبی">
<title><?= e(($title ?? '') ? $title . ' | ' : '') ?><?= e(Settings::siteName()) ?></title>
<link rel="stylesheet" href="<?= asset('vendor/bootstrap/bootstrap.rtl.min.css') ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
