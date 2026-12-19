<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Core\Settings;
use App\Services\Bot\BotClient;
use App\Services\Bot\BotHandler;

final class BotController
{
    /** Webhook endpoint (Bale directly; Telegram directly or relayed through the Cloudflare Worker). */
    public function webhook(string $platform, string $secret): void
    {
        if (!hash_equals((string)Settings::get('bot_secret'), $secret)) {
            http_response_code(403);
            exit;
        }
        $bot = BotClient::for($platform);
        if (!$bot) {
            http_response_code(404);
            exit;
        }
        $update = json_decode((string)file_get_contents('php://input'), true);
        // answer fast; the platform retries on slow responses
        ignore_user_abort(true);
        header('Content-Type: application/json');
        echo '{"ok":true}';
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        if (is_array($update)) {
            $uid = (string)($update['update_id'] ?? '');
            $key = 'bot_last_' . $platform;
            if ($uid !== '' && Settings::get($key) === $uid) exit; // duplicate delivery
            if ($uid !== '') Settings::set($key, $uid);
            try {
                (new BotHandler($bot))->handle($update);
            } catch (\Throwable $e) {
                error_log('bot: ' . $e);
            }
        }
        exit;
    }

    public function linkCode(): void
    {
        $u = Auth::require();
        DB::run('DELETE FROM bot_links WHERE user_id = ? OR expires_at < ?', [$u['id'], now_utc()]);
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        DB::insert('bot_links', ['user_id' => $u['id'], 'code' => $code, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 1800), 'created_at' => now_utc()]);
        $_SESSION['bot_code'] = $code;
        redirect('profile#bot');
    }

    public function unlink(): void
    {
        $u = Auth::require();
        $pf = post('platform') === 'telegram' ? 'telegram_chat_id' : 'bale_chat_id';
        DB::update('users', [$pf => null], 'id = ?', [$u['id']]);
        AuditLog::write('bot.unlink', 'user', (int)$u['id'], ['platform' => $pf]);
        redirect('profile#bot');
    }

    public function setWebhook(): void
    {
        Auth::require('admin');
        $pf = post('platform') === 'telegram' ? 'telegram' : 'bale';
        $bot = BotClient::for($pf);
        if (!$bot) {
            flash('danger', 'توکن ربات ثبت نشده است.');
            redirect('settings#bot');
        }
        $r = self::registerWebhook($bot);
        flash(($r['ok'] ?? false) ? 'success' : 'danger', ($r['ok'] ?? false) ? 'وب‌هوک ربات ثبت شد.' : 'خطا: ' . ($r['description'] ?? 'نامشخص'));
        redirect('settings#bot');
    }

    /** Register this site's webhook for a bot (creates the bot secret if missing). */
    public static function registerWebhook(BotClient $bot): array
    {
        if (!Settings::get('bot_secret')) Settings::set('bot_secret', bin2hex(random_bytes(16)));
        $pf = $bot->platform;
        $url = rtrim((string)Config::get('app.url'), '/') . '/bot/' . $pf . '/' . Settings::get('bot_secret');
        if ($pf === 'telegram' && ($relay = Settings::get('telegram_webhook_relay'))) {
            $url = rtrim($relay, '/') . '?target=' . rawurlencode($url);
        } elseif ($pf === 'telegram' && \App\Services\Relay::enabled('telegram_via_worker')) {
            $url = \App\Services\Relay::telegramWebhook($url);
        }
        return $bot->setWebhook($url);
    }
}
