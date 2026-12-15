<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Settings;
use App\Core\View;
use App\Services\Updater;

/** Admin page: see new GitHub releases and install them after explicit approval. */
final class UpdateController
{
    public function index(): void
    {
        Auth::require('admin');
        View::render('updates/index', ['title' => 'بروزرسانی سامانه', 'latest' => Updater::latest(), 'last' => Settings::json('update_last'),
            'backups' => Updater::codeBackups(), 'repo' => Updater::repo()]);
    }

    public function settings(): void
    {
        Auth::require('admin');
        $repo = trim((string)post('update_repo'));
        Settings::set('update_repo', preg_match('~^[\w.-]+/[\w.-]+$~', $repo) ? $repo : Updater::DEFAULT_REPO);
        Settings::set('update_via_worker', post('update_via_worker') ? '1' : '0');
        Settings::set('update_auto_check', post('update_auto_check') ? '1' : '0');
        AuditLog::write('settings.update', 'settings', null, ['keys' => ['update_repo', 'update_via_worker', 'update_auto_check']]);
        flash('success', 'تنظیمات بروزرسانی ذخیره شد.');
        redirect('updates');
    }

    public function check(): void
    {
        Auth::require('admin');
        try {
            $n = Updater::check();
            flash($n ? 'warning' : 'success', $n ? 'نسخه ' . fa_digits($n['version']) . ' در دسترس است. یادداشت انتشار را بخوانید و در صورت تأیید نصب کنید.' : 'سامانه به‌روز است.');
        } catch (\Throwable $e) {
            Settings::set('update_check_error', $e->getMessage());
            flash('danger', $e->getMessage());
        }
        redirect('updates');
    }

    public function apply(): void
    {
        $u = Auth::require('admin');
        $ver = (string)post('version');
        if (!post('confirm_backup') || latin_digits(trim((string)post('confirm_version'))) !== $ver) {
            flash('danger', 'برای نصب، تیک تأیید را بزنید و شماره نسخه را دقیقاً تایپ کنید.');
            redirect('updates');
        }
        try {
            $r = Updater::apply($ver, (int)$u['id']);
            flash('success', sprintf('نسخه %s نصب شد (%s فایل). پشتیبان: %s. پایگاه داده در اولین بارگذاری صفحه مهاجرت داده می‌شود.',
                fa_digits($r['to']), fa_digits($r['files']), $r['backup']));
        } catch (\Throwable $e) {
            AuditLog::write('system.update_failed', 'system', null, ['version' => $ver, 'error' => $e->getMessage()]);
            flash('danger', 'بروزرسانی انجام نشد: ' . $e->getMessage());
        }
        redirect('updates');
    }

    public function rollback(): void
    {
        $u = Auth::require('admin');
        try {
            $v = Updater::rollback((string)post('file'), (int)$u['id']);
            flash('success', 'کد نسخه ' . fa_digits($v) . ' بازگردانده شد. اگر پایگاه داده هم باید برگردد، از پشتیبان همان زمان استفاده کنید.');
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('updates');
    }
}
