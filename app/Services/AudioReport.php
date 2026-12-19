<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\DB;
use App\Core\Settings;

/**
 * Voice report → written visit report. Gemini listens to the audio (Claude's API has no audio input),
 * writes the transcript, a summary and checklist findings. Everything is saved as a draft on the visit;
 * nothing counts until an admin/controller reviews the visit.
 */
final class AudioReport
{
    public const MAX_BYTES = 19 * 1024 * 1024; // Gemini inline request limit is 20 MB

    public static function key(): string
    {
        $k = trim((string)Settings::get('audio_ai_key'));
        if ($k === '' && AiClient::provider() === 'gemini') $k = (string)Settings::get('ai_key');
        return $k;
    }

    public static function configured(): bool
    {
        return self::key() !== '';
    }

    public static function autoEnabled(): bool
    {
        return self::configured() && Settings::get('audio_auto_report', '1') === '1';
    }

    private static function model(): string
    {
        $m = trim((string)Settings::get('audio_ai_model'));
        if ($m !== '') return $m;
        if (($c = Settings::get('audio_model_auto')) && Settings::get('audio_model_auto_at') > gmdate('Y-m-d', strtotime('-7 days'))) return $c;
        $j = self::http('GET', '/v1beta/models?pageSize=200&key=' . urlencode(self::key()), null, 30);
        $pick = '';
        foreach ($j['models'] ?? [] as $x) {
            $id = substr((string)$x['name'], 7);
            if (!in_array('generateContent', $x['supportedGenerationMethods'] ?? [], true)) continue;
            if (!str_contains($id, 'flash') || preg_match('/lite|image|tts|live|audio|embed|thinking|exp|preview/', $id)) continue;
            if ($pick === '' || strnatcmp($id, $pick) > 0) $pick = $id;
        }
        if ($pick === '') $pick = 'gemini-2.5-flash';
        Settings::set('audio_model_auto', $pick);
        Settings::set('audio_model_auto_at', gmdate('Y-m-d'));
        return $pick;
    }

    private static function http(string $method, string $path, ?array $body, int $timeout = 300): array
    {
        $url = Relay::url('https://generativelanguage.googleapis.com', 'ai_via_worker') . $path;
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new \RuntimeException('اتصال به Gemini برقرار نشد: ' . $err);
        $j = json_decode((string)$res, true);
        if ($code >= 400 || !is_array($j)) {
            throw new \RuntimeException('خطای Gemini (' . $code . '): ' . (is_array($j) ? ($j['error']['message'] ?? '') : mb_substr((string)$res, 0, 200)));
        }
        return $j;
    }

    private static function mime(string $path, string $name): string
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $map = ['ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'mp3' => 'audio/mp3', 'm4a' => 'audio/aac', 'aac' => 'audio/aac',
            'wav' => 'audio/wav', 'flac' => 'audio/flac', 'webm' => 'audio/webm', 'weba' => 'audio/webm', 'amr' => 'audio/amr', 'mp4' => 'audio/mp4'];
        if (isset($map[$ext])) return $map[$ext];
        $m = function_exists('mime_content_type') ? (string)@mime_content_type($path) : '';
        return str_starts_with($m, 'audio/') ? $m : 'audio/ogg';
    }

    /** Listen to an audio item of a visit, store the transcript and write the draft report. */
    public static function process(int $mediaId, ?int $userId = null, bool $apply = true): array
    {
        $m = DB::one('SELECT * FROM visit_media WHERE id = ? AND type = "audio"', [$mediaId]) ?? throw new \RuntimeException('فایل صوتی پیدا نشد.');
        if (!self::configured()) throw new \RuntimeException('کلید Gemini برای تحلیل صدا در تنظیمات (بخش هوش مصنوعی) ثبت نشده است.');
        $path = FileStore::path((string)$m['stored_path']);
        if (!is_file($path)) throw new \RuntimeException('فایل صوتی روی سرور نیست.');
        if (filesize($path) > self::MAX_BYTES) throw new \RuntimeException('فایل صوتی بیش از ۱۹ مگابایت است؛ آن را کوتاه‌تر ضبط کنید.');
        DB::update('visit_media', ['ai_status' => 'running', 'ai_error' => null], 'id = ?', [$mediaId]);
        try {
            $v = $m['visit_id'] ? DB::one('SELECT v.*, p.code, p.name, p.capacity_mw, p.status AS pstatus FROM visits v JOIN projects p ON p.id = v.project_id WHERE v.id = ?', [$m['visit_id']]) : null;
            $p = $v ?? DB::one('SELECT id AS project_id, code, name, capacity_mw, status AS pstatus FROM projects WHERE id = ?', [$m['project_id']]);
            $checks = $v ? DB::all('SELECT wbs_code, text FROM visit_checks WHERE visit_id = ? ORDER BY wbs_code, id', [$v['id']]) : [];
            $wbs = DB::all('SELECT code, title FROM wbs_items WHERE is_leaf = 1 ORDER BY sort_order');
            $prompt = "این فایل صوتی گزارش شفاهی بازرس از بازدید میدانی نیروگاه خورشیدی «{$p['name']}» (کد {$p['code']}، ظرفیت {$p['capacity_mw']} مگاوات) است.\n"
                . "۱) متن کامل گفته‌ها را به فارسی و بدون تغییر محتوا بنویس (transcript).\n"
                . "۲) گزارش نهایی بازدید را به نثر رسمی و فشرده فارسی بنویس (summary): وضعیت کارگاه، پیشرفت هر بخش، مشکلات و اقدامات لازم. فقط آنچه در صدا گفته شده؛ چیزی اضافه نکن.\n"
                . "۳) برای هر بند WBS که در صدا درباره‌اش حرف زده شده یک مورد در checks بگذار: wbs (کد از فهرست زیر)، result (ok یا nok یا na)، progress (درصد پیشرفت مشاهده‌شده اگر گفته شد، وگرنه null)، note (یادداشت کوتاه).\n"
                . "۴) issues: فهرست مشکلات و هشدارها.\n\nبندهای WBS:\n";
            foreach ($wbs as $w) $prompt .= $w['code'] . ' ' . $w['title'] . "\n";
            if ($checks) {
                $prompt .= "\nچک‌لیست این بازدید:\n";
                foreach ($checks as $c) $prompt .= $c['wbs_code'] . ' — ' . $c['text'] . "\n";
            }
            if ($m['body']) $prompt .= "\nتوضیح همراه فایل: " . $m['body'] . "\n";
            $j = self::http('POST', '/v1beta/models/' . rawurlencode(self::model()) . ':generateContent?key=' . urlencode(self::key()), [
                'contents' => [['role' => 'user', 'parts' => [
                    ['inline_data' => ['mime_type' => self::mime($path, (string)$m['original_name']), 'data' => base64_encode((string)file_get_contents($path))]],
                    ['text' => $prompt],
                ]]],
                'generationConfig' => ['temperature' => 0.2, 'maxOutputTokens' => 8192, 'responseMimeType' => 'application/json',
                    'responseSchema' => ['type' => 'OBJECT', 'properties' => [
                        'transcript' => ['type' => 'STRING'], 'summary' => ['type' => 'STRING'],
                        'checks' => ['type' => 'ARRAY', 'items' => ['type' => 'OBJECT', 'properties' => [
                            'wbs' => ['type' => 'STRING'], 'result' => ['type' => 'STRING', 'enum' => ['ok', 'nok', 'na']],
                            'progress' => ['type' => 'NUMBER', 'nullable' => true], 'note' => ['type' => 'STRING']], 'required' => ['wbs', 'result']]],
                        'issues' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']]], 'required' => ['transcript', 'summary']]],
            ]);
            $t = '';
            foreach ($j['candidates'][0]['content']['parts'] ?? [] as $part) $t .= $part['text'] ?? '';
            $r = json_decode(trim($t), true);
            if (!is_array($r) || !isset($r['transcript'])) throw new \RuntimeException('پاسخ Gemini قابل خواندن نبود.');
        } catch (\Throwable $e) {
            DB::update('visit_media', ['ai_status' => 'error', 'ai_error' => mb_substr($e->getMessage(), 0, 250)], 'id = ?', [$mediaId]);
            throw $e;
        }
        DB::update('visit_media', ['transcript' => (string)$r['transcript'], 'ai_status' => 'done', 'ai_error' => null], 'id = ?', [$mediaId]);
        $applied = $apply && $v ? self::apply($v, $r, $mediaId) : [];
        AuditLog::write('visit.audio_report', 'visit', $v ? (int)$v['id'] : null, ['media' => $mediaId, 'model' => self::model(), 'applied' => $applied], $userId);
        return ['media_id' => $mediaId, 'visit_id' => $v ? (int)$v['id'] : null, 'transcript' => $r['transcript'], 'summary' => $r['summary'] ?? '',
            'checks' => $r['checks'] ?? [], 'issues' => $r['issues'] ?? [], 'applied' => $applied];
    }

    /** Write the AI draft into the visit (summary + checklist), unless the visit is already approved. */
    public static function apply(array $v, array $r, ?int $mediaId = null): array
    {
        $v = DB::one('SELECT * FROM visits WHERE id = ?', [$v['id']]);
        if (!$v || in_array($v['status'], ['approved', 'rejected'], true)) return [];
        $done = [];
        $summary = trim((string)($r['summary'] ?? ''));
        if (!empty($r['issues'])) $summary .= "\n\nمشکلات و اقدامات لازم:\n- " . implode("\n- ", array_map('strval', (array)$r['issues']));
        if ($summary !== '') {
            $head = '— گزارش از صدا' . ($mediaId ? ' #' . $mediaId : '') . ' (پیش‌نویس هوش مصنوعی، تا بازبینی موقت) —';
            $cur = trim((string)$v['summary']);
            DB::update('visits', ['summary' => $cur === '' ? $head . "\n" . $summary : $cur . "\n\n" . $head . "\n" . $summary], 'id = ?', [$v['id']]);
            $done[] = 'summary';
        }
        foreach ((array)($r['checks'] ?? []) as $c) {
            $code = (string)($c['wbs'] ?? '');
            if ($code === '') continue;
            $row = DB::one('SELECT id FROM visit_checks WHERE visit_id = ? AND wbs_code = ? ORDER BY id LIMIT 1', [$v['id'], $code]);
            $set = ['result' => in_array($c['result'] ?? '', ['ok', 'nok', 'na'], true) ? $c['result'] : 'na', 'note' => mb_substr('[AI] ' . (string)($c['note'] ?? ''), 0, 500)];
            if (isset($c['progress']) && is_numeric($c['progress'])) $set['observed_progress'] = max(0, min(100, (float)$c['progress']));
            if ($row) {
                DB::update('visit_checks', $set, 'id = ?', [$row['id']]);
            } elseif (DB::value('SELECT 1 FROM wbs_items WHERE code = ?', [$code])) {
                DB::insert('visit_checks', $set + ['visit_id' => $v['id'], 'checklist_item_id' => null, 'wbs_code' => $code, 'text' => 'از گزارش صوتی']);
            } else {
                continue;
            }
            $done[] = $code;
        }
        return $done;
    }
}
