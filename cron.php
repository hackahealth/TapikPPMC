<?php
/**
 * کارهای زمان‌بندی‌شده — هر ۱۵ دقیقه از کرون DirectAdmin اجرا شود.
 * طراحی و توسعه: یعقوب طیبی
 */
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

use App\Core\AuditLog;
use App\Core\Config;
use App\Core\DB;
use App\Core\Settings;

if (PHP_SAPI !== 'cli') {
    $t = (string)($_GET['token'] ?? '');
    if (!hash_equals((string)Config::get('cron.token'), $t)) {
        http_response_code(403);
        exit('forbidden');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

$lockFile = APP_ROOT . '/storage/tmp/cron.lock';
$fh = fopen($lockFile, 'c');
if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) {
    exit("already running\n");
}

$out = [];

// 1) cleanup
$out[] = 'login_attempts purged: ' . DB::run('DELETE FROM login_attempts WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 30 * 86400)])->rowCount();
$out[] = 'otp purged: ' . DB::run('DELETE FROM otp_codes WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 7 * 86400)])->rowCount();
$n = 0;
foreach (glob(APP_ROOT . '/storage/tmp/import_*.json') ?: [] as $f) {
    if (filemtime($f) < time() - 86400) {
        @unlink($f);
        $n++;
    }
}
$out[] = "tmp files removed: $n";

// 2) daily anchor of the activity-log hash chain
$today = date('Y-m-d');
if (Settings::get('chain_anchor_date') !== $today) {
    $v = AuditLog::verify();
    AuditLog::write('chain.anchor', 'system', null, ['date' => $today, 'ok' => $v['ok'], 'count' => $v['count'], 'hash' => $v['last_hash']]);
    Settings::set('chain_anchor_date', $today);
    $out[] = 'chain anchor: ' . ($v['ok'] ? 'ok' : 'BROKEN at ' . $v['broken_at']);
}

@set_time_limit(0);
$run = function (string $label, callable $fn) use (&$out) {
    try {
        $r = $fn();
        $out[] = $label . ': ' . (is_array($r) ? json_encode($r, JSON_UNESCAPED_UNICODE) : (string)$r);
    } catch (Throwable $e) {
        $out[] = $label . ' ERROR: ' . $e->getMessage();
        error_log("cron $label: " . $e);
    }
};

// 3) nightly: progress snapshot, forecast and early warnings (after 01:00 local time, once a day)
if ((int)date('G') >= 1 && Settings::get('nightly_date') !== $today) {
    Settings::set('nightly_date', $today);
    $run('nightly', function () {
        $n = 0;
        foreach (DB::all('SELECT * FROM projects WHERE monitoring_paused=0') as $p) {
            App\Services\ProgressService::recalcProject((int)$p['id']);
            App\Services\ProgressService::snapshot((int)$p['id']);
            App\Services\ForecastService::compute($p);
            $n++;
        }
        $red = App\Services\WarningService::run();
        return ['projects' => $n, 'new_red_warnings' => count($red)];
    });
}

// 4) visit plans: mark missed, draft next month on day 20
$run('visit plans', fn() => App\Services\VisitPlanService::cron());

$run('visit reminders', fn() => App\Services\VisitCalendar::remind());

// 5) monthly satellite images (a few plants per run to stay within limits)
if (App\Services\SatelliteService::configured()) {
    $run('satellite', fn() => App\Services\SatelliteService::cron(3));
}

// 6) daily off-site backup
$run('backup', fn() => App\Services\BackupService::cron() ?? 'skipped');

// 7) daily check for a new release on GitHub (notify only; install needs admin approval)
$run('update check', fn() => App\Services\Updater::cron() ?? 'skipped');

// 8) voice reports of inspectors → draft written visit report (Gemini), a few per run
if (App\Services\AudioReport::autoEnabled()) {
    $run('audio reports', function () {
        $n = 0;
        foreach (DB::all('SELECT id FROM visit_media WHERE type = "audio" AND visit_id IS NOT NULL AND ai_status IS NULL AND stored_path IS NOT NULL AND created_at > ? ORDER BY id LIMIT 4',
                         [gmdate('Y-m-d H:i:s', time() - 3 * 86400)]) as $m) {
            try { App\Services\AudioReport::process((int)$m['id']); $n++; } catch (Throwable $e) { error_log('audio report ' . $m['id'] . ': ' . $e->getMessage()); }
        }
        return $n;
    });
}

Settings::set('cron_last_run', now_utc());
echo implode("\n", $out), "\n";
flock($fh, LOCK_UN);
