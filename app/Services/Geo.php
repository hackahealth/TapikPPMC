<?php
declare(strict_types=1);

namespace App\Services;

final class Geo
{
    public static function distanceM(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $R = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $R * asin(min(1, sqrt($a)));
    }

    /** @param list<array{0:float,1:float}> $ring GeoJSON [lng,lat] */
    public static function pointInRing(float $lat, float $lng, array $ring): bool
    {
        $in = false;
        $n = count($ring);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
                $in = !$in;
            }
        }
        return $in;
    }

    /** Distance (m) from a point to the nearest ring edge (local equirectangular approximation). */
    public static function distanceToRing(float $lat, float $lng, array $ring): float
    {
        $kx = 111320.0 * cos(deg2rad($lat));
        $ky = 110540.0;
        $best = INF;
        $n = count($ring);
        for ($i = 0; $i < $n - 1; $i++) {
            $ax = ($ring[$i][0] - $lng) * $kx;
            $ay = ($ring[$i][1] - $lat) * $ky;
            $bx = ($ring[$i + 1][0] - $lng) * $kx;
            $by = ($ring[$i + 1][1] - $lat) * $ky;
            $dx = $bx - $ax;
            $dy = $by - $ay;
            $t = ($dx || $dy) ? max(0, min(1, -($ax * $dx + $ay * $dy) / ($dx * $dx + $dy * $dy))) : 0;
            $best = min($best, hypot($ax + $t * $dx, $ay + $t * $dy));
        }
        return $best;
    }

    /**
     * Is the point inside the plant area (polygon + margin, or point + radius)?
     * @return array{inside:bool,distance:int|null,basis:string}
     */
    public static function check(array $project, float $lat, float $lng): array
    {
        $margin = (int)($project['geofence_margin_m'] ?? 200);
        if (!empty($project['polygon_geojson'])) {
            $g = json_decode($project['polygon_geojson'], true);
            $ring = $g['coordinates'][0] ?? [];
            if (count($ring) >= 4) {
                if (self::pointInRing($lat, $lng, $ring)) {
                    return ['inside' => true, 'distance' => 0, 'basis' => 'polygon'];
                }
                $d = self::distanceToRing($lat, $lng, $ring);
                return ['inside' => $d <= $margin, 'distance' => (int)round($d), 'basis' => 'polygon'];
            }
        }
        if ($project['lat'] !== null && $project['lng'] !== null) {
            $d = self::distanceM($lat, $lng, (float)$project['lat'], (float)$project['lng']);
            $radius = max(500, $margin) + (int)(sqrt(max(1.0, (float)$project['capacity_mw'])) * 60); // rough plant radius
            return ['inside' => $d <= $radius, 'distance' => (int)round($d), 'basis' => 'point'];
        }
        return ['inside' => false, 'distance' => null, 'basis' => 'none'];
    }
}
