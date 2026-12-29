<?php
declare(strict_types=1);

namespace App\Services;

/** Claimed capture metadata from an API client; never proof of live presence. */
final class VisitMediaMetadata
{
    /** @return array{lat:?float,lng:?float,taken_at:?string} */
    public static function parse(array $body, ?int $now = null): array
    {
        $lat = $body['lat'] ?? null;
        $lng = $body['lng'] ?? null;
        if ($lat !== null || $lng !== null) {
            if (!is_numeric($lat) || !is_numeric($lng) ||
                !is_finite((float)$lat) || !is_finite((float)$lng) ||
                (float)$lat < -80 || (float)$lat > 84 || (float)$lng < -180 || (float)$lng > 180) {
                throw new \InvalidArgumentException('lat و lng باید با هم و در محدوده معتبر UTM/WGS84 باشند.');
            }
            $lat = (float)$lat;
            $lng = (float)$lng;
        }
        $taken = $body['taken_at'] ?? null;
        if ($taken !== null) {
            if (!is_string($taken) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)$/D', $taken)) {
                throw new \InvalidArgumentException('taken_at باید زمان ISO 8601 با منطقه زمانی باشد.');
            }
            $normalized = str_ends_with($taken, 'Z') ? substr($taken, 0, -1) . '+00:00' : $taken;
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
            if (!$dt || $dt->format('Y-m-d\TH:i:sP') !== $normalized ||
                $dt->getTimestamp() > ($now ?? time()) + 300 ||
                $dt->format('Y') < '1000') {
                throw new \InvalidArgumentException('taken_at تاریخ نامعتبر یا آینده است.');
            }
            $taken = $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        return ['lat' => $lat, 'lng' => $lng, 'taken_at' => $taken];
    }
}
