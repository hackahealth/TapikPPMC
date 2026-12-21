<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\DB;
use App\Core\Jalali;
use App\Services\Bot\BotAccess;
use App\Services\Bot\BotClient;
use App\Sms\SmsManager;

final class VisitCalendar
{
    public static function period(string $input): string
    {
        $p=str_replace('/','-',latin_digits(trim($input)));
        return preg_match('/^1[34]\d{2}-(0[1-9]|1[0-2])$/D',$p) ? $p : VisitPlanService::period(0);
    }

    public static function shift(string $period,int $offset): string
    {
        [$y,$m]=array_map('intval',explode('-',$period));
        $n=$y*12+$m-1+$offset;
        return sprintf('%04d-%02d',intdiv($n,12),$n%12+1);
    }

    public static function events(array $user,string $period,bool $bot=false): array
    {
        $days=VisitPlanService::days($period);
        $start=$days[0]; $end=end($days);
        $scope='';
        if ($user['role']==='applicant') {
            $rows=$bot ? BotAccess::projects((int)$user['id']) : DB::all('SELECT project_id AS id FROM project_members WHERE user_id=?',[$user['id']]);
            $scope=' AND p.id IN ('.implode(',',array_map('intval',array_column($rows,'id') ?: [0])).')';
        } elseif ($user['role']==='inspector') {
            $scope=' AND v.inspector_id='.(int)$user['id'];
        } elseif (!in_array($user['role'],['admin','controller','employer'],true)) return [];
        $out=[];
        $zone=new \DateTimeZone('Asia/Tehran');
        $utc=new \DateTimeZone('UTC');
        $from=(new \DateTimeImmutable($start,$zone))->setTimezone($utc);
        $until=(new \DateTimeImmutable($end,$zone))->modify('+1 day')->setTimezone($utc);
        $base='p.name,p.code,u.full_name,v.status,v.id';
        $approved=in_array($user['role'],['applicant','employer'],true) ? " AND v.status='approved'" : '';
        $join=' JOIN projects p ON p.id=v.project_id LEFT JOIN users u ON u.id=v.inspector_id ';
        foreach(DB::all("SELECT $base,v.checkin_at FROM visits v $join WHERE v.checkin_at>=? AND v.checkin_at<? $scope $approved ORDER BY v.checkin_at",
            [$from->format('Y-m-d H:i:s'),$until->format('Y-m-d H:i:s')]) as $r) {
            $local=(new \DateTimeImmutable($r['checkin_at'],$utc))->setTimezone($zone);
            $out[$local->format('Y-m-d')][]=$r+['plan'=>false,'label'=>$local->format('H:i').' · '.VisitService::STATUSES[$r['status']]];
        }
        foreach(DB::all("SELECT $base,v.planned_date FROM visit_plans v $join WHERE v.planned_date BETWEEN ? AND ?
            AND v.status='approved' AND p.monitoring_paused=0 $scope
            AND NOT EXISTS (SELECT 1 FROM visits a WHERE a.plan_id=v.id AND a.status<>'rejected') ORDER BY v.planned_date,p.name",[$start,$end]) as $r) {
            $out[$r['planned_date']][]=$r+['plan'=>true,'label'=>$r['planned_date']<date('Y-m-d')?'موعد گذشته':'برنامه تأییدشده'];
        }
        ksort($out);
        return $out;
    }

    public static function remind(?\DateTimeImmutable $at=null): array
    {
        $now=($at ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('Asia/Tehran'));
        $hour=(int)$now->format('G');
        $counts=['accepted'=>0,'failed'=>0];
        if ($hour<8 || $hour>=22) return $counts;
        $today=$now->format('Y-m-d');
        $end=$hour>=9 ? $now->modify('+1 day')->format('Y-m-d') : $today;
        $plans=DB::all("SELECT v.*,p.name,p.code,i.full_name FROM visit_plans v JOIN projects p ON p.id=v.project_id
            LEFT JOIN users i ON i.id=v.inspector_id WHERE v.status='approved' AND p.monitoring_paused=0
            AND v.planned_date BETWEEN ? AND ? AND NOT EXISTS (SELECT 1 FROM visits a WHERE a.plan_id=v.id AND a.status<>'rejected')",[$today,$end]);
        foreach ($plans as $plan) {
            $people=DB::all("SELECT u.* FROM users u WHERE u.is_active=1 AND (u.id=? OR (u.role='applicant' AND EXISTS
                (SELECT 1 FROM project_members m WHERE m.user_id=u.id AND m.project_id=?)))",[$plan['inspector_id'],$plan['project_id']]);
            $text='یادآوری بازدید '.$plan['name'].' ('.$plan['code'].') در '.Jalali::format($plan['planned_date']).'، بازرس: '.($plan['full_name'] ?: 'تعیین نشده');
            foreach ($people as $u) {
                foreach (['sms','bale','telegram'] as $channel) {
                    if ($channel==='sms') {
                        if (!preg_match('/^09\d{9}$/D',normalize_mobile($u['mobile'])) || !\App\Core\Settings::get('sms_driver')) continue;
                    } elseif (!BotAccess::allowed($u,$channel) || !($client=BotClient::for($channel))) continue;
                    $args=[$plan['id'],$plan['planned_date'],(int)$plan['inspector_id'],$u['id'],$channel];
                    $claim=DB::run("INSERT IGNORE INTO visit_reminders (plan_id,planned_date,inspector_id,user_id,channel,created_at)
                        SELECT id,planned_date,COALESCE(inspector_id,0),?,?,? FROM visit_plans WHERE id=? AND planned_date=?
                        AND COALESCE(inspector_id,0)=? AND status='approved'",[$u['id'],$channel,now_utc(),$args[0],$args[1],$args[2]]);
                    if (!$claim->rowCount()) continue;
                    try {
                        $ok=$channel==='sms' ? SmsManager::send($u['mobile'],$text,'visit_reminder')['ok'] : $client->sendMessage($u[$channel.'_chat_id'],$text);
                    } catch (\Throwable) { $ok=false; }
                    $result=$ok?'accepted':'failed';
                    DB::update('visit_reminders',['result'=>$result],'plan_id=? AND planned_date=? AND inspector_id=? AND user_id=? AND channel=?',$args);
                    $counts[$result]++;
                }
            }
        }
        return $counts;
    }
}
