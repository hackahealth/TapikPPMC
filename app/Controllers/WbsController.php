<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DB;
use App\Core\View;

final class WbsController
{
    public const EVIDENCE = [
        'paper'       => 'مستندات اداری/کاغذی',
        'design'      => 'مدارک مهندسی (MDL)',
        'procurement' => 'اسناد خرید و حمل',
        'inspection'  => 'بازدید میدانی بازرس',
    ];

    public function index(): void
    {
        Auth::require();
        $items = DB::all('SELECT * FROM wbs_items ORDER BY sort_order');
        $leafSum = array_sum(array_map(fn($i) => $i['is_leaf'] ? (float)$i['weight'] : 0, $items));
        View::render('wbs/index', ['title' => 'ساختار شکست کار (WBS)', 'items' => $items, 'leafSum' => $leafSum]);
    }
}
