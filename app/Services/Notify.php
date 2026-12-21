<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Sms\SmsManager;

/** Sends a short notice to a user over their linked bot chat(s), falling back to SMS. */
final class Notify
{
    public static function user(int $userId, string $text, bool $smsFallback = true): void
    {
        $u = DB::one('SELECT * FROM users WHERE id = ? AND is_active = 1', [$userId]);
        if (!$u) {
            return;
        }
        $sent = false;
        foreach (['bale' => 'bale_chat_id', 'telegram' => 'telegram_chat_id'] as $pf => $col) {
            if (!empty($u[$col]) && Bot\BotAccess::allowed($u, $pf)) {
                try {
                    $sent = Bot\BotClient::for($pf)?->sendMessage($u[$col], $text) || $sent;
                } catch (\Throwable $e) {
                    error_log('notify bot: ' . $e->getMessage());
                }
            }
        }
        if (!$sent && $smsFallback && $u['mobile']) {
            SmsManager::send($u['mobile'], $text, 'notify');
        }
    }

    public static function role(array $roles, string $text, bool $sms = false): void
    {
        $in = implode(',', array_fill(0, count($roles), '?'));
        foreach (DB::all("SELECT id FROM users WHERE is_active = 1 AND role IN ($in)", $roles) as $r) {
            self::user((int)$r['id'], $text, $sms);
        }
    }

    public static function projectApplicants(int $projectId, string $text): void
    {
        foreach (DB::all("SELECT u.id FROM project_members m JOIN users u ON u.id = m.user_id WHERE m.project_id = ? AND u.role = 'applicant'", [$projectId]) as $r) {
            self::user((int)$r['id'], $text);
        }
    }
}
