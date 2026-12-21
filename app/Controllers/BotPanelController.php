<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\Auth;
use App\Core\View;
use App\Services\Bot\Members;
use App\Services\VisitCalendar;
use App\Services\VisitPlanService;

final class BotPanelController
{
    public function members(): void
    {
        Auth::require('admin');
        View::render('users/bots',['title'=>'اعضای ربات','rows'=>Members::rows()]);
    }

    public function manage(): void
    {
        $u=Auth::require('admin');
        $action=(string)post('action','message');
        $ids=array_unique((array)post('members',[]));
        if ($action!=='message') {
            [$action,$key]=array_pad(explode(':',$action,2),2,'');
            $ids=[$key];
        }
        $n=0;
        foreach ($ids as $key) {
            if (Members::act((int)$u['id'],(string)$key,$action,trim((string)post('message')))) $n++;
        }
        flash($n && $n===count($ids)?'success':'warning','عملیات موفق: '.num($n).' از '.num(count($ids)).' مورد. ارسال پیام مستلزم اتصال تأییدشده است.');
        redirect('bot-members');
    }

    public function calendar(): void
    {
        $user=Auth::require();
        $period=VisitCalendar::period((string)query('period',''));
        View::render('visit_plans/calendar',['title'=>'تقویم بازدیدها','period'=>$period,
            'days'=>VisitPlanService::days($period),'events'=>VisitCalendar::events($user,$period)]);
    }
}
