<?php
declare(strict_types=1);
namespace App\Services\Bot;

use App\Core\DB;
use App\Core\AuditLog;
use App\Services\Otp;

final class BotAccess
{
    public static function signature(array $user, string $platform): string
    {
        return hash('sha256', implode('|', [$platform, $user['id'], $user['role'], $user['session_version'],
            normalize_mobile($user['mobile']), $user[$platform.'_chat_id']]));
    }

    public static function allowed(array $user, string $platform): bool
    {
        return $user['is_active'] && !$user[$platform.'_blocked'] && $user[$platform.'_chat_id']
            && hash_equals(self::signature($user, $platform), (string)$user[$platform.'_verified']);
    }

    public static function accounts(string $mobile): array
    {
        return array_values(array_filter(DB::all("SELECT id,role,mobile,is_active,bale_blocked,telegram_blocked FROM users WHERE mobile IS NOT NULL AND mobile <> ''"),
            fn($u) => normalize_mobile($u['mobile']) === $mobile));
    }

    public static function login(BotClient $bot, string $chat, array $msg, array $state): void
    {
        $pf = $bot->platform;
        $text = latin_digits(trim((string)($msg['text'] ?? '')));
        $keyboard = ['keyboard'=>[[['text'=>'اشتراک شماره خودم','request_contact'=>true]]], 'resize_keyboard'=>true];
        $contact = $msg['contact'] ?? [];
        if ($contact) {
            $mobile = normalize_mobile($contact['phone_number'] ?? '');
            if (!self::ownContact($msg) || !preg_match('/^09\d{9}$/D', $mobile)) {
                $bot->sendMessage($chat, 'از دکمه اشتراک شماره خودتان استفاده کنید.', $keyboard);
                return;
            }
            $users = self::accounts($mobile);
            $u = $users[0] ?? null;
            if (count($users) !== 1 || !$u['is_active'] || $u[$pf.'_blocked'] ||
                DB::value("SELECT id FROM users WHERE {$pf}_chat_id=? AND id<>?", [$chat,$u['id']])) {
                $bot->sendMessage($chat, 'اتصال ممکن نیست. شماره و دسترسی را با مدیر بررسی کنید.');
                return;
            }
            $ref = bin2hex(random_bytes(16));
            $result = Otp::send($mobile, 'bot_login', $pf, $ref, (int)$u['id'], 'ورود به تاپیک');
            if (!$result['ok']) {
                $bot->sendMessage($chat, 'ارسال کد انجام نشد. کمی بعد دوباره تلاش کنید.', $keyboard);
                return;
            }
            DB::run("REPLACE INTO bot_state (platform,chat_id,user_id,state,data,updated_at) VALUES (?,?,?,'login',?,?)",
                [$pf,$chat,$u['id'],json_encode(['ref'=>$ref,'mobile'=>$mobile,'role'=>$u['role']]),now_utc()]);
            $bot->sendMessage($chat, 'کد شش رقمی پیامک را تا ۱۰ دقیقه همین‌جا وارد کنید.', ['remove_keyboard'=>true]);
            return;
        }
        if ($state['state'] !== 'login' || !preg_match('/^\d{6}$/D',$text)) {
            $bot->sendMessage($chat,'برای ورود به تاپیک شماره ثبت‌شده خودتان را با دکمه زیر به اشتراک بگذارید.', $keyboard);
            return;
        }
        $d = json_decode($state['data'],true);
        $ok = DB::tx(function () use ($pf,$chat,$state,$d,$text) {
            $u = DB::one('SELECT * FROM users WHERE id=? FOR UPDATE',[$state['user_id']]);
            if (!$u || !$u['is_active'] || $u[$pf.'_blocked'] || $u['role'] !== $d['role']
                || normalize_mobile($u['mobile']) !== $d['mobile']
                || !DB::value("SELECT 1 FROM bot_state WHERE platform=? AND chat_id=? AND state='login' AND data=? FOR UPDATE",[$pf,$chat,$state['data']])
                || DB::value("SELECT id FROM users WHERE {$pf}_chat_id=? AND id<>?",[$chat,$u['id']])
                || !Otp::verify('bot_login',$pf,$d['ref'],$text)) return false;
            $u[$pf.'_chat_id']=$chat;
            DB::update('users',[$pf.'_chat_id'=>$chat,$pf.'_verified'=>self::signature($u,$pf)],'id=?',[$u['id']]);
            DB::run("DELETE FROM bot_state WHERE platform=? AND (chat_id=? OR user_id=?)",[$pf,$chat,$u['id']]);
            return true;
        });
        if (!$ok) {
            $bot->sendMessage($chat,'کد معتبر نیست یا منقضی شده. برای دریافت کد تازه /start را بزنید.');
            return;
        }
        AuditLog::write('bot.login','user',$state['user_id'],['platform'=>$pf],(int)$state['user_id']);
        $bot->sendMessage($chat,'ورود موفق بود. برای خروج /logout را بفرستید.',BotClient::mainKeyboard($d['role']));
    }

    public static function ownContact(array $msg): bool
    {
        return isset($msg['from']['id'],$msg['contact']['user_id'])
            && (string)$msg['from']['id'] === (string)$msg['contact']['user_id']
            && !isset($msg['forward_date']) && !isset($msg['forward_origin']) && !isset($msg['forward_from']);
    }

    public static function projects(int $uid): array
    {
        return DB::all("SELECT p.*, m.user_id AS owner_member FROM projects p
            LEFT JOIN project_members m ON m.project_id=p.id AND m.user_id=?
            WHERE m.user_id IS NOT NULL OR EXISTS (
                SELECT 1 FROM project_liaisons l JOIN users u ON u.id=l.user_id
                JOIN project_members pm ON pm.project_id=l.project_id AND pm.user_id=l.owner_id
                JOIN users o ON o.id=l.owner_id
                WHERE l.project_id=p.id AND l.user_id=? AND l.mobile=u.mobile AND o.role='applicant' AND o.is_active=1
            ) ORDER BY p.row_no,p.id",[$uid,$uid]);
    }

    public static function delegate(int $pid,int $owner,string $mobile): bool
    {
        $ok = DB::tx(function () use ($pid,$owner,$mobile) {
            if (!DB::value("SELECT m.user_id FROM project_members m JOIN users u ON u.id=m.user_id
                WHERE m.project_id=? AND m.user_id=? AND u.role='applicant' AND u.is_active=1 FOR UPDATE",[$pid,$owner])) return false;
            if ($mobile === '') {
                DB::run('DELETE FROM project_liaisons WHERE project_id=?',[$pid]);
                return true;
            }
            if (!preg_match('/^09\d{9}$/D',$mobile)) return false;
            $users=self::accounts($mobile);
            if (!$users) {
                $id=DB::insert('users',['username'=>'liaison_'.bin2hex(random_bytes(10)), 'full_name'=>'رابط '.substr($mobile,-4),
                    'mobile'=>$mobile,'role'=>'applicant','password_hash'=>password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT),'created_at'=>now_utc()]);
            } else {
                $u=$users[0];
                if (count($users)!==1 || !$u['is_active'] || $u['role']!=='applicant' || (int)$u['id']===$owner) return false;
                $id=$u['id'];
                $mobile=$u['mobile'];
            }
            DB::run('REPLACE INTO project_liaisons (project_id,owner_id,user_id,mobile,created_at) VALUES (?,?,?,?,?)',[$pid,$owner,$id,$mobile,now_utc()]);
            return true;
        });
        if ($ok) AuditLog::write($mobile ? 'liaison.set':'liaison.remove','project',$pid,[],$owner);
        return $ok;
    }
}
