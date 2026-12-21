<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\DB;
use App\Core\Settings;

/**
 * Satellite imagery: Sentinel-2 L2A true colour (10 m, free) through the Copernicus Data Space Sentinel Hub API,
 * plus manual upload of commercial imagery (PlanetScope 3 m, Pléiades 0.5 m, SkyFi/Maxar …).
 */
final class SatelliteService
{
    public const SOURCES = ['sentinel2' => 'Sentinel-2 (۱۰ متر، رایگان)', 'landsat' => 'Landsat (۳۰ متر)', 'planet' => 'PlanetScope (۳ متر)',
        'pleiades' => 'Pléiades (۰٫۵ متر)', 'maxar' => 'Maxar / SkyFi', 'drone' => 'پهپاد', 'other' => 'سایر'];

    public static function configured(): bool
    {
        return (bool)Settings::get('cdse_client_id') && (bool)Settings::get('cdse_client_secret');
    }

    /** [minLng, minLat, maxLng, maxLat] around the plant. */
    public static function bbox(array $p): ?array
    {
        if (!empty($p['polygon_geojson'])) {
            $ring = json_decode($p['polygon_geojson'], true)['coordinates'][0] ?? [];
            if ($ring) {
                $lngs = array_column($ring, 0);
                $lats = array_column($ring, 1);
                $padX = max(0.003, (max($lngs) - min($lngs)) * 0.25);
                $padY = max(0.003, (max($lats) - min($lats)) * 0.25);
                return [min($lngs) - $padX, min($lats) - $padY, max($lngs) + $padX, max($lats) + $padY];
            }
        }
        if ($p['lat'] === null) return null;
        $r = 0.006 + sqrt(max(1, (float)$p['capacity_mw'])) * 0.0012;
        return [(float)$p['lng'] - $r, (float)$p['lat'] - $r, (float)$p['lng'] + $r, (float)$p['lat'] + $r];
    }

    private static function url(string $default): string
    {
        $proxy = rtrim((string)Settings::get('cdse_proxy'), '/');
        if ($proxy === '') return Relay::url($default, 'cdse_via_worker');
        return $proxy . '/' . preg_replace('~^https://~', '', $default);
    }

    private static function http(string $method, string $url, array $headers, ?string $body, int $timeout = 60): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $r = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [$code, (string)$r, $err];
    }

    private static function token(): string
    {
        $cache = Settings::json('cdse_token_cache');
        if (($cache['exp'] ?? 0) > time() + 60) return $cache['t'];
        [$code, $r, $err] = self::http('POST', self::url('https://identity.dataspace.copernicus.eu/auth/realms/CDSE/protocol/openid-connect/token'),
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'client_credentials', 'client_id' => Settings::get('cdse_client_id'), 'client_secret' => Settings::get('cdse_client_secret')]), 30);
        $j = json_decode($r, true);
        if ($code !== 200 || empty($j['access_token'])) throw new \RuntimeException('دریافت توکن Copernicus ناموفق بود: ' . ($err ?: ($j['error_description'] ?? "HTTP $code")));
        Settings::set('cdse_token_cache', json_encode(['t' => $j['access_token'], 'exp' => time() + (int)$j['expires_in']]));
        return $j['access_token'];
    }

    /** Find the least-cloudy Sentinel-2 scene in the last N days and store a true-colour PNG. */
    public static function fetchSentinel(array $p, int $days = 30, ?int $userId = null): array
    {
        if (!self::configured()) throw new \RuntimeException('کلید Copernicus Data Space در تنظیمات ثبت نشده است.');
        $bbox = self::bbox($p) ?? throw new \RuntimeException('موقعیت نیروگاه ثبت نشده است.');
        $tok = self::token();
        $h = ['Authorization: Bearer ' . $tok, 'Content-Type: application/json'];
        $from = gmdate('Y-m-d\T00:00:00\Z', strtotime("-$days days"));
        $to = gmdate('Y-m-d\T23:59:59\Z');
        [$code, $r] = self::http('POST', self::url('https://sh.dataspace.copernicus.eu/api/v1/catalog/1.0.0/search'), $h, json_encode([
            'bbox' => $bbox, 'datetime' => "$from/$to", 'collections' => ['sentinel-2-l2a'], 'limit' => 50,
            'filter' => 'eo:cloud_cover < 40', 'filter-lang' => 'cql2-text', 'fields' => ['include' => ['properties.datetime', 'properties.eo:cloud_cover']],
        ]), 40);
        $feats = json_decode($r, true)['features'] ?? [];
        if ($code !== 200) throw new \RuntimeException('جستجوی تصویر ناموفق بود (HTTP ' . $code . ').');
        if (!$feats) throw new \RuntimeException('در ' . fa_digits($days) . ' روز اخیر تصویر بدون ابر پیدا نشد.');
        usort($feats, fn($a, $b) => [($a['properties']['eo:cloud_cover'] ?? 100), -strtotime($a['properties']['datetime'])] <=> [($b['properties']['eo:cloud_cover'] ?? 100), -strtotime($b['properties']['datetime'])]);
        $best = $feats[0]['properties'];
        $day = substr($best['datetime'], 0, 10);
        if (DB::value('SELECT 1 FROM satellite_images WHERE project_id = ? AND source = "sentinel2" AND captured_at = ?', [$p['id'], $day])) {
            return ['skipped' => true, 'date' => $day];
        }
        $wM = ($bbox[2] - $bbox[0]) * 111320 * cos(deg2rad(($bbox[1] + $bbox[3]) / 2));
        $hM = ($bbox[3] - $bbox[1]) * 110540;
        $width = (int)max(256, min(2500, $wM / 5));
        $height = (int)max(256, min(2500, $width * $hM / max(1, $wM)));
        $evalscript = "//VERSION=3\nfunction setup(){return{input:['B02','B03','B04','dataMask'],output:{bands:4}};}\nfunction evaluatePixel(s){return[2.5*s.B04,2.5*s.B03,2.5*s.B02,s.dataMask];}";
        [$code, $png, $err] = self::http('POST', self::url('https://sh.dataspace.copernicus.eu/api/v1/process'), ['Authorization: Bearer ' . $tok, 'Content-Type: application/json', 'Accept: image/png'], json_encode([
            'input' => ['bounds' => ['bbox' => $bbox, 'properties' => ['crs' => 'http://www.opengis.net/def/crs/EPSG/0/4326']],
                'data' => [['type' => 'sentinel-2-l2a', 'dataFilter' => ['timeRange' => ['from' => $day . 'T00:00:00Z', 'to' => $day . 'T23:59:59Z'], 'mosaickingOrder' => 'leastCC']]]],
            'output' => ['width' => $width, 'height' => $height, 'responses' => [['identifier' => 'default', 'format' => ['type' => 'image/png']]]],
            'evalscript' => $evalscript,
        ]), 120);
        if ($code !== 200 || !str_starts_with($png, "\x89PNG")) throw new \RuntimeException('دریافت تصویر ناموفق بود: ' . ($err ?: 'HTTP ' . $code));
        $s = FileStore::storeBytes($png, 'S2-' . $p['code'] . '-' . $day . '.png', 'satellite/p' . $p['id']);
        $id = DB::insert('satellite_images', ['project_id' => $p['id'], 'source' => 'sentinel2', 'captured_at' => $day, 'resolution_m' => 10,
            'cloud_pct' => $best['eo:cloud_cover'] ?? null, 'stored_path' => $s['path'], 'sha256' => $s['sha256'], 'bbox' => implode(',', array_map(fn($v) => round($v, 6), $bbox)),
            'created_by' => $userId, 'created_at' => now_utc()]);
        AuditLog::write('satellite.fetch', 'project', (int)$p['id'], ['image' => $id, 'date' => $day, 'sha256' => $s['sha256']], $userId);
        return ['id' => $id, 'date' => $day, 'cloud' => $best['eo:cloud_cover'] ?? null];
    }

    /** Cron: refresh projects whose latest Sentinel image is older than 25 days (a few per run). */
    public static function cron(int $limit = 4): array
    {
        if (!self::configured()) return [];
        $out = [];
        $rows = DB::all('SELECT p.* FROM projects p WHERE p.monitoring_paused=0 AND p.lat IS NOT NULL AND p.status <> "operating"
                         AND NOT EXISTS (SELECT 1 FROM satellite_images s WHERE s.project_id = p.id AND s.source = "sentinel2" AND s.created_at > ?)
                         ORDER BY p.id LIMIT ' . $limit, [gmdate('Y-m-d H:i:s', strtotime('-25 days'))]);
        foreach ($rows as $p) {
            try {
                $out[$p['code']] = self::fetchSentinel($p, 30);
            } catch (\Throwable $e) {
                $out[$p['code']] = $e->getMessage();
                DB::insert('satellite_images', ['project_id' => $p['id'], 'source' => 'sentinel2', 'captured_at' => date('Y-m-d'), 'stored_path' => '', 'sha256' => '', 'bbox' => '', 'note' => 'FAILED: ' . mb_substr($e->getMessage(), 0, 200), 'created_at' => now_utc()]);
            }
        }
        return $out;
    }
}
