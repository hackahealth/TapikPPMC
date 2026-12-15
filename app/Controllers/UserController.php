<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\View;

final class UserController
{
    public function index(): void
    {
        Auth::require('admin');
        $role = query('role');
        $sql = 'SELECT u.*, (SELECT COUNT(*) FROM project_members m WHERE m.user_id = u.id) AS projects FROM users u';
        $params = [];
        if ($role && isset(Auth::ROLES[$role])) {
            $sql .= ' WHERE u.role = ?';
            $params[] = $role;
        }
        $users = DB::all($sql . ' ORDER BY u.is_active DESC, u.role, u.full_name', $params);
        View::render('users/index', ['title' => 'کاربران', 'users' => $users]);
    }

    public function create(): void
    {
        Auth::require('admin');
        View::render('users/form', ['title' => 'کاربر جدید', 'u' => ['role' => 'applicant', 'is_active' => 1], 'errors' => [], 'projects' => $this->projects(), 'memberOf' => []]);
    }

    public function edit(string $id): void
    {
        Auth::require('admin');
        $u = DB::one('SELECT * FROM users WHERE id = ?', [(int)$id]) ?? abort(404);
        $memberOf = array_map('intval', array_column(DB::all('SELECT project_id FROM project_members WHERE user_id = ?', [$u['id']]), 'project_id'));
        View::render('users/form', ['title' => 'ویرایش کاربر', 'u' => $u, 'errors' => [], 'projects' => $this->projects(), 'memberOf' => $memberOf]);
    }

    private function projects(): array
    {
        return DB::all('SELECT id, code, name, investor FROM projects ORDER BY row_no, id');
    }

    private function validate(?int $id): array
    {
        $d = [
            'username'     => strtolower((string)post('username')),
            'full_name'    => (string)post('full_name'),
            'mobile'       => normalize_mobile(post('mobile')) ?: null,
            'email'        => post('email') ?: null,
            'organization' => post('organization') ?: null,
            'role'         => (string)post('role'),
            'is_active'    => post('is_active') === '1' ? 1 : 0,
        ];
        $e = [];
        if (!preg_match('/^[a-z0-9._\-]{3,60}$/', $d['username'])) $e['username'] = 'نام کاربری: ۳ تا ۶۰ حرف لاتین، عدد، نقطه یا خط تیره.';
        elseif (DB::value('SELECT id FROM users WHERE username = ? AND id <> ?', [$d['username'], $id ?? 0])) $e['username'] = 'این نام کاربری قبلاً ثبت شده است.';
        if (mb_strlen($d['full_name']) < 3) $e['full_name'] = 'نام و نام خانوادگی را وارد کنید.';
        if ($d['mobile'] && !preg_match('/^09\d{9}$/', $d['mobile'])) $e['mobile'] = 'شماره موبایل معتبر نیست.';
        if ($d['mobile'] && DB::value('SELECT id FROM users WHERE mobile = ? AND id <> ?', [$d['mobile'], $id ?? 0])) $e['mobile'] = 'این موبایل برای کاربر دیگری ثبت شده است.';
        if ($d['email'] && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'ایمیل معتبر نیست.';
        if (!isset(Auth::ROLES[$d['role']])) $e['role'] = 'نقش را انتخاب کنید.';
        $pw = (string)($_POST['password'] ?? '');
        if (!$id && strlen($pw) < 8) $e['password'] = 'رمز عبور حداقل ۸ کاراکتر.';
        if ($id && $pw !== '' && strlen($pw) < 8) $e['password'] = 'رمز عبور حداقل ۸ کاراکتر.';
        if ($id === Auth::id() && ($d['role'] !== 'admin' || !$d['is_active'])) $e['role'] = 'نمی‌توانید نقش مدیر یا فعال بودن حساب خودتان را تغییر دهید.';
        return [$d, $e, $pw];
    }

    private function syncProjects(int $uid, string $role): void
    {
        $ids = array_map('intval', (array)($_POST['project_ids'] ?? []));
        DB::run('DELETE FROM project_members WHERE user_id = ?', [$uid]);
        if (in_array($role, Auth::GLOBAL_ROLES, true)) {
            return;
        }
        foreach (array_unique($ids) as $pid) {
            if (DB::value('SELECT 1 FROM projects WHERE id = ?', [$pid])) {
                DB::insert('project_members', ['project_id' => $pid, 'user_id' => $uid, 'created_at' => now_utc()]);
            }
        }
    }

    public function store(): void
    {
        Auth::require('admin');
        [$d, $e, $pw] = $this->validate(null);
        if ($e) {
            View::render('users/form', ['title' => 'کاربر جدید', 'u' => $d, 'errors' => $e, 'projects' => $this->projects(), 'memberOf' => array_map('intval', (array)($_POST['project_ids'] ?? []))]);
            return;
        }
        $id = DB::tx(function () use ($d, $pw) {
            $id = DB::insert('users', $d + ['password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'created_at' => now_utc()]);
            $this->syncProjects($id, $d['role']);
            return $id;
        });
        AuditLog::write('user.create', 'user', $id, ['username' => $d['username'], 'role' => $d['role']]);
        flash('success', 'کاربر ایجاد شد.');
        redirect('users');
    }

    public function update(string $id): void
    {
        Auth::require('admin');
        $u = DB::one('SELECT * FROM users WHERE id = ?', [(int)$id]) ?? abort(404);
        [$d, $e, $pw] = $this->validate((int)$u['id']);
        if ($e) {
            View::render('users/form', ['title' => 'ویرایش کاربر', 'u' => $d + ['id' => $u['id']], 'errors' => $e, 'projects' => $this->projects(), 'memberOf' => array_map('intval', (array)($_POST['project_ids'] ?? []))]);
            return;
        }
        DB::tx(function () use ($d, $pw, $u) {
            $upd = $d + ['updated_at' => now_utc()];
            if ($pw !== '' || !$d['is_active'] || $d['role'] !== $u['role']) {
                $upd['session_version'] = (int)$u['session_version'] + 1; // force re-login
            }
            if ($pw !== '') {
                $upd['password_hash'] = password_hash($pw, PASSWORD_DEFAULT);
            }
            DB::update('users', $upd, 'id = ?', [$u['id']]);
            $this->syncProjects((int)$u['id'], $d['role']);
        });
        if ((int)$u['id'] === Auth::id() && $pw !== '') {
            $_SESSION['sv'] = (int)$u['session_version'] + 1;
        }
        AuditLog::write('user.update', 'user', (int)$u['id'], ['role' => $d['role'], 'active' => $d['is_active'], 'password_changed' => $pw !== '']);
        flash('success', 'کاربر ذخیره شد.');
        redirect('users');
    }
}
