<?php
declare(strict_types=1);

namespace App\Core;

/** WGS84 lat/lng → UTM (zone, easting, northing). Yazd province is mostly zone 39/40 N. */
final class Utm
{
    public static function fromLatLng(float $lat, float $lng): array
    {
        $a = 6378137.0;
        $f = 1 / 298.257223563;
        $k0 = 0.9996;
        $e2 = $f * (2 - $f);
        $ep2 = $e2 / (1 - $e2);

        $zone = (int)floor(($lng + 180) / 6) + 1;
        $lon0 = deg2rad(($zone - 1) * 6 - 180 + 3);
        $phi = deg2rad($lat);
        $lam = deg2rad($lng);

        $N = $a / sqrt(1 - $e2 * sin($phi) ** 2);
        $T = tan($phi) ** 2;
        $C = $ep2 * cos($phi) ** 2;
        $A = cos($phi) * ($lam - $lon0);
        $M = $a * ((1 - $e2 / 4 - 3 * $e2 ** 2 / 64 - 5 * $e2 ** 3 / 256) * $phi
            - (3 * $e2 / 8 + 3 * $e2 ** 2 / 32 + 45 * $e2 ** 3 / 1024) * sin(2 * $phi)
            + (15 * $e2 ** 2 / 256 + 45 * $e2 ** 3 / 1024) * sin(4 * $phi)
            - (35 * $e2 ** 3 / 3072) * sin(6 * $phi));

        $easting = $k0 * $N * ($A + (1 - $T + $C) * $A ** 3 / 6
            + (5 - 18 * $T + $T ** 2 + 72 * $C - 58 * $ep2) * $A ** 5 / 120) + 500000.0;
        $northing = $k0 * ($M + $N * tan($phi) * ($A ** 2 / 2
            + (5 - $T + 9 * $C + 4 * $C ** 2) * $A ** 4 / 24
            + (61 - 58 * $T + $T ** 2 + 600 * $C - 330 * $ep2) * $A ** 6 / 720));
        if ($lat < 0) {
            $northing += 10000000.0;
        }
        return [
            'zone'     => $zone,
            'hemi'     => $lat >= 0 ? 'N' : 'S',
            'easting'  => round($easting, 1),
            'northing' => round($northing, 1),
        ];
    }

    public static function label(float $lat, float $lng): string
    {
        $u = self::fromLatLng($lat, $lng);
        return sprintf('%d%s E%.0f N%.0f', $u['zone'], $u['hemi'], $u['easting'], $u['northing']);
    }
}
