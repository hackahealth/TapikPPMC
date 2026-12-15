<?php
declare(strict_types=1);

namespace App\Core;

final class Auth
{
    public const ROLES = [
        'admin'      => 'مدیر سامانه',
        'controller' => 'کارشناس کنترل پروژه (مشاور)',
        'inspector'  => 'بازرس',
        'employer'   => 'نماینده کارفرما (برق منطقه‌ای یزد)',
        'applicant'  => 'متقاضی',
    ];

    /** Roles that see every project. Others see only projects they are members of. */
    public const GLOBAL_ROLES = ['admin', 'controller', 'employer'];

    private static ?array $user = null;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('PAYESHSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => (base_path() ?: '') . '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $dir = APP_ROOT . '/storage/sessions';
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        session_start();
        // idle timeout: 8 hours
        if (isset($_SESSION['_last']) && time() - $_SESSION['_last'] > 8 * 3600) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['_last'] = time();
    }

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $id = $_SESSION['uid'] ?? null;
        if (!$id) {
            return null;
        }
        $u = DB::one('SELECT * FROM users WHERE id = ? AND is_active = 1', [$id]);
        if (!$u || (int)$u['session_version'] !== (int)($_SESSION['sv'] ?? -1)) {
            unset($_SESSION['uid']);
            return null;
        }
        return self::$user = $u;
    }

    /** API requests: act as the token owner without a session. */
    public static function setUser(array $u): void
    {
        self::$user = $u;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int)$u['id'] : null;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function role(): ?string
    {
        return self::user()['role'] ?? null;
    }

    public static function is(string ...$roles): bool
    {
        return in_array(self::role(), $roles, true);
    }

    public static function require(string ...$roles): array
    {
        $u = self::user();
        if (!$u) {
            $_SESSION['_intended'] = $_SERVER['REQUEST_URI'] ?? '';
            redirect('login');
        }
        if ($roles && !in_array($u['role'], $roles, true)) {
            abort(403);
        }
        return $u;
    }

    public static function attempt(string $username, string $password): array
    {
        $ip = client_ip();
        $fails = (int)DB::value(
            'SELECT COUNT(*) FROM login_attempts WHERE (ip = ? OR username = ?) AND success = 0 AND created_at > ?',
            [$ip, $username, gmdate('Y-m-d H:i:s', time() - 900)]
        );
        if ($fails >= 8) {
            return [false, 'به دلیل تلاش‌های ناموفق زیاد، ورود تا ۱۵ دقیقه مسدود است.'];
        }
        $u = DB::one('SELECT * FROM users WHERE (username = ? OR mobile = ?) AND is_active = 1', [$username, normalize_mobile($username) ?: '-']);
        $ok = $u && password_verify($password, $u['password_hash']);
        DB::insert('login_attempts', [
            'ip' => $ip, 'username' => mb_substr($username, 0, 100), 'success' => $ok ? 1 : 0, 'created_at' => now_utc(),
        ]);
        if (!$ok) {
            AuditLog::write('login.failed', 'user', $u['id'] ?? null, ['username' => $username], $u['id'] ?? null);
            return [false, 'نام کاربری یا رمز عبور نادرست است.'];
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            DB::update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = ?', [$u['id']]);
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        $_SESSION['sv'] = (int)$u['session_version'];
        DB::update('users', ['last_login_at' => now_utc(), 'last_login_ip' => $ip], 'id = ?', [$u['id']]);
        self::$user = null;
        AuditLog::write('login', 'user', (int)$u['id']);
        return [true, ''];
    }

    public static function logout(): void
    {
        if (self::id()) {
            AuditLog::write('logout', 'user', self::id());
        }
        $_SESSION = [];
        session_regenerate_id(true);
        self::$user = null;
    }

    /** IDs of projects visible to the current user; null = all. */
    public static function projectScope(): ?array
    {
        $u = self::user();
        if (!$u) {
            return [];
        }
        if (in_array($u['role'], self::GLOBAL_ROLES, true)) {
            return null;
        }
        return array_map('intval', array_column(
            DB::all('SELECT project_id FROM project_members WHERE user_id = ?', [$u['id']]), 'project_id'));
    }

    public static function canViewProject(int $projectId): bool
    {
        $scope = self::projectScope();
        return $scope === null || in_array($projectId, $scope, true);
    }

    public static function canManageProjects(): bool
    {
        return self::is('admin', 'controller');
    }
}
