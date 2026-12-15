<?php
/**
 * نصب‌کننده تحت وب — تاپیک — سامانه پایش و کنترل پیشرفت پروژه
 * طراحی و توسعه: یعقوب طیبی
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '2.0.0');
spl_autoload_register(function (string $class): void {
    if (strncmp($class, 'App\\', 4) === 0) {
        $f = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
        if (is_file($f)) require $f;
    }
});
require APP_ROOT . '/app/Core/functions.php';

use App\Core\AuditLog;
use App\Core\Config;
use App\Core\DB;
use App\Core\Settings;
use App\Services\Seeder;

ini_set('display_errors', '0');
set_time_limit(300);
session_name('PAYESHINSTALL');
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

$lock = APP_ROOT . '/config/installed.lock';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
$basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/install/index.php', 2)), '/');
if ($basePath === '.' || $basePath === '/') $basePath = '';
$detectedUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $basePath;
Config::load(['app' => ['base_path' => $basePath]]);

function h(mixed $v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

// ---------- requirement checks ----------
function requirements(): array
{
    $r = [];
    $r[] = ['نسخه PHP (حداقل 8.1)', PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>='), true];
    foreach (['pdo_mysql' => true, 'mbstring' => true, 'json' => true, 'zip' => true, 'curl' => true, 'openssl' => true,
              'fileinfo' => true, 'simplexml' => true, 'gd' => false, 'intl' => false, 'exif' => false] as $ext => $req) {
        $r[] = ["افزونه $ext", extension_loaded($ext) ? 'فعال' : 'غیرفعال', extension_loaded($ext), $req];
    }
    foreach (['config', 'storage', 'storage/uploads', 'storage/logs', 'storage/tmp', 'storage/sessions'] as $d) {
        $p = APP_ROOT . '/' . $d;
        if (!is_dir($p)) @mkdir($p, 0755, true);
        $r[] = ["قابل نوشتن بودن پوشه $d", is_writable($p) ? 'بله' : 'خیر', is_writable($p), true];
    }
    $r[] = ['حداکثر حجم آپلود (upload_max_filesize)', ini_get('upload_max_filesize'), true, false];
    $r[] = ['post_max_size', ini_get('post_max_size'), true, false];
    $r[] = ['memory_limit', ini_get('memory_limit'), true, false];
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    $canExec = function_exists('exec') && !in_array('exec', $disabled, true);
    $ff = '';
    if ($canExec) {
        @exec('ffmpeg -version 2>&1', $out, $code);
        $ff = $code === 0 ? strtok($out[0] ?? 'ffmpeg', "\n") : '';
    }
    $r[] = ['ffmpeg (درج تاریخ و UTM روی ویدیو در سرور)', $ff ?: ($canExec ? 'نصب نیست — درج روی ویدیو در مرورگر بازرس انجام می‌شود' : 'exec غیرفعال — درج در مرورگر بازرس'), (bool)$ff, false];
    return $r;
}

function connectivity(): array
{
    if (!function_exists('curl_multi_init')) return [];
    $hosts = [
        'tapi.bale.ai' => 'ربات بله',
        'api.telegram.org' => 'ربات تلگرام (در صورت مسدود بودن، از Cloudflare Worker عبور می‌کند)',
        'www.googleapis.com' => 'گوگل درایو برای پشتیبان (در صورت مسدود بودن، از Worker)',
        'dataspace.copernicus.eu' => 'تصاویر ماهواره‌ای Sentinel',
        'workers.dev' => 'Cloudflare Workers (MCP و API هوش مصنوعی)',
        'api.kavenegar.com' => 'پنل پیامک (نمونه)',
    ];
    $mh = curl_multi_init();
    $chs = [];
    foreach ($hosts as $host => $label) {
        $ch = curl_init("https://$host/");
        curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_RETURNTRANSFER => true]);
        curl_multi_add_handle($mh, $ch);
        $chs[$host] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1);
    } while ($running && $st === CURLM_OK);
    $res = [];
    foreach ($chs as $host => $ch) {
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $res[] = [$hosts[$host], $host, $code > 0, $code > 0 ? "HTTP $code" : (curl_error($ch) ?: 'بدون پاسخ')];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $res;
}


function write_config(array $c): bool
{
    $php = "<?php\n// ساخته‌شده توسط نصب‌کننده در " . date('Y-m-d H:i') . "\nreturn " . var_export($c, true) . ";\n";
    return file_put_contents(APP_ROOT . '/config/config.php', $php, LOCK_EX) !== false;
}

$errors = [];
$done = null;
$installed = is_file($lock);

if (!$installed && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $errors[] = 'نشست منقضی شده است؛ صفحه را دوباره بارگذاری کنید.';
    }
    $in = fn(string $k, string $d = '') => trim((string)($_POST[$k] ?? $d));
    $db = ['host' => $in('db_host', 'localhost'), 'port' => (int)$in('db_port', '3306'), 'name' => $in('db_name'),
           'user' => $in('db_user'), 'pass' => (string)($_POST['db_pass'] ?? ''), 'charset' => 'utf8mb4'];
    $adminUser = strtolower($in('admin_user'));
    $adminPass = (string)($_POST['admin_pass'] ?? '');
    $adminName = $in('admin_name');
    $adminMobile = normalize_mobile($in('admin_mobile'));
    $siteUrl = rtrim($in('site_url', $detectedUrl), '/');
    $siteName = $in('site_name', 'تاپیک — سامانه پایش و کنترل پیشرفت پروژه');

    if ($db['name'] === '' || $db['user'] === '') $errors[] = 'نام پایگاه داده و نام کاربری پایگاه داده الزامی است.';
    if (!preg_match('/^[a-z0-9._\-]{3,60}$/', $adminUser)) $errors[] = 'نام کاربری مدیر: حداقل ۳ حرف لاتین یا عدد.';
    if (strlen($adminPass) < 8) $errors[] = 'رمز مدیر حداقل ۸ کاراکتر.';
    if ($adminPass !== (string)($_POST['admin_pass2'] ?? '')) $errors[] = 'تکرار رمز مدیر یکسان نیست.';
    if (mb_strlen($adminName) < 3) $errors[] = 'نام مدیر را وارد کنید.';
    if (!filter_var($siteUrl, FILTER_VALIDATE_URL)) $errors[] = 'آدرس سایت معتبر نیست.';
    foreach (requirements() as [$label, , $ok, $req]) {
        if ($req && !$ok) $errors[] = 'پیش‌نیاز برقرار نیست: ' . $label;
    }

    if (!$errors) {
        try {
            $pdo = DB::connect($db);
            $ver = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
            DB::setPdo($pdo);
            if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'")->fetchColumn()
                && (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0 && empty($_POST['reuse_db'])) {
                throw new RuntimeException('این پایگاه داده قبلاً داده دارد. برای استفاده مجدد گزینه «پایگاه داده موجود را نگه دار» را بزنید یا پایگاه داده خالی بدهید.');
            }
            App\Core\Migrator::runSchema($pdo);
            $seed = Seeder::all();
            $wbsN = $seed['wbs'];
            $plants = [0, 0];
            $pf = $_FILES['plants_file'] ?? null;
            if ($pf && $pf['error'] === UPLOAD_ERR_OK) {
                $plants = Seeder::plants($pf['tmp_name'], (string)$pf['name']);
            }
            $exists = DB::value('SELECT id FROM users WHERE username = ?', [$adminUser]);
            if ($exists) {
                DB::update('users', ['password_hash' => password_hash($adminPass, PASSWORD_DEFAULT), 'role' => 'admin', 'is_active' => 1, 'full_name' => $adminName, 'mobile' => $adminMobile ?: null], 'id = ?', [$exists]);
                $adminId = (int)$exists;
            } else {
                $adminId = DB::insert('users', ['username' => $adminUser, 'full_name' => $adminName, 'mobile' => $adminMobile ?: null,
                    'role' => 'admin', 'password_hash' => password_hash($adminPass, PASSWORD_DEFAULT), 'created_at' => now_utc()]);
            }
            foreach (['site_name' => $siteName, 'employer_name' => 'شرکت برق منطقه‌ای یزد', 'org_name' => $in('org_name'),
                      'map_center' => '31.9,54.35', 'map_tile_url' => ''] as $k => $v) {
                if (Settings::get($k) === null) Settings::set($k, $v);
            }
            Settings::set('schema_version', APP_VERSION);
            if (Settings::get('bot_secret') === null) Settings::set('bot_secret', bin2hex(random_bytes(16)));
            $u = parse_url($siteUrl);
            $config = [
                'db' => $db,
                'app' => ['name' => $siteName, 'url' => $siteUrl, 'base_path' => rtrim($u['path'] ?? '', '/'),
                          'key' => bin2hex(random_bytes(32)), 'timezone' => 'Asia/Tehran', 'debug' => false],
                'cron' => ['token' => bin2hex(random_bytes(16))],
            ];
            if (!write_config($config)) throw new RuntimeException('نوشتن config/config.php ممکن نشد. دسترسی پوشه config را ۷۵۵ کنید.');
            file_put_contents($lock, date('c') . "\n");
            AuditLog::write('install', 'system', null, ['version' => APP_VERSION, 'db' => $ver, 'wbs' => $wbsN, 'plants_created' => $plants[0]], $adminId);
            $done = ['url' => $siteUrl, 'plants' => $plants, 'wbs' => $wbsN, 'cron_token' => $config['cron']['token'], 'db' => $ver];
            $_SESSION = [];
        } catch (Throwable $e) {
            $errors[] = 'خطا: ' . $e->getMessage();
        }
    }
}

$reqs = $installed || $done ? [] : requirements();
$conn = $installed || $done || ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? [] : connectivity();
$reqFail = array_filter($reqs, fn($r) => $r[3] && !$r[2]);
$cronPath = APP_ROOT . '/cron.php';
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>نصب تاپیک</title>
<link rel="stylesheet" href="../assets/vendor/bootstrap/bootstrap.rtl.min.css">
<link rel="stylesheet" href="../assets/css/app.css">
</head>
<body class="guest-bg">
<div class="container py-4" style="max-width:920px">
<div class="card shadow-lg"><div class="card-body p-4">
  <h1 class="h4 fw-bold mb-1">☀ نصب تاپیک — سامانه پایش و کنترل پیشرفت پروژه</h1>
  <p class="text-muted small">نسخه <?= APP_VERSION ?> · طراحی و توسعه: یعقوب طیبی</p>

<?php if ($installed && !$done): ?>
  <div class="alert alert-warning">سامانه قبلاً نصب شده است. برای نصب مجدد، فایل <code>config/installed.lock</code> را از File Manager حذف کنید.</div>
  <a class="btn btn-primary" href="../">ورود به سامانه</a>
<?php elseif ($done): ?>
  <div class="alert alert-success">
    <b>نصب با موفقیت انجام شد.</b><br>
    پایگاه داده: <?= h($done['db']) ?> · بندهای WBS: <?= (int)$done['wbs'] ?> · نیروگاه‌های بارگذاری‌شده: <?= (int)$done['plants'][0] ?> جدید<?= $done['plants'][1] ? '، ' . (int)$done['plants'][1] . ' به‌روزرسانی' : '' ?>
  </div>
  <h2 class="h6 fw-bold mt-4">۱. کرون‌جاب (DirectAdmin ← Advanced Features ← Cron Jobs)</h2>
  <p class="small mb-1">زمان‌بندی: هر ۱۵ دقیقه (<code dir="ltr">*/15 * * * *</code>) با این دستور:</p>
  <pre class="bg-light p-2 small" dir="ltr">/usr/local/bin/php <?= h($cronPath) ?> &gt;/dev/null 2&gt;&amp;1</pre>
  <p class="small mb-1">اگر اجرای php در کرون مجاز نبود، این دستور جایگزین:</p>
  <pre class="bg-light p-2 small" dir="ltr">wget -q -O /dev/null "<?= h($done['url']) ?>/cron.php?token=<?= h($done['cron_token']) ?>"</pre>
  <h2 class="h6 fw-bold mt-4">۲. امنیت</h2>
  <ul class="small">
    <li>پوشه <code>install</code> را پس از نصب از File Manager حذف کنید (نصب‌کننده به دلیل وجود فایل قفل دیگر اجرا نمی‌شود، ولی حذف آن امن‌تر است).</li>
    <li>در DirectAdmin گواهی SSL (Let's Encrypt) را برای دامنه فعال و «Force SSL» را روشن کنید.</li>
  </ul>
  <a class="btn btn-primary btn-lg" href="<?= h($done['url']) ?>/login">ورود به سامانه</a>
<?php else: ?>
  <?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er): ?><li><?= h($er) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

  <?php if ($reqs): ?>
  <h2 class="h6 fw-bold">بررسی پیش‌نیازهای هاست</h2>
  <table class="table table-sm small">
    <?php foreach ($reqs as [$label, $val, $ok, $req]): ?>
      <tr class="<?= $ok ? '' : ($req ? 'table-danger' : 'table-warning') ?>"><td><?= h($label) ?></td><td dir="ltr" class="text-end"><?= h($val) ?></td>
        <td class="text-nowrap"><?= $ok ? '✅' : ($req ? '❌ الزامی' : '⚠️ اختیاری') ?></td></tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
  <?php if ($conn): ?>
  <h2 class="h6 fw-bold">دسترسی هاست به سرویس‌های بیرونی</h2>
  <table class="table table-sm small">
    <?php foreach ($conn as [$label, $host, $ok, $msg]): ?>
      <tr class="<?= $ok ? '' : 'table-warning' ?>"><td><?= h($label) ?></td><td dir="ltr"><?= h($host) ?></td><td dir="ltr"><?= h($msg) ?></td><td><?= $ok ? '✅' : '⚠️' ?></td></tr>
    <?php endforeach; ?>
  </table>
  <p class="small text-muted">موارد ⚠️ مانع نصب نیستند؛ سرویس‌های مسدود از مسیر Cloudflare Worker فراخوانی می‌شوند.</p>
  <?php endif; ?>

  <?php if ($reqFail): ?>
    <div class="alert alert-danger">پیش‌نیازهای الزامی برقرار نیست. از DirectAdmin ← Select PHP Version (یا PHP Settings) نسخه PHP 8.1 به بالا و افزونه‌های قرمز را فعال کنید و صفحه را دوباره بارگذاری کنید.</div>
  <?php endif; ?>

  <form method="post" autocomplete="off" class="mt-3" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
    <h2 class="h6 fw-bold">پایگاه داده MySQL <small class="text-muted fw-normal">(DirectAdmin ← MySQL Management ← Create new Database)</small></h2>
    <div class="row g-2 mb-3">
      <div class="col-md-4"><label class="form-label">میزبان</label><input name="db_host" class="form-control" dir="ltr" value="<?= h($_POST['db_host'] ?? 'localhost') ?>"></div>
      <div class="col-md-2"><label class="form-label">پورت</label><input name="db_port" class="form-control" dir="ltr" value="<?= h($_POST['db_port'] ?? '3306') ?>"></div>
      <div class="col-md-6"><label class="form-label">نام پایگاه داده</label><input name="db_name" class="form-control" dir="ltr" value="<?= h($_POST['db_name'] ?? '') ?>" placeholder="user_ppmc" required></div>
      <div class="col-md-6"><label class="form-label">نام کاربری پایگاه داده</label><input name="db_user" class="form-control" dir="ltr" value="<?= h($_POST['db_user'] ?? '') ?>" required></div>
      <div class="col-md-6"><label class="form-label">رمز پایگاه داده</label><input name="db_pass" type="password" class="form-control" dir="ltr"></div>
      <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="reuse_db" value="1" id="reuse"><label class="form-check-label small" for="reuse">پایگاه داده موجود را نگه دار (فقط جدول‌های جدید ساخته و داده‌ها حفظ می‌شود)</label></div></div>
    </div>
    <h2 class="h6 fw-bold">سایت</h2>
    <div class="row g-2 mb-3">
      <div class="col-md-6"><label class="form-label">آدرس کامل سایت</label><input name="site_url" class="form-control" dir="ltr" value="<?= h($_POST['site_url'] ?? $detectedUrl) ?>"></div>
      <div class="col-md-6"><label class="form-label">نام سامانه</label><input name="site_name" class="form-control" value="<?= h($_POST['site_name'] ?? 'تاپیک — سامانه پایش و کنترل پیشرفت پروژه') ?>"></div>
      <div class="col-md-6"><label class="form-label">نام مشاور (شرکت شما)</label><input name="org_name" class="form-control" value="<?= h($_POST['org_name'] ?? '') ?>"></div>
      <div class="col-md-6"><label class="form-label">فهرست نیروگاه‌ها (اختیاری، CSV یا XLSX)</label><input type="file" name="plants_file" class="form-control" accept=".csv,.xlsx"><div class="form-text">همان قالب «ورود از اکسل» صفحه نیروگاه‌ها. بعداً هم از پنل قابل بارگذاری است.</div></div>
    </div>
    <h2 class="h6 fw-bold">حساب مدیر سامانه</h2>
    <div class="row g-2 mb-4">
      <div class="col-md-6"><label class="form-label">نام و نام خانوادگی</label><input name="admin_name" class="form-control" value="<?= h($_POST['admin_name'] ?? 'یعقوب طیبی') ?>" required></div>
      <div class="col-md-6"><label class="form-label">موبایل</label><input name="admin_mobile" class="form-control" dir="ltr" value="<?= h($_POST['admin_mobile'] ?? '') ?>" placeholder="09xxxxxxxxx"></div>
      <div class="col-md-4"><label class="form-label">نام کاربری</label><input name="admin_user" class="form-control" dir="ltr" value="<?= h($_POST['admin_user'] ?? 'admin') ?>" required></div>
      <div class="col-md-4"><label class="form-label">رمز عبور (حداقل ۸)</label><input name="admin_pass" type="password" class="form-control" dir="ltr" required autocomplete="new-password"></div>
      <div class="col-md-4"><label class="form-label">تکرار رمز</label><input name="admin_pass2" type="password" class="form-control" dir="ltr" required autocomplete="new-password"></div>
    </div>
    <button class="btn btn-primary btn-lg" <?= $reqFail ? 'disabled' : '' ?>>نصب</button>
  </form>
<?php endif; ?>
</div></div>
</div>
</body>
</html>
