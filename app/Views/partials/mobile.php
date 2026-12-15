<?php use App\Core\Auth; use App\Core\Csrf; ?><!doctype html>
<html lang="fa" dir="rtl">
<head><?= App\Core\View::partial('partials/head', ['title' => $title ?? '']) ?>
<meta name="theme-color" content="#12506b"><link rel="manifest" href="<?= url('manifest.webmanifest') ?>">
<style>body{padding-bottom:70px}.cap-btn{min-height:64px;font-size:1.05rem}</style>
</head>
<body>
<nav class="navbar navbar-dark bg-brand sticky-top"><div class="container-fluid">
  <a class="navbar-brand" href="<?= url('inspect') ?>">☀ بازدید میدانی</a>
  <div class="d-flex gap-2 align-items-center"><span class="text-white-50 small"><?= e(Auth::user()['full_name'] ?? '') ?></span>
  <?php if (Auth::is('admin', 'controller')): ?><a class="btn btn-sm btn-outline-light" href="<?= url('') ?>">سامانه</a><?php endif; ?>
  <form method="post" action="<?= url('logout') ?>"><?= Csrf::field() ?><button class="btn btn-sm btn-outline-light">خروج</button></form></div>
</div></nav>
<main class="container py-3" style="max-width:720px">
  <?php foreach (take_flashes() as [$type, $msg]): ?><div class="alert alert-<?= e($type) ?>"><?= e($msg) ?></div><?php endforeach; ?>
  <?= $content ?>
</main>
<script src="<?= asset('vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
<script src="<?= asset('js/app.js') ?>"></script>
<script src="<?= asset('js/inspect.js') ?>"></script>
<script>if ('serviceWorker' in navigator) navigator.serviceWorker.register('<?= url('sw.js') ?>').catch(function(){});</script>
</body></html>
