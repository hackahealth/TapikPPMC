<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Core\View;
use App\Services\BackupService as BS;

final class BackupController
{
    private const KEYS = ['backup_enabled', 'backup_hour', 'backup_password', 'backup_files_full', 'backup_keep_daily', 'backup_keep_monthly', 'backup_local_keep',
        'backup_ftp_host', 'backup_ftp_port', 'backup_ftp_user', 'backup_ftp_pass', 'backup_ftp_dir', 'backup_ftp_ssl',
        'backup_sftp_host', 'backup_sftp_port', 'backup_sftp_user', 'backup_sftp_pass', 'backup_sftp_dir',
        'backup_gdrive_client_id', 'backup_gdrive_client_secret', 'backup_gdrive_folder_id', 'gdrive_via_worker'];
    private const SECRET = ['backup_password', 'backup_ftp_pass', 'backup_sftp_pass', 'backup_gdrive_client_secret'];
    private const FLAGS = ['backup_enabled', 'backup_files_full', 'backup_ftp_ssl', 'gdrive_via_worker'];

    public function index(): void
    {
        Auth::require('admin');
        View::render('backups/index', ['title' => 'پشتیبان‌گیری', 'backups' => DB::all('SELECT * FROM backups ORDER BY id DESC LIMIT 100'),
            'zipAes' => method_exists(\ZipArchive::class, 'setEncryptionName'), 'ftp' => function_exists('ftp_connect'), 'ssh2' => function_exists('ssh2_connect')]);
    }

    public function save(): void
    {
        $u = Auth::require('admin');
        foreach (self::KEYS as $k) {
            if (in_array($k, self::FLAGS, true)) { Settings::set($k, post($k) ? '1' : '0'); continue; }
            $v = (string)post($k, '');
            if (in_array($k, self::SECRET, true) && $v === '') continue; // keep existing secret
            Settings::set($k, latin_digits($v));
        }
        Settings::set('backup_destinations', implode(',', array_intersect(array_keys(BS::DESTS), (array)($_POST['dest'] ?? []))));
        AuditLog::write('backup.settings', 'system', null, ['dest' => Settings::get('backup_destinations')], (int)$u['id']);
        flash('success', 'تنظیمات پشتیبان ذخیره شد.');
        redirect('backups');
    }

    public function run(): void
    {
        Auth::require('admin');
        $r = BS::run('manual');
        if ($r['ok']) flash($r['status'] === 'ok' ? 'success' : 'warning', 'پشتیبان ' . $r['name'] . ' (' . num(round($r['size'] / 1048576, 1), 1) . ' مگابایت) ساخته شد. ' . implode(' ', $r['messages']));
        else flash('danger', 'پشتیبان‌گیری ناموفق: ' . $r['error']);
        redirect('backups');
    }

    public function download(string $id): void
    {
        $u = Auth::require('admin');
        $b = DB::one('SELECT * FROM backups WHERE id = ?', [(int)$id]) ?? abort(404);
        $p = BS::dir() . '/' . basename($b['file_name']);
        if (!is_file($p)) abort(404, 'نسخه محلی این پشتیبان حذف شده است (فقط ۷ نسخه آخر نگه داشته می‌شود).');
        AuditLog::write('backup.download', 'backup', (int)$b['id'], [], (int)$u['id']);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($p) . '"');
        header('Content-Length: ' . filesize($p));
        readfile($p);
        exit;
    }

    public function google(): void
    {
        Auth::require('admin');
        if (!Settings::get('backup_gdrive_client_id')) { flash('danger', 'ابتدا Client ID و Client Secret را ذخیره کنید.'); redirect('backups'); }
        $_SESSION['g_state'] = bin2hex(random_bytes(16));
        redirect('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => Settings::get('backup_gdrive_client_id'), 'redirect_uri' => BS::googleRedirectUri(), 'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/drive.file', 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $_SESSION['g_state']]));
    }

    public function googleCallback(): void
    {
        $u = Auth::require('admin');
        if (!hash_equals((string)($_SESSION['g_state'] ?? ''), (string)query('state')) || !query('code')) { flash('danger', 'پاسخ گوگل نامعتبر است.'); redirect('backups'); }
        unset($_SESSION['g_state']);
        try {
            BS::googleExchange((string)query('code'));
            AuditLog::write('backup.gdrive_connect', 'system', null, [], (int)$u['id']);
            flash('success', 'گوگل درایو متصل شد.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('backups');
    }
}
