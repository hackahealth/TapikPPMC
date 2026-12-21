<?php
declare(strict_types=1);
namespace App\Services\Bot;
use App\Core\DB;
use App\Core\AuditLog;

final class Members
{
    public static function rows(): array
    {
        $rows=[];
        foreach (DB::all('SELECT * FROM users WHERE bale_chat_id IS NOT NULL OR telegram_chat_id IS NOT NULL OR bale_blocked=1 OR telegram_blocked=1 ORDER BY full_name') as $u) {
            foreach (['bale'=>'بله','telegram'=>'تلگرام'] as $pf=>$title) {
                if (!$u[$pf.'_chat_id'] && !$u[$pf.'_blocked']) continue;
                $key=$pf.'-'.$u['id'];
                $rows[$key]=['name'=>$u['full_name'],'role'=>$u['role'],'mobile'=>$u['mobile'],'platform'=>$title,
                    'blocked'=>(bool)$u[$pf.'_blocked'],'ready'=>BotAccess::allowed($u,$pf)];
            }
        }
        return $rows;
    }

    public static function act(int $actor,string $key,string $action,string $text=''): bool
    {
        if (!preg_match('/^(bale|telegram)-([1-9]\d*)$/D',$key,$m)) return false;
        [, $pf,$uid]=$m;
        $u=DB::one('SELECT * FROM users WHERE id=?',[$uid]);
        if (!$u || (!$u[$pf.'_chat_id'] && !$u[$pf.'_blocked'])) return false;
        if ($action==='message') {
            if (!BotAccess::allowed($u,$pf) || trim($text)==='' || mb_strlen($text)>3500) return false;
            $ok=BotClient::for($pf)?->sendMessage($u[$pf.'_chat_id'],"پیام مدیریت تاپیک\n".$text) ?? false;
        } elseif (in_array($action,['block','unblock'],true) && (int)$uid!==$actor) {
            DB::update('users',[$pf.'_blocked'=>(int)($action==='block'),$pf.'_verified'=>null],'id=?',[$uid]);
            DB::run('DELETE FROM bot_state WHERE platform=? AND user_id=?',[$pf,$uid]);
            $ok=true;
        } else return false;
        AuditLog::write('bot.'.$action,'user',$uid,['platform'=>$pf,'ok'=>$ok],$actor);
        return $ok;
    }
}
