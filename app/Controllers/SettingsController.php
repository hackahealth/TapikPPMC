<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Settings;
use App\Core\View;
use App\Sms\SmsManager;

final class SettingsController
{
    public function index(): void
    {
        Auth::require('admin');
        $smsLog = DB::all('SELECT * FROM sms_log ORDER BY id DESC LIMIT 15');
        View::render('settings/index', ['title' => 'تنظیمات', 'smsLog' => $smsLog, 'reportApprovers' => \App\Services\ReportService::approverOptions()]);
    }

    public function smsCredit(): void
    {
        Auth::require('admin');
        header('Cache-Control: private, no-store');
        session_write_close();
        try {
            $result = SmsManager::driver('smsir')->lookup('credit');
        } catch (\Throwable $e) {
            $result = [];
        }
        if (empty($result['ok']) || !is_numeric($result['credit'] ?? null)) {
            json_out(['ok' => false], 502);
        }
        json_out(['ok' => true, 'credit' => (float)$result['credit']]);
    }

    public function save(): void
    {
        Auth::require('admin');
        $changed = [];
        if (isset($_POST['report_approver_user_id'])) {
            $raw = (string)post('report_approver_user_id');
            if ($raw !== '' && (!ctype_digit($raw) || !DB::value('SELECT COUNT(*) FROM users WHERE id=? AND is_active=1 AND role IN ("admin","controller")', [(int)$raw]))) {
                flash('danger','تأییدکننده باید کاربر فعال مدیر یا کنترلر باشد.'); redirect('settings#reports');
            }
            if ($raw !== (string)Settings::get('report_approver_user_id','')) { Settings::set('report_approver_user_id',$raw); $changed[]='report_approver_user_id'; }
        }
        foreach (['site_name', 'org_name', 'employer_name', 'map_tile_url', 'map_center', 'sms_signature'] as $k) {
            $v = (string)post($k, '');
            if ($v !== (string)Settings::get($k, '')) {
                Settings::set($k, $v);
                $changed[] = $k;
            }
        }
        foreach (['sms_driver', 'sms_backup_driver'] as $k) {
            $v = (string)post($k, '');
            $v = isset(SmsManager::DRIVERS[$v]) ? $v : '';
            if ($v !== (string)Settings::get($k, '')) {
                Settings::set($k, $v);
                $changed[] = $k;
            }
        }
        foreach (SmsManager::DRIVERS as $key => $cls) {
            $cur = Settings::json('sms_cfg_' . $key);
            $new = $cur;
            foreach ($cls::fields() as $f => [, $type]) {
                $v = (string)($_POST['sms'][$key][$f] ?? '');
                if ($key === 'smsir' && $f === 'template_id') {
                    if (isset($_POST['sms'][$key][$f]) && trim($v) !== (SmsManager::config($key)[$f] ?? '')) {
                        Settings::set('smsir_template_id', latin_digits(trim($v)));
                        $changed[] = 'smsir_template_id';
                    }
                    continue;
                }
                if ($type === 'password' && $v === '') {
                    continue; // keep existing secret when left blank
                }
                if (trim($v) === '') unset($new[$f]);
                else $new[$f] = trim($v);
            }
            if ($new !== $cur) {
                Settings::set('sms_cfg_' . $key, json_encode($new, JSON_UNESCAPED_UNICODE));
                $changed[] = 'sms_cfg_' . $key;
            }
        }
        $text = ['bale_bot_username', 'telegram_bot_username', 'bale_api_base', 'telegram_api_base', 'telegram_webhook_relay', 'worker_url',
            'ai_provider', 'ai_model', 'cdse_client_id', 'cdse_proxy', 'visit_daily_capacity', 'holidays', 'report_preparer', 'report_font', 'audio_ai_model'];
        $secret = ['bale_token', 'telegram_token', 'worker_secret', 'ai_key', 'cdse_client_secret', 'audio_ai_key'];
        $flags = ['otp_required', 'telegram_via_worker', 'ai_via_worker', 'cdse_via_worker', 'visit_auto', 'audio_auto_report'];
        foreach ($text as $k) {
            $v = trim((string)post($k, ''));
            if (in_array($k, ['visit_daily_capacity'], true)) $v = latin_digits($v);
            if ($v !== (string)Settings::get($k, '')) { Settings::set($k, $v); $changed[] = $k; }
        }
        foreach ($secret as $k) {
            $v = trim((string)post($k, ''));
            if ($v === '') continue;
            if ($v === '-') $v = '';
            if ($v !== (string)Settings::get($k, '')) { Settings::set($k, $v); $changed[] = $k; }
        }
        if (isset($_POST['_flags'])) {
            foreach ($flags as $k) {
                $v = post($k) ? '1' : '0';
                if ($v !== (string)Settings::get($k, in_array($k, ['otp_required', 'visit_auto', 'audio_auto_report'], true) ? '1' : '0')) { Settings::set($k, $v); $changed[] = $k; }
            }
        }
        if (array_intersect(['audio_ai_key', 'audio_ai_model'], $changed)) Settings::set('audio_model_auto_at', null);
        if (array_intersect(['ai_provider', 'ai_key'], $changed)) {
            Settings::set('ai_model_auto_anthropic_at', null);
            Settings::set('ai_model_auto_gemini_at', null);
        }
        if ($changed) {
            AuditLog::write('settings.update', 'settings', null, ['keys' => $changed]);
        }
        flash('success', 'تنظیمات ذخیره شد.');
        redirect('settings');
    }

    public function aiTest(): void
    {
        Auth::require('admin');
        try {
            $models = \App\Services\AiClient::models();
            $m = \App\Services\AiClient::model();
            $t = \App\Services\AiClient::complete('پاسخ را فقط در یک جمله فارسی بنویس.', 'این یک آزمون اتصال است؛ بنویس «اتصال برقرار است».', 50);
            flash('success', 'اتصال برقرار شد. مدل: ' . $m . ' — پاسخ: ' . $t . ' — مدل‌های در دسترس: ' . implode('، ', array_slice($models, 0, 8)));
        } catch (\Throwable $e) {
            flash('danger', $e->getMessage());
        }
        redirect('settings#ai');
    }

    public function smsTest(): void
    {
        $u = Auth::require('admin');
        $to = normalize_mobile(post('mobile') ?: $u['mobile']);
        $otp = post('test_mode') === 'otp' ? (string)random_int(100000, 999999) : null;
        $r = $otp !== null
            ? SmsManager::send($to, "کد آزمایشی: $otp", 'otp_test', $otp)
            : SmsManager::send($to, 'پیامک آزمایشی ' . Settings::siteName(), 'test');
        AuditLog::write('sms.test', 'settings', null, ['to' => $to, 'ok' => $r['ok']]);
        flash($r['ok'] ? 'success' : 'danger', $r['ok'] ? 'درخواست آزمایشی پذیرفته شد (' . ($r['driver'] ?? '') . ').' : 'ارسال ناموفق: ' . $r['message']);
        redirect('settings#sms');
    }
}
