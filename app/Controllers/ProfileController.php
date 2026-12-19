<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\View;

final class ProfileController
{
    public function show(): void
    {
        $u = Auth::require();
        $tokens = DB::all('SELECT * FROM api_tokens WHERE user_id = ? AND revoked_at IS NULL ORDER BY id DESC', [$u['id']]);
        $newToken = $_SESSION['new_token'] ?? null;
        unset($_SESSION['new_token']);
        View::render('profile/show', ['title' => 'حساب کاربری', 'u' => $u, 'tokens' => $tokens, 'newToken' => $newToken, 'botCode' => $_SESSION['bot_code'] ?? null]);
    }

    public function createToken(): void
    {
        $u = Auth::require('admin', 'controller', 'employer');
        $scopes = ['read'];
        if (post('write') && Auth::is('admin', 'controller')) $scopes[] = 'write';
        $raw = 'pp_' . bin2hex(random_bytes(24));
        $id = DB::insert('api_tokens', ['user_id' => $u['id'], 'name' => mb_substr((string)post('name') ?: 'توکن', 0, 100), 'token_hash' => hash('sha256', $raw),
            'scopes' => implode(',', $scopes), 'created_at' => now_utc()]);
        AuditLog::write('api_token.create', 'api_token', $id, ['scopes' => $scopes], (int)$u['id']);
        $_SESSION['new_token'] = $raw;
        redirect('profile#api');
    }

    public function revokeToken(string $id): void
    {
        $u = Auth::require();
        DB::update('api_tokens', ['revoked_at' => now_utc()], 'id = ? AND user_id = ?', [(int)$id, $u['id']]);
        AuditLog::write('api_token.revoke', 'api_token', (int)$id, [], (int)$u['id']);
        flash('success', 'توکن باطل شد.');
        redirect('profile#api');
    }

    public function prefs(): void
    {
        $u = Auth::require();
        $v = post('photos_prestamped') === '1' ? 1 : 0;
        DB::update('users', ['photos_prestamped' => $v], 'id = ?', [$u['id']]);
        AuditLog::write('user.prefs', 'user', (int)$u['id'], ['photos_prestamped' => $v], (int)$u['id']);
        flash('success', 'ذخیره شد.');
        redirect('profile');
    }

    public function password(): void
    {
        $u = Auth::require();
        $cur = (string)($_POST['current'] ?? '');
        $new = (string)($_POST['new'] ?? '');
        if (!password_verify($cur, $u['password_hash'])) {
            flash('danger', 'رمز فعلی نادرست است.');
        } elseif (strlen($new) < 8 || $new !== ($_POST['confirm'] ?? '')) {
            flash('danger', 'رمز جدید باید حداقل ۸ کاراکتر و با تکرار آن یکسان باشد.');
        } else {
            $sv = (int)$u['session_version'] + 1;
            DB::update('users', ['password_hash' => password_hash($new, PASSWORD_DEFAULT), 'session_version' => $sv, 'updated_at' => now_utc()], 'id = ?', [$u['id']]);
            $_SESSION['sv'] = $sv;
            AuditLog::write('user.password', 'user', (int)$u['id']);
            flash('success', 'رمز عبور تغییر کرد.');
        }
        redirect('profile');
    }
}
