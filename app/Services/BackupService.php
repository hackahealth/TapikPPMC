<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Config;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\Settings;

/**
 * Daily off-site backup: full SQL dump + evidence files added since the last backup (monthly: all files),
 * packed in an AES-256 encrypted zip and sent to FTP/FTPS, SFTP and/or Google Drive.
 * Retention: 30 daily + 12 monthly on each destination; 7 local copies.
 */
final class BackupService
{
    public const DESTS = ['ftp' => 'FTP / FTPS', 'sftp' => 'SFTP', 'gdrive' => 'Google Drive'];

    public static function dir(): string
    {
        $d = APP_ROOT . '/storage/backups';
        if (!is_dir($d)) @mkdir($d, 0750, true);
        return $d;
    }

    public static function dumpSql(string $file): int
    {
        $pdo = DB::pdo();
        $fh = fopen($file, 'w');
        fwrite($fh, "-- " . Settings::siteName() . " SQL backup " . gmdate('c') . " (app " . APP_VERSION . ")\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        $tables = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
        $rows = 0;
        foreach ($tables as $t) {
            $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(\PDO::FETCH_NUM)[1];
            fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n$create;\n");
            $st = $pdo->query("SELECT * FROM `$t`", \PDO::FETCH_NUM);
            $buf = [];
            while ($r = $st->fetch(\PDO::FETCH_NUM)) {
                $buf[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r)) . ')';
                $rows++;
                if (count($buf) >= 200) { fwrite($fh, "INSERT INTO `$t` VALUES\n" . implode(",\n", $buf) . ";\n"); $buf = []; }
            }
            if ($buf) fwrite($fh, "INSERT INTO `$t` VALUES\n" . implode(",\n", $buf) . ";\n");
            fwrite($fh, "\n");
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return $rows;
    }

    /** @return array{0:int,1:array} [count, files relative to storage/uploads] */
    private static function filesSince(?int $since): array
    {
        $root = FileStore::root();
        $out = [];
        if (!is_dir($root)) return [0, []];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || ($since && $f->getMTime() < $since)) continue;
            $out[] = substr($f->getPathname(), strlen($root) + 1);
        }
        return [count($out), $out];
    }

    public static function run(string $kind = 'daily'): array
    {
        @set_time_limit(0);
        @ignore_user_abort(true);
        $ts = date('Ymd-His');
        [$jy, $jm, $jd] = Jalali::fromGregorian((int)date('Y'), (int)date('n'), (int)date('j'));
        if ($kind === 'daily' && !DB::value('SELECT id FROM backups WHERE kind = "monthly" AND status <> "failed" AND created_at >= ?', [gmdate('Y-m-d H:i:s', strtotime('-25 days'))])) {
            $kind = 'monthly';
        }
        $name = "tapikppmc-backup-$kind-$ts.zip";
        $zipPath = self::dir() . '/' . $name;
        $sqlPath = self::dir() . "/db-$ts.sql";
        $msg = [];
        try {
            $rows = self::dumpSql($sqlPath);
            $last = DB::value('SELECT MAX(created_at) FROM backups WHERE status <> "failed"');
            $full = $kind === 'monthly' || !$last || Settings::get('backup_files_full') === '1';
            [$n, $files] = self::filesSince($full ? null : strtotime($last . ' UTC') - 3600);
            $z = new \ZipArchive();
            if ($z->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) throw new \RuntimeException('ساخت فایل zip ممکن نشد.');
            $pass = (string)Settings::get('backup_password');
            $enc = $pass !== '' && method_exists($z, 'setEncryptionName');
            if ($enc) $z->setPassword($pass);
            $add = function (string $local, string $inZip) use ($z, $enc) {
                $z->addFile($local, $inZip);
                if ($enc) $z->setEncryptionName($inZip, \ZipArchive::EM_AES_256);
            };
            $add($sqlPath, 'database.sql');
            foreach ($files as $rel) $add(FileStore::root() . '/' . $rel, 'uploads/' . $rel);
            $manifest = json_encode(['site' => Settings::siteName(), 'url' => Config::get('app.url'), 'app' => APP_VERSION, 'kind' => $kind, 'full_files' => $full,
                'files' => $n, 'db_rows' => $rows, 'created' => gmdate('c'), 'jalali' => sprintf('%04d/%02d/%02d', $jy, $jm, $jd)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $z->addFromString('manifest.json', $manifest);
            if ($enc) $z->setEncryptionName('manifest.json', \ZipArchive::EM_AES_256);
            if (!$z->close()) throw new \RuntimeException('بستن فایل zip ناموفق بود.');
            @unlink($sqlPath);
            if (!$enc) $msg[] = 'هشدار: رمز پشتیبان تنظیم نشده و فایل رمزگذاری نشد.';
            $size = filesize($zipPath);
            $sha = hash_file('sha256', $zipPath);

            $dests = [];
            $okAll = true;
            foreach (array_filter(explode(',', (string)Settings::get('backup_destinations'))) as $d) {
                try {
                    match ($d) {
                        'ftp' => self::toFtp($zipPath, $name),
                        'sftp' => self::toSftp($zipPath, $name),
                        'gdrive' => self::toDrive($zipPath, $name),
                        default => null,
                    };
                    $dests[] = $d;
                } catch (\Throwable $e) {
                    $okAll = false;
                    $msg[] = (self::DESTS[$d] ?? $d) . ': ' . $e->getMessage();
                }
            }
            if (!$dests) $msg[] = 'مقصد بیرونی موفقی نداشت؛ فقط نسخه محلی ذخیره شد.';
            $status = $okAll && $dests ? 'ok' : ($dests ? 'partial' : 'partial');
            $id = DB::insert('backups', ['kind' => $kind, 'file_name' => $name, 'size' => $size, 'sha256' => $sha, 'files_count' => $n, 'destinations' => implode(',', $dests),
                'status' => $status, 'message' => implode("\n", $msg) ?: null, 'created_at' => now_utc()]);
            AuditLog::write('backup.run', 'backup', $id, ['kind' => $kind, 'sha256' => $sha, 'dest' => $dests, 'files' => $n]);
            self::pruneLocal();
            if ($status !== 'ok') Notify::role(['admin'], 'پشتیبان‌گیری ' . date('Y-m-d') . ' کامل نبود: ' . implode(' | ', $msg), false);
            return ['ok' => true, 'id' => $id, 'status' => $status, 'name' => $name, 'size' => $size, 'messages' => $msg];
        } catch (\Throwable $e) {
            @unlink($sqlPath);
            @unlink($zipPath);
            DB::insert('backups', ['kind' => $kind, 'file_name' => $name, 'status' => 'failed', 'message' => $e->getMessage(), 'created_at' => now_utc()]);
            Notify::role(['admin'], 'پشتیبان‌گیری ناموفق: ' . $e->getMessage(), false);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private static function pruneLocal(): void
    {
        $keep = max(1, (int)(Settings::get('backup_local_keep') ?: 7));
        $files = glob(self::dir() . '/tapikppmc-backup-*.zip') ?: [];
        rsort($files);
        foreach (array_slice($files, $keep) as $f) @unlink($f);
    }

    /** Names to delete under the 30 daily + 12 monthly rule. */
    public static function expired(array $names): array
    {
        $daily = $monthly = [];
        foreach ($names as $n) {
            if (preg_match('/^tapikppmc-backup-(daily|monthly|manual)-(\d{8}-\d{6})\.zip$/', $n, $m)) {
                if ($m[1] === 'monthly') $monthly[$m[2]] = $n; else $daily[$m[2]] = $n;
            }
        }
        krsort($daily);
        krsort($monthly);
        $kd = max(1, (int)(Settings::get('backup_keep_daily') ?: 30));
        $km = max(1, (int)(Settings::get('backup_keep_monthly') ?: 12));
        return array_merge(array_slice(array_values($daily), $kd), array_slice(array_values($monthly), $km));
    }

    // ---------- FTP / FTPS
    private static function ftpConn()
    {
        if (!function_exists('ftp_connect')) throw new \RuntimeException('افزونه ftp در PHP فعال نیست.');
        $host = (string)Settings::get('backup_ftp_host');
        $port = (int)(Settings::get('backup_ftp_port') ?: 21);
        $c = Settings::get('backup_ftp_ssl') === '1' && function_exists('ftp_ssl_connect') ? @ftp_ssl_connect($host, $port, 30) : @ftp_connect($host, $port, 30);
        if (!$c) throw new \RuntimeException('اتصال به سرور FTP برقرار نشد.');
        if (!@ftp_login($c, (string)Settings::get('backup_ftp_user'), (string)Settings::get('backup_ftp_pass'))) throw new \RuntimeException('ورود به FTP ناموفق بود.');
        ftp_pasv($c, true);
        $dir = trim((string)Settings::get('backup_ftp_dir'), '/');
        if ($dir !== '') {
            foreach (explode('/', $dir) as $part) {
                if (!@ftp_chdir($c, $part)) { @ftp_mkdir($c, $part); if (!@ftp_chdir($c, $part)) throw new \RuntimeException('پوشه FTP قابل دسترسی نیست.'); }
            }
        }
        return $c;
    }

    private static function toFtp(string $path, string $name): void
    {
        $c = self::ftpConn();
        if (!@ftp_put($c, $name . '.part', $path, FTP_BINARY)) throw new \RuntimeException('ارسال فایل به FTP ناموفق بود.');
        @ftp_delete($c, $name);
        @ftp_rename($c, $name . '.part', $name);
        $size = @ftp_size($c, $name);
        if ($size !== -1 && $size !== filesize($path)) throw new \RuntimeException('حجم فایل روی FTP با نسخه اصلی برابر نیست.');
        foreach (self::expired(array_map('basename', @ftp_nlist($c, '.') ?: [])) as $old) if ($old !== $name) @ftp_delete($c, $old);
        ftp_close($c);
    }

    // ---------- SFTP (requires ssh2 extension)
    private static function toSftp(string $path, string $name): void
    {
        if (!function_exists('ssh2_connect')) throw new \RuntimeException('افزونه ssh2 روی هاست نصب نیست؛ از FTPS یا گوگل درایو استفاده کنید.');
        $c = @ssh2_connect((string)Settings::get('backup_sftp_host'), (int)(Settings::get('backup_sftp_port') ?: 22));
        if (!$c || !@ssh2_auth_password($c, (string)Settings::get('backup_sftp_user'), (string)Settings::get('backup_sftp_pass'))) throw new \RuntimeException('ورود به SFTP ناموفق بود.');
        $sftp = ssh2_sftp($c);
        $dir = '/' . trim((string)Settings::get('backup_sftp_dir'), '/');
        @ssh2_sftp_mkdir($sftp, $dir, 0750, true);
        $remote = 'ssh2.sftp://' . (int)$sftp . $dir . '/' . $name;
        if (!@copy($path, $remote)) throw new \RuntimeException('ارسال فایل به SFTP ناموفق بود.');
        $list = @scandir('ssh2.sftp://' . (int)$sftp . $dir) ?: [];
        foreach (array_diff(self::expired($list), [$name]) as $old) @ssh2_sftp_unlink($sftp, $dir . '/' . $old);
    }

    // ---------- Google Drive (OAuth refresh token, scope drive.file)
    public static function googleRedirectUri(): string
    {
        return rtrim((string)Config::get('app.url'), '/') . '/backups/google/callback';
    }

    private static function g(string $url): string
    {
        return Relay::url($url, 'gdrive_via_worker');
    }

    private static function http(string $method, string $url, array $headers = [], $body = null, int $timeout = 60): array
    {
        $ch = curl_init($url);
        $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 20];
        if ($body !== null) $opt[CURLOPT_POSTFIELDS] = $body;
        curl_setopt_array($ch, $opt);
        $r = curl_exec($ch);
        if ($r === false) { $e = curl_error($ch); curl_close($ch); throw new \RuntimeException('اتصال به گوگل برقرار نشد: ' . $e); }
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $hdr = [];
        foreach (explode("\r\n", substr($r, 0, $hs)) as $line) if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $hdr[strtolower(trim($k))] = trim($v); }
        return [$code, substr($r, $hs), $hdr];
    }

    public static function googleExchange(string $code): void
    {
        [$st, $b] = self::http('POST', self::g('https://oauth2.googleapis.com/token'), ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'code' => $code, 'client_id' => Settings::get('backup_gdrive_client_id'), 'client_secret' => Settings::get('backup_gdrive_client_secret'),
            'redirect_uri' => self::googleRedirectUri(), 'grant_type' => 'authorization_code']));
        $j = json_decode($b, true);
        if ($st !== 200 || empty($j['refresh_token'])) throw new \RuntimeException('دریافت مجوز گوگل ناموفق بود: ' . ($j['error_description'] ?? $j['error'] ?? "HTTP $st"));
        Settings::set('backup_gdrive_refresh_token', $j['refresh_token']);
    }

    private static function googleToken(): string
    {
        $rt = (string)Settings::get('backup_gdrive_refresh_token');
        if ($rt === '') throw new \RuntimeException('حساب گوگل درایو متصل نشده است.');
        [$st, $b] = self::http('POST', self::g('https://oauth2.googleapis.com/token'), ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
            'refresh_token' => $rt, 'client_id' => Settings::get('backup_gdrive_client_id'), 'client_secret' => Settings::get('backup_gdrive_client_secret'), 'grant_type' => 'refresh_token']));
        $j = json_decode($b, true);
        if ($st !== 200 || empty($j['access_token'])) throw new \RuntimeException('توکن گوگل نامعتبر است: ' . ($j['error_description'] ?? $j['error'] ?? "HTTP $st"));
        return $j['access_token'];
    }

    private static function driveFolder(string $tok): string
    {
        if ($f = Settings::get('backup_gdrive_folder_id')) return $f;
        [$st, $b] = self::http('POST', self::g('https://www.googleapis.com/drive/v3/files'), ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'],
            json_encode(['name' => 'TapikPPMC Backups', 'mimeType' => 'application/vnd.google-apps.folder']));
        $j = json_decode($b, true);
        if ($st >= 300 || empty($j['id'])) throw new \RuntimeException('ساخت پوشه در گوگل درایو ناموفق بود.');
        Settings::set('backup_gdrive_folder_id', $j['id']);
        return $j['id'];
    }

    private static function toDrive(string $path, string $name): void
    {
        $tok = self::googleToken();
        $folder = self::driveFolder($tok);
        $size = filesize($path);
        [$st, , $h] = self::http('POST', self::g('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable'), [
            'Authorization: Bearer ' . $tok, 'Content-Type: application/json; charset=UTF-8', 'X-Upload-Content-Type: application/zip', 'X-Upload-Content-Length: ' . $size,
        ], json_encode(['name' => $name, 'parents' => [$folder]]));
        $loc = $h['location'] ?? '';
        if ($st !== 200 || !$loc) throw new \RuntimeException('شروع بارگذاری در گوگل درایو ناموفق بود (HTTP ' . $st . ').');
        if (Relay::enabled('gdrive_via_worker') && !str_contains($loc, '/fwd/')) $loc = self::g($loc);
        $fh = fopen($path, 'rb');
        $chunk = 8 * 1024 * 1024;
        $off = 0;
        while ($off < $size) {
            $data = fread($fh, $chunk);
            $end = $off + strlen($data) - 1;
            [$st, $b] = self::http('PUT', $loc, ['Content-Length: ' . strlen($data), 'Content-Range: bytes ' . $off . '-' . $end . '/' . $size], $data, 300);
            if ($st === 200 || $st === 201) break;
            if ($st !== 308) { fclose($fh); throw new \RuntimeException('بارگذاری در گوگل درایو قطع شد (HTTP ' . $st . ').'); }
            $off = $end + 1;
        }
        fclose($fh);
        // retention
        $q = rawurlencode("'" . $folder . "' in parents and trashed = false and name contains 'tapikppmc-backup-'");
        [$st, $b] = self::http('GET', self::g('https://www.googleapis.com/drive/v3/files?pageSize=1000&fields=files(id,name)&q=' . $q), ['Authorization: Bearer ' . $tok]);
        $files = array_column(json_decode($b, true)['files'] ?? [], 'id', 'name');
        foreach (array_diff(self::expired(array_keys($files)), [$name]) as $old) self::http('DELETE', self::g('https://www.googleapis.com/drive/v3/files/' . $files[$old]), ['Authorization: Bearer ' . $tok]);
    }

    /** cron: once a day after the configured hour. */
    public static function cron(): ?array
    {
        if (Settings::get('backup_enabled') !== '1') return null;
        $hour = (int)(Settings::get('backup_hour') ?: 2);
        if ((int)date('G') < $hour || Settings::get('backup_last_date') === date('Y-m-d')) return null;
        Settings::set('backup_last_date', date('Y-m-d'));
        return self::run('daily');
    }
}
