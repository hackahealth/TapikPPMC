<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\View;

final class LogController
{
    public function index(): void
    {
        Auth::require('admin', 'controller');
        $page = max(1, (int)query('page', 1));
        $per = 50;
        $where = '1=1';
        $params = [];
        if ($a = query('action')) {
            $where .= ' AND a.action = ?';
            $params[] = $a;
        }
        if ($u = (int)query('user')) {
            $where .= ' AND a.user_id = ?';
            $params[] = $u;
        }
        $total = (int)DB::value("SELECT COUNT(*) FROM activity_log a WHERE $where", $params);
        $rows = DB::all("SELECT a.*, u.full_name FROM activity_log a LEFT JOIN users u ON u.id = a.user_id
                         WHERE $where ORDER BY a.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $params);
        $users = DB::all('SELECT id, full_name FROM users ORDER BY full_name');
        $actions = array_column(DB::all('SELECT DISTINCT action FROM activity_log ORDER BY action'), 'action');
        View::render('log/index', compact('rows', 'total', 'page', 'per', 'users', 'actions') + [
            'title' => 'گزارش فعالیت‌ها', 'verify' => $_SESSION['_verify'] ?? null,
        ]);
        unset($_SESSION['_verify']);
    }

    public function verify(): void
    {
        Auth::require('admin', 'controller');
        $_SESSION['_verify'] = AuditLog::verify() + ['at' => now_utc()];
        redirect('log');
    }
}
