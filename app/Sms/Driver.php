<?php
declare(strict_types=1);

namespace App\Sms;

abstract class Driver
{
    public function __construct(protected array $cfg = [])
    {
    }

    abstract public static function label(): string;

    /** field => [label, type] */
    abstract public static function fields(): array;

    /** @param list<string> $to @return array{ok:bool, message:string, ref?:string} */
    abstract public function send(array $to, string $text): array;

    protected function http(string $method, string $url, array $headers = [], string|array|null $body = null): array
    {
        $ch = curl_init($url);
        $h = [];
        foreach ($headers as $k => $v) {
            $h[] = "$k: $v";
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $h,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
        }
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$code, $resp === false ? '' : (string)$resp, $err];
    }

    protected function c(string $k): string
    {
        return trim((string)($this->cfg[$k] ?? ''));
    }
}
