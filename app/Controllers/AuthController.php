<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\View;

final class AuthController
{
    public function showLogin(): void
    {
        if (Auth::check()) {
            redirect('');
        }
        View::render('auth/login', ['title' => 'ورود'], 'guest');
    }

    public function login(): void
    {
        [$ok, $err] = Auth::attempt((string)post('username', ''), (string)($_POST['password'] ?? ''));
        if (!$ok) {
            flash('danger', $err);
            $_SESSION['_old'] = ['username' => post('username')];
            redirect('login');
        }
        unset($_SESSION['_old']);
        $to = $_SESSION['_intended'] ?? '';
        unset($_SESSION['_intended']);
        if ($to && str_starts_with($to, base_path() . '/') && !str_contains($to, '//')) {
            header('Location: ' . $to);
            exit;
        }
        redirect('');
    }

    public function logout(): void
    {
        Auth::logout();
        redirect('login');
    }
}
