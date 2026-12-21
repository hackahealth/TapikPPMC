<?php
declare(strict_types=1);

namespace App\Services\Bot;

use App\Core\Settings;

/** Telegram-compatible Bot API client (Bale uses the same API at tapi.bale.ai). */
final class BotClient
{
    public function __construct(public readonly string $platform, private string $token, private string $base)
    {
        $this->base = rtrim($base, '/');
    }

    public static function for(string $platform): ?self
    {
        if ($platform === 'bale') {
            $t = (string)Settings::get('bale_token');
            return $t ? new self('bale', $t, Settings::get('bale_api_base') ?: 'https://tapi.bale.ai') : null;
        }
        if ($platform === 'telegram') {
            $t = (string)Settings::get('telegram_token');
            return $t ? new self('telegram', $t, Settings::get('telegram_api_base') ?: \App\Services\Relay::url('https://api.telegram.org', 'telegram_via_worker')) : null;
        }
        return null;
    }

    public function call(string $method, array $params = [], int $timeout = 20): array
    {
        $ch = curl_init($this->base . '/bot' . $this->token . '/' . $method);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($params, JSON_UNESCAPED_UNICODE)]);
        $r = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        $j = is_string($r) ? json_decode($r, true) : null;
        if (!is_array($j)) {
            return ['ok' => false, 'description' => $err ?: 'no response'];
        }
        return $j;
    }

    public function sendMessage(string $chatId, string $text, ?array $keyboard = null): bool
    {
        $p = ['chat_id' => $chatId, 'text' => mb_substr($text, 0, 4000)];
        if ($keyboard !== null) $p['reply_markup'] = $keyboard;
        return (bool)($this->call('sendMessage', $p)['ok'] ?? false);
    }

    /** Download a file sent to the bot into a temp path. */
    public function download(string $fileId): ?string
    {
        $r = $this->call('getFile', ['file_id' => $fileId]);
        $path = $r['result']['file_path'] ?? null;
        if (!$path) return null;
        $url = str_starts_with($path, 'http') ? $path : $this->base . '/file/bot' . $this->token . '/' . $path;
        $tmp = tempnam(APP_ROOT . '/storage/tmp', 'bot');
        $fh = fopen($tmp, 'wb');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 120, CURLOPT_FOLLOWLOCATION => true]);
        $ok = curl_exec($ch) && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
        fclose($fh);
        if (!$ok) {
            @unlink($tmp);
            return null;
        }
        return $tmp;
    }

    public function setWebhook(string $url): array
    {
        return $this->call('setWebhook', ['url' => $url, 'allowed_updates' => ['message', 'edited_message']]);
    }

    public static function mainKeyboard(string $role): array
    {
        $rows = [[['text'=>'نیروگاه‌ها'],['text'=>'تقویم بازدید']]];
        if ($role==='admin') $rows[]=[['text'=>'اعضای ربات']];
        if (in_array($role, ['inspector', 'admin', 'controller'], true)) {
            $rows[] = [['text' => '📍 ثبت حضور در نیروگاه', 'request_location' => true]];
            $rows[] = [['text'=>'صورت‌جلسه بازدید']];
            $rows[] = [['text' => '📋 چک‌لیست'], ['text' => '🗓 برنامه بازدید']];
            $rows[] = [['text' => '✅ پایان بازدید'], ['text' => '📊 وضعیت پروژه‌ها']];
        } elseif ($role === 'applicant') {
            return self::applicantKeyboard('');
        } else {
            $rows[] = [['text' => '📊 وضعیت پروژه‌ها']];
        }
        return ['keyboard' => $rows, 'resize_keyboard' => true];
    }

    public static function applicantKeyboard(string $state): array
    {
        $rows = match ($state) {
            'ap_files' => [[['text' => '📤 ارسال برای بررسی']], [['text' => '❌ انصراف'],['text'=>'نیروگاه‌ها']]],
            'ap_info' => [[['text' => '❌ پایان ارسال'],['text'=>'نیروگاه‌ها']]],
            'ap_project', 'ap_doc', 'ap_wbs', 'ap_title' => [[['text' => '❌ انصراف']]],
            default => [[['text'=>'نیروگاه‌ها'],['text'=>'تقویم بازدید']],[['text' => '📄 ارسال مدرک'], ['text' => '🖼 اطلاعات پروژه']], [['text' => '📊 وضعیت پروژه‌ها']]],
        };
        return ['keyboard' => $rows, 'resize_keyboard' => true];
    }
}
