<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * Text generation through Anthropic (Claude) or Google Gemini.
 * Calls go direct, or through the Cloudflare Worker relay when the host cannot reach the provider.
 * The model can be chosen in settings; when empty the newest model the key can use is picked automatically.
 */
final class AiClient
{
    public const PROVIDERS = ['anthropic' => 'Claude (Anthropic)', 'gemini' => 'Gemini (Google)'];

    public static function configured(): bool
    {
        return (string)Settings::get('ai_key') !== '';
    }

    public static function provider(): string
    {
        $p = (string)Settings::get('ai_provider', 'anthropic');
        return isset(self::PROVIDERS[$p]) ? $p : 'anthropic';
    }

    private static function base(string $provider): string
    {
        return Relay::url($provider === 'gemini' ? 'https://generativelanguage.googleapis.com' : 'https://api.anthropic.com', 'ai_via_worker');
    }

    private static function http(string $method, string $url, array $headers, ?array $body, int $timeout = 120): array
    {
        $ch = curl_init($url);
        $h = array_merge(['Content-Type: application/json'], $headers);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
            CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new \RuntimeException('اتصال به سرویس هوش مصنوعی برقرار نشد: ' . $err);
        $j = json_decode((string)$res, true);
        if ($code >= 400 || !is_array($j)) {
            $msg = is_array($j) ? ($j['error']['message'] ?? json_encode($j, JSON_UNESCAPED_UNICODE)) : mb_substr((string)$res, 0, 300);
            throw new \RuntimeException('خطای سرویس هوش مصنوعی (' . $code . '): ' . $msg);
        }
        return $j;
    }

    /** Models available to the configured key, newest first. */
    public static function models(?string $provider = null): array
    {
        $provider ??= self::provider();
        $key = (string)Settings::get('ai_key');
        if ($provider === 'gemini') {
            $j = self::http('GET', self::base('gemini') . '/v1beta/models?pageSize=200&key=' . urlencode($key), [], null, 30);
            $out = [];
            foreach ($j['models'] ?? [] as $m) {
                if (in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)) $out[] = substr($m['name'], 7);
            }
            return $out;
        }
        $j = self::http('GET', self::base('anthropic') . '/v1/models?limit=100', ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01'], null, 30);
        return array_column($j['data'] ?? [], 'id');
    }

    public static function model(): string
    {
        $m = trim((string)Settings::get('ai_model'));
        if ($m !== '') return $m;
        $cacheKey = 'ai_model_auto_' . self::provider();
        if (($c = Settings::get($cacheKey)) && Settings::get($cacheKey . '_at') > gmdate('Y-m-d', strtotime('-7 days'))) return $c;
        $list = self::models();
        $pick = '';
        foreach ($list as $id) {
            // prefer a balanced general model; otherwise the newest listed
            if (self::provider() === 'gemini' ? (str_contains($id, 'pro') && !str_contains($id, 'vision')) : str_contains($id, 'sonnet')) { $pick = $id; break; }
        }
        $pick = $pick ?: ($list[0] ?? '');
        if ($pick === '') throw new \RuntimeException('هیچ مدلی برای این کلید در دسترس نیست.');
        Settings::set($cacheKey, $pick);
        Settings::set($cacheKey . '_at', gmdate('Y-m-d'));
        return $pick;
    }

    public static function complete(string $system, string $prompt, int $maxTokens = 4000): string
    {
        if (!self::configured()) throw new \RuntimeException('کلید سرویس هوش مصنوعی در تنظیمات ثبت نشده است.');
        $key = (string)Settings::get('ai_key');
        $model = self::model();
        if (self::provider() === 'gemini') {
            $j = self::http('POST', self::base('gemini') . '/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . urlencode($key), [], [
                'systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
                'generationConfig' => ['maxOutputTokens' => $maxTokens, 'temperature' => 0.3],
            ]);
            $t = '';
            foreach ($j['candidates'][0]['content']['parts'] ?? [] as $p) $t .= $p['text'] ?? '';
            return trim($t);
        }
        $j = self::http('POST', self::base('anthropic') . '/v1/messages', ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01'], [
            'model' => $model, 'max_tokens' => $maxTokens, 'system' => $system,
            'messages' => [['role' => 'user', 'content' => $prompt]],
        ]);
        $t = '';
        foreach ($j['content'] ?? [] as $c) if (($c['type'] ?? '') === 'text') $t .= $c['text'];
        return trim($t);
    }
}
