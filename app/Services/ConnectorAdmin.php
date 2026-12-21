<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\DB;
use App\Core\Settings;
use App\Sms\SmsManager;

/** Called only after ApiController::staff('admin') checks the write scope and role. */
final class ConnectorAdmin
{
    public static function run(array $admin, array $args): array
    {
        $op = $args['action'] ?? '';
        $limit = max(1, min(100, (int)($args['limit'] ?? 20)));
        $id = (int)($args['id'] ?? 0);
        switch ($op) {
            case 'list_backups':
                return ['backups' => DB::all("SELECT id,kind,size,status,files_count,created_at FROM backups ORDER BY id DESC LIMIT $limit")];
            case 'run_backup':
                if (($args['confirm'] ?? false) !== true) break;
                $backup = BackupService::run('manual');
                return array_intersect_key($backup, array_flip(['ok','id','status','size']));
            case 'list_activity':
                return ['events' => DB::all("SELECT id,user_id,action,entity,entity_id,created_at FROM activity_log ORDER BY id DESC LIMIT $limit")];
            case 'verify_activity':
                return AuditLog::verify();
            case 'ai_models':
                return ['model' => AiClient::model(), 'models' => AiClient::models()];
            case 'sms_status':
                $panel = SmsManager::driver('smsir');
                $cfg = SmsManager::config('smsir');
                return ['primary' => Settings::get('sms_driver'), 'backup' => Settings::get('sms_backup_driver'),
                    'otp_enabled' => Otp::enabled(), 'template_id' => $cfg['template_id'],
                    'parameter' => ($cfg['parameter'] ?? '') ?: 'CODE', 'line' => $cfg['line'] ?? '',
                    'smsir_bulk_problem' => $panel->problem(false), 'smsir_otp_problem' => $panel->problem(true)];
            case 'sms_history':
                $rows = DB::all("SELECT id,driver,purpose,ok,ref,created_at FROM sms_log ORDER BY id DESC LIMIT $limit");
                return ['messages' => $rows];
            case 'sms_credit':
            case 'sms_lines':
                return SmsManager::driver('smsir')->lookup($op === 'sms_credit' ? 'credit' : 'line');
            case 'sms_delivery':
                $row = DB::one("SELECT purpose,ref FROM sms_log WHERE id=? AND driver='smsir' AND ok=1", [$id]);
                if (!$row || !preg_match('/^[a-zA-Z0-9-]{1,80}$/D', (string)$row['ref'])) break;
                $path = in_array($row['purpose'], ['otp','otp_test'], true) ? 'send/' : 'send/pack/';
                return SmsManager::driver('smsir')->lookup($path . $row['ref']);
            case 'sms_configure':
                $cfg = Settings::json('sms_cfg_smsir');
                $changes = array_intersect_key($args, ['line'=>1, 'parameter'=>1, 'template_id'=>1]);
                if (!$changes || ($args['confirm'] ?? false) !== true) break;
                foreach ($changes as $key => $value) {
                    if (!is_string($value) || !preg_match($key === 'parameter' ? '/^[a-zA-Z0-9_]{1,50}$/D' : '/^[1-9][0-9]{0,17}$/D', $value)) {
                        return ['ok' => false, 'error' => 'invalid_' . $key];
                    }
                }
                DB::tx(function () use ($cfg, $changes) {
                    if (isset($changes['template_id'])) Settings::set('smsir_template_id', $changes['template_id']);
                    unset($changes['template_id']);
                    if ($changes) Settings::set('sms_cfg_smsir', json_encode(array_replace($cfg, $changes), JSON_THROW_ON_ERROR));
                });
                AuditLog::write('sms.configure', 'settings', null, ['keys' => array_keys($changes)]);
                return ['ok' => true, 'updated' => array_keys($changes)];
            case 'sms_test':
            case 'sms_test_otp':
            case 'sms_send':
                if (($args['confirm'] ?? false) !== true) break;
                $otp = $op === 'sms_test_otp';
                $custom = $op === 'sms_send';
                $purpose = $otp ? 'otp_test' : ($custom ? 'manual' : 'test');
                $recipient = $custom ? DB::one('SELECT id,mobile FROM users WHERE id=? AND is_active=1', [$id]) : $admin;
                $to = normalize_mobile($recipient['mobile'] ?? '');
                if (!preg_match('/^09[0-9]{9}$/D', $to)) return ['ok'=>false,'error'=>'invalid_mobile'];
                $text = $custom && is_string($args['text'] ?? null) ? trim($args['text']) : '';
                if ($custom && ($text === '' || mb_strlen($text) > 500)) return ['ok'=>false,'error'=>'invalid_text'];
                if (!Settings::get('sms_driver')) return ['ok'=>false,'error'=>'no_primary_driver'];
                if (DB::value('SELECT COUNT(*) FROM sms_log WHERE created_at > ? AND purpose = ? AND recipients = ?',
                    [gmdate('Y-m-d H:i:s', time() - 60), $purpose, $to])) return ['ok'=>false,'error'=>'retry_later'];
                $code = $otp ? (string)random_int(100000, 999999) : null;
                if (!$custom) $text = $otp ? "کد آزمایشی: $code" : 'پیامک آزمایشی سامانه تاپیک';
                $result = SmsManager::send($to, $text, $purpose, $code);
                AuditLog::write($op, 'user', $recipient['id'], ['via'=>'api','ok'=>$result['ok']]);
                return $result;
        }
        return ['ok'=>false, 'error'=>'invalid_action_or_arguments'];
    }
}
