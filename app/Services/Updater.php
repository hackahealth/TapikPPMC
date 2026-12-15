<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Settings;

/**
 * Update from GitHub Releases — checked automatically, applied only after an admin approves.
 *
 * A release must carry the asset TapikPPMC-{version}.zip (built by .github/workflows/release.yml)
 * and optionally TapikPPMC-{version}.zip.sha256. Before applying: full backup (DB + uploads) and a zip of the
 * current code. config/config.php, config/installed.lock and storage/ are never touched. The database is
 * migrated on the next request (Migrator runs when APP_VERSION changes).
 */
final class Updater
{
    public const DEFAULT_REPO = 'hackahealth/TapikPPMC';

    /** Paths (relative to APP_ROOT) that an update never overwrites. */
    private const PROTECTED = ['config/config.php', 'config/installed.lock', 'storage/', '.git/', '.user.ini', 'php.ini'];

    public static function repo(): string
    {
        $r = trim((string)Settings::get('update_repo'));
        return preg_match('~^[\w.-]+/[\w.-]+$~', $r) ? $r : self::DEFAULT_REPO;
    }

    public static function latest(): ?array
    {
        $l = Settings::json('update_latest');
        return $l && version_compare($l['version'] ?? '0', APP_VERSION, '>') ? $l : null;
    }

    private static function url(string $url): string
    {
        return Relay::url($url, 'update_via_worker');
    }

    private static function http(string $url, ?string $saveTo = null, int $timeout = 30): string
    {
        $ch = curl_init(self::url($url));
        $fh = null;
        $opts = [CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['User-Agent: tapikppmc-updater', 'Accept: application/vnd.github+json'], CURLOPT_FAILONERROR => true];
        if ($saveTo) {
            $fh = fopen($saveTo, 'wb');
            $opts[CURLOPT_FILE] = $fh;
            $opts[CURLOPT_HTTPHEADER] = ['User-Agent: tapikppmc-updater', 'Accept: application/octet-stream'];
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($fh) fclose($fh);
        if ($res === false) {
            if ($saveTo) @unlink($saveTo);
            throw new \RuntimeException('اتصال به گیت‌هاب برقرار نشد: ' . $err . ' (در صورت مسدود بودن، گزینه «از طریق Worker» را فعال کنید)');
        }
        return $saveTo ? '' : (string)$res;
    }

    /** Ask GitHub for the newest stable release. Stores it in settings and returns it if newer than this version. */
    public static function check(): ?array
    {
        $list = json_decode(self::http('https://api.github.com/repos/' . self::repo() . '/releases?per_page=15'), true);
        if (!is_array($list) || isset($list['message'])) {
            throw new \RuntimeException('پاسخ گیت‌هاب: ' . ($list['message'] ?? 'قابل خواندن نیست') . ' (مخزن باید عمومی باشد).');
        }
        $best = null;
        foreach ($list as $r) {
            if (!empty($r['draft']) || !empty($r['prerelease'])) continue;
            $ver = ltrim((string)($r['tag_name'] ?? ''), 'vV');
            if (!preg_match('/^\d+\.\d+\.\d+$/', $ver)) continue;
            $zip = $sha = null;
            foreach ($r['assets'] ?? [] as $a) {
                if ($a['name'] === "TapikPPMC-$ver.zip") $zip = $a['browser_download_url'];
                if ($a['name'] === "TapikPPMC-$ver.zip.sha256") $sha = $a['browser_download_url'];
            }
            if (!$zip) continue;
            if (!$best || version_compare($ver, $best['version'], '>')) {
                $best = ['version' => $ver, 'tag' => $r['tag_name'], 'name' => (string)($r['name'] ?: $r['tag_name']), 'notes' => mb_substr((string)($r['body'] ?? ''), 0, 20000),
                    'published_at' => (string)($r['published_at'] ?? ''), 'html_url' => (string)($r['html_url'] ?? ''), 'zip_url' => $zip, 'sha_url' => $sha];
            }
        }
        Settings::set('update_checked_at', now_utc());
        Settings::set('update_check_error', null);
        $prev = Settings::json('update_latest');
        Settings::set('update_latest', $best ? json_encode($best, JSON_UNESCAPED_UNICODE) : null);
        $new = $best && version_compare($best['version'], APP_VERSION, '>') ? $best : null;
        if ($new && ($prev['version'] ?? '') !== $new['version']) {
            Notify::role(['admin'], 'نسخه جدید ' . $new['version'] . ' سامانه منتشر شده است. برای بررسی و نصب به صفحه «بروزرسانی» بروید.', false);
        }
        return $new;
    }

    /** Daily automatic check from cron.php (only checks, never installs). */
    public static function cron(): ?string
    {
        if (Settings::get('update_auto_check', '1') !== '1') return null;
        $last = (string)Settings::get('update_checked_at');
        if ($last && strtotime($last . ' UTC') > time() - 86400) return null;
        try {
            $n = self::check();
            return $n ? 'new version ' . $n['version'] : 'up to date';
        } catch (\Throwable $e) {
            Settings::set('update_checked_at', now_utc());
            Settings::set('update_check_error', $e->getMessage());
            return 'error: ' . $e->getMessage();
        }
    }

    private static function isProtected(string $rel): bool
    {
        foreach (self::PROTECTED as $p) {
            if ($rel === rtrim($p, '/') || (str_ends_with($p, '/') && str_starts_with($rel, $p))) return true;
        }
        return false;
    }

    /** Validate a release zip and return [entries, version]. */
    public static function inspectZip(string $zipPath): array
    {
        $z = new \ZipArchive();
        if ($z->open($zipPath) !== true) throw new \RuntimeException('فایل بسته بروزرسانی معتبر نیست.');
        $entries = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = (string)$z->getNameIndex($i);
            if ($n === '' || str_contains($n, '\\') || str_starts_with($n, '/') || preg_match('~(^|/)\.\.(/|$)~', $n) || str_contains($n, ':')) {
                $z->close();
                throw new \RuntimeException('مسیر غیرمجاز در بسته: ' . $n);
            }
            $entries[] = $n;
        }
        $boot = $z->getFromName('app/bootstrap.php');
        $z->close();
        if (!$boot || !preg_match("/APP_VERSION', '([^']+)'/", $boot, $m)) throw new \RuntimeException('بسته، نسخه سامانه پایش نیست (app/bootstrap.php پیدا نشد).');
        return [$entries, $m[1]];
    }

    /** Zip the current code (everything except storage/ and .git) for rollback. */
    public static function backupCode(): string
    {
        $dir = APP_ROOT . '/storage/backups';
        if (!is_dir($dir)) mkdir($dir, 0750, true);
        $path = $dir . '/code-' . APP_VERSION . '-' . date('Ymd-His') . '.zip';
        $z = new \ZipArchive();
        if ($z->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('ساخت پشتیبان کد ممکن نشد.');
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APP_ROOT, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(APP_ROOT) + 1));
            if (!$f->isFile() || str_starts_with($rel, 'storage/') || str_starts_with($rel, '.git/')) continue;
            $z->addFile($f->getPathname(), $rel);
        }
        if (!$z->close()) throw new \RuntimeException('بستن فایل پشتیبان کد ناموفق بود.');
        return $path;
    }

    /** Copy the zip's files over APP_ROOT, skipping protected paths. Returns number of files written. */
    public static function extractOver(string $zipPath, array $entries): int
    {
        $z = new \ZipArchive();
        if ($z->open($zipPath) !== true) throw new \RuntimeException('باز کردن بسته ممکن نشد.');
        $n = 0;
        foreach ($entries as $e) {
            if (str_ends_with($e, '/') || self::isProtected($e)) continue;
            $dest = APP_ROOT . '/' . $e;
            if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0755, true)) throw new \RuntimeException('ساخت پوشه ممکن نشد: ' . dirname($e));
            $data = $z->getFromName($e);
            if ($data === false) throw new \RuntimeException('خواندن فایل از بسته ناموفق: ' . $e);
            $tmp = $dest . '.upd-' . getmypid();
            if (file_put_contents($tmp, $data) === false || !rename($tmp, $dest)) {
                @unlink($tmp);
                throw new \RuntimeException('نوشتن فایل ممکن نشد (دسترسی پوشه‌ها را بررسی کنید): ' . $e);
            }
            $n++;
        }
        $z->close();
        if (function_exists('opcache_reset')) @opcache_reset();
        return $n;
    }

    /** Download, verify, back up and install the approved release. */
    public static function apply(string $version, int $userId): array
    {
        $rel = Settings::json('update_latest');
        if (($rel['version'] ?? '') !== $version || !version_compare($version, APP_VERSION, '>')) {
            throw new \RuntimeException('این نسخه برای نصب در دسترس نیست؛ ابتدا «بررسی نسخه جدید» را بزنید.');
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        $lock = fopen(APP_ROOT . '/storage/tmp/update.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new \RuntimeException('بروزرسانی دیگری در حال اجراست.');
        $zip = APP_ROOT . '/storage/tmp/update-' . $version . '.zip';
        try {
            self::http($rel['zip_url'], $zip, 600);
            $sha = hash_file('sha256', $zip);
            if (!empty($rel['sha_url'])) {
                $expected = strtolower(substr(trim(self::http($rel['sha_url'])), 0, 64));
                if (!hash_equals($expected, $sha)) throw new \RuntimeException('هش SHA-256 بسته با فایل منتشرشده مطابقت ندارد؛ نصب متوقف شد.');
            }
            [$entries, $zipVer] = self::inspectZip($zip);
            if ($zipVer !== $version) throw new \RuntimeException("نسخه داخل بسته ($zipVer) با نسخه انتشار ($version) یکی نیست.");

            $backup = BackupService::run('manual');
            if (empty($backup['ok'])) throw new \RuntimeException('پشتیبان‌گیری پیش از بروزرسانی ناموفق بود: ' . ($backup['error'] ?? ''));
            $codeBackup = self::backupCode();

            $maint = APP_ROOT . '/storage/tmp/maintenance.flag';
            file_put_contents($maint, $version);
            try {
                $n = self::extractOver($zip, $entries);
            } catch (\Throwable $e) {
                // put the previous code back
                $cz = new \ZipArchive();
                if ($cz->open($codeBackup) === true) {
                    $old = [];
                    for ($i = 0; $i < $cz->numFiles; $i++) $old[] = (string)$cz->getNameIndex($i);
                    $cz->close();
                    self::extractOver($codeBackup, $old);
                }
                throw new \RuntimeException('نصب ناقص ماند و کد قبلی بازگردانده شد: ' . $e->getMessage());
            } finally {
                @unlink($maint);
            }
            $info = ['from' => APP_VERSION, 'to' => $version, 'sha256' => $sha, 'files' => $n, 'backup' => $backup['name'] ?? null,
                'code_backup' => basename($codeBackup), 'at' => now_utc(), 'by' => $userId];
            Settings::set('update_last', json_encode($info, JSON_UNESCAPED_UNICODE));
            AuditLog::write('system.update', 'system', null, $info, $userId);
            return $info;
        } finally {
            @unlink($zip);
            flock($lock, LOCK_UN);
        }
    }

    /** Code backups available for rollback, newest first. */
    public static function codeBackups(): array
    {
        $out = [];
        foreach (glob(APP_ROOT . '/storage/backups/code-*.zip') ?: [] as $f) {
            $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)];
        }
        usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
        return $out;
    }

    /** Restore code from a code backup (database is not touched; restore it from the matching backup if needed). */
    public static function rollback(string $name, int $userId): string
    {
        if (!preg_match('/^code-[\w.\-]+\.zip$/', $name) || !is_file($path = APP_ROOT . '/storage/backups/' . $name)) {
            throw new \RuntimeException('فایل پشتیبان کد پیدا نشد.');
        }
        [$entries, $ver] = self::inspectZip($path);
        self::backupCode();
        self::extractOver($path, $entries);
        AuditLog::write('system.rollback', 'system', null, ['from' => APP_VERSION, 'to' => $ver, 'file' => $name], $userId);
        return $ver;
    }
}
