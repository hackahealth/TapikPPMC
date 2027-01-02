<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '2.3.10');

spl_autoload_register(function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $file = APP_ROOT . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require APP_ROOT . '/app/Core/functions.php';

$configFile = APP_ROOT . '/config/config.php';
if (!is_file($configFile) || !is_file(APP_ROOT . '/config/installed.lock')) {
    if (PHP_SAPI !== 'cli') {
        $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        header('Location: ' . $base . '/install/');
        exit;
    }
    fwrite(STDERR, "Not installed.\n");
    exit(1);
}

App\Core\Config::load(require $configFile);
date_default_timezone_set(App\Core\Config::get('app.timezone', 'Asia/Tehran'));

if (App\Core\Config::get('app.debug')) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}
ini_set('log_errors', '1');
ini_set('error_log', APP_ROOT . '/storage/logs/php-error.log');

if (PHP_SAPI !== 'cli' && is_file(APP_ROOT . '/storage/tmp/maintenance.flag') && filemtime(APP_ROOT . '/storage/tmp/maintenance.flag') > time() - 900) {
    http_response_code(503);
    header('Retry-After: 30');
    header('Content-Type: text/html; charset=utf-8');
    exit('<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><body style="font-family:Tahoma;text-align:center;padding:4rem">سامانه در حال بروزرسانی است؛ چند لحظه دیگر صفحه را بارگذاری کنید.</body></html>');
}

if (!App\Core\Migrator::upToDate()) {
    App\Core\Migrator::migrate();
}
