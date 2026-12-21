<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Settings;
$u = Auth::user();
$path = '/' . trim(substr(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', strlen(base_path())), '/');
$active = fn(string $p) => ($p === '/' ? $path === '/' : str_starts_with($path, $p)) ? ' active' : '';
?><!doctype html>
<html lang="fa" dir="rtl">
<head><?= App\Core\View::partial('partials/head', ['title' => $title ?? '']) ?>
<?php if (!empty($withMap)): ?>
<link rel="stylesheet" href="<?= asset('vendor/leaflet/leaflet.css') ?>">
<link rel="stylesheet" href="<?= asset('vendor/leaflet-draw/leaflet.draw.css') ?>">
<?php endif; ?>
</head>
<body>
<nav class="navbar navbar-expand-lg navbar-dark bg-brand sticky-top shadow-sm">
  <div class="container-fluid">
    <a class="navbar-brand fw-bold" href="<?= url('') ?>">☀ <?= e(Settings::siteName()) ?></a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#nav" aria-label="منو"><span class="navbar-toggler-icon"></span></button>
    <div class="collapse navbar-collapse" id="nav">
      <ul class="navbar-nav me-auto mb-2 mb-lg-0">
        <li class="nav-item"><a class="nav-link<?= $active('/') ?>" href="<?= url('') ?>">داشبورد</a></li>
        <li class="nav-item"><a class="nav-link<?= $active('/projects') ?>" href="<?= url('projects') ?>">نیروگاه‌ها</a></li>
        <li class="nav-item"><a class="nav-link<?= $active('/visit-calendar') ?>" href="<?= url('visit-calendar') ?>">تقویم بازدید</a></li>
        <?php if (Auth::is('admin', 'controller')): ?>
        <li class="nav-item"><a class="nav-link<?= $active('/review') ?>" href="<?= url('review') ?>">صف بررسی</a></li>
        <?php endif; ?>
        <?php if (Auth::is('admin', 'controller', 'employer')): ?>
        <li class="nav-item dropdown"><a class="nav-link dropdown-toggle<?= $active('/visits') . $active('/visit-plans') . $active('/quarantine') ?>" href="#" data-bs-toggle="dropdown">بازدیدها</a>
          <ul class="dropdown-menu"><li><a class="dropdown-item" href="<?= url('visits') ?>">بازدیدهای میدانی</a></li><li><a class="dropdown-item" href="<?= url('visit-plans') ?>">برنامه بازدید ماهانه</a></li>
          <?php if (Auth::is('admin', 'controller')): ?><li><a class="dropdown-item" href="<?= url('quarantine') ?>">قرنطینه</a></li><?php endif; ?></ul></li>
        <li class="nav-item"><a class="nav-link<?= $active('/schedules') ?>" href="<?= url('schedules') ?>">برنامه‌های زمانی</a></li>
        <li class="nav-item"><a class="nav-link<?= $active('/progress') ?>" href="<?= url('progress') ?>">گزارش‌های پیشرفت<?php $prq = (int)App\Core\DB::value('SELECT COUNT(*) FROM progress_reports WHERE status = "submitted"'); echo $prq ? ' <span class="badge bg-warning text-dark">' . fa_digits($prq) . '</span>' : ''; ?></a></li>
        <li class="nav-item"><a class="nav-link<?= $active('/warnings') ?>" href="<?= url('warnings') ?>">هشدارها</a></li>
        <?php endif; ?>
        <li class="nav-item"><a class="nav-link<?= $active('/reports') ?>" href="<?= url('reports') ?>">گزارش‌ها</a></li>
        <?php if (Auth::is('inspector', 'admin')): ?>
        <li class="nav-item"><a class="nav-link<?= $active('/inspect') ?>" href="<?= url('inspect') ?>">اپ بازرس</a></li>
        <?php endif; ?>
        <li class="nav-item dropdown"><a class="nav-link dropdown-toggle<?= $active('/wbs') . $active('/log') . $active('/users') . $active('/settings') . $active('/backups') ?>" href="#" data-bs-toggle="dropdown">بیشتر</a>
          <ul class="dropdown-menu">
            <li><a class="dropdown-item" href="<?= url('wbs') ?>">WBS قرارداد</a></li>
            <?php if (Auth::is('admin', 'controller')): ?><li><a class="dropdown-item" href="<?= url('reports/templates') ?>">قالب‌های گزارش</a></li><li><a class="dropdown-item" href="<?= url('minutes/templates') ?>">قالب صورتجلسه بازدید</a></li><li><a class="dropdown-item" href="<?= url('log') ?>">گزارش فعالیت‌ها</a></li><?php endif; ?>
            <?php if (Auth::is('admin')): ?><li><hr class="dropdown-divider"></li><li><a class="dropdown-item" href="<?= url('users') ?>">کاربران</a></li><li><a class="dropdown-item" href="<?= url('bot-members') ?>">اعضای ربات</a></li><li><a class="dropdown-item" href="<?= url('settings') ?>">تنظیمات</a></li><li><a class="dropdown-item" href="<?= url('backups') ?>">پشتیبان‌گیری</a></li><li><a class="dropdown-item" href="<?= url('updates') ?>">بروزرسانی<?= App\Services\Updater::latest() ? ' <span class="badge bg-warning text-dark">جدید</span>' : '' ?></a></li><?php endif; ?>
          </ul></li>
      </ul>
      <?php if ($u): ?>
      <div class="dropdown">
        <button class="btn btn-sm btn-outline-light dropdown-toggle" data-bs-toggle="dropdown"><?= e($u['full_name']) ?> <span class="opacity-75 small">(<?= e(Auth::ROLES[$u['role']]) ?>)</span></button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><a class="dropdown-item" href="<?= url('profile') ?>">حساب کاربری</a></li>
          <li><hr class="dropdown-divider"></li>
          <li><form method="post" action="<?= url('logout') ?>"><?= Csrf::field() ?><button class="dropdown-item text-danger">خروج</button></form></li>
        </ul>
      </div>
      <?php endif; ?>
    </div>
  </div>
</nav>
<main class="container-fluid py-3 px-lg-4">
  <?php foreach (take_flashes() as [$type, $msg]): ?>
    <div class="alert alert-<?= e($type) ?> alert-dismissible fade show"><?= e($msg) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
  <?php endforeach; ?>
  <?php if (Auth::is('admin') && ($nv = App\Services\Updater::latest()) && !str_starts_with($path, '/updates')): ?>
    <div class="alert alert-warning py-2 small">نسخه <?= fa_digits($nv['version']) ?> سامانه منتشر شده است. <a href="<?= url('updates') ?>">بررسی و نصب</a></div>
  <?php endif; ?>
  <?= $content ?>
</main>
<footer class="text-center text-muted small py-3 border-top bg-white">
  <?= e(Settings::get('org_name') ?: 'مشاور کنترل پروژه') ?> · کارفرما: <?= e(Settings::get('employer_name') ?: 'شرکت برق منطقه‌ای یزد') ?>
  <br>طراحی و توسعه: یعقوب طیبی · نسخه <?= fa_digits(APP_VERSION) ?>
</footer>
<script src="<?= asset('vendor/bootstrap/bootstrap.bundle.min.js') ?>"></script>
<?php if (!empty($withMap)): ?>
<script src="<?= asset('vendor/leaflet/leaflet.js') ?>"></script>
<script src="<?= asset('vendor/leaflet-draw/leaflet.draw.js') ?>"></script>
<script>window.APP_MAP = <?= json_encode(['tiles' => Settings::get('map_tile_url') ?: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', 'center' => array_map('floatval', explode(',', Settings::get('map_center') ?: '31.9,54.35'))]) ?>;</script>
<?php endif; ?>
<?php if (!empty($withChart)): ?><script src="<?= asset('vendor/chartjs/chart.umd.min.js') ?>"></script><?php endif; ?>
<script src="<?= asset('js/app.js') ?>"></script>
<?= $scripts ?? '' ?>
</body>
</html>
