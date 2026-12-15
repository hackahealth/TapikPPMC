<?php
declare(strict_types=1);

namespace App\Services;

/** Burns date/time, UTM and project code into a photo (server time, GD). */
final class ImageStamp
{
    public static function available(): bool
    {
        return function_exists('imagecreatefromjpeg') && function_exists('imagettftext');
    }

    /** Read GPS + capture time from EXIF if present. */
    public static function exif(string $path): array
    {
        if (!function_exists('exif_read_data')) return [];
        $e = @exif_read_data($path);
        if (!$e) return [];
        $out = [];
        if (!empty($e['DateTimeOriginal'])) $out['taken'] = str_replace(':', '-', substr($e['DateTimeOriginal'], 0, 10)) . substr($e['DateTimeOriginal'], 10);
        if (!empty($e['GPSLatitude']) && !empty($e['GPSLongitude'])) {
            $f = function ($v) { $p = explode('/', (string)$v); return count($p) === 2 && (float)$p[1] ? (float)$p[0] / (float)$p[1] : (float)$v; };
            $lat = $f($e['GPSLatitude'][0]) + $f($e['GPSLatitude'][1]) / 60 + $f($e['GPSLatitude'][2]) / 3600;
            $lng = $f($e['GPSLongitude'][0]) + $f($e['GPSLongitude'][1]) / 60 + $f($e['GPSLongitude'][2]) / 3600;
            if (($e['GPSLatitudeRef'] ?? 'N') === 'S') $lat = -$lat;
            if (($e['GPSLongitudeRef'] ?? 'E') === 'W') $lng = -$lng;
            $out['lat'] = $lat;
            $out['lng'] = $lng;
        }
        $out['orientation'] = (int)($e['Orientation'] ?? 1);
        return $out;
    }

    /** Stamp in place; returns true on success. Output is JPEG. */
    public static function stamp(string $path, array $lines, int $orientation = 1, int $maxSide = 2560): bool
    {
        if (!self::available()) return false;
        $info = @getimagesize($path);
        $im = match ($info['mime'] ?? '') {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };
        if (!$im) return false;
        $im = match ($orientation) { 3 => imagerotate($im, 180, 0), 6 => imagerotate($im, -90, 0), 8 => imagerotate($im, 90, 0), default => $im };
        $w = imagesx($im);
        $h = imagesy($im);
        if (max($w, $h) > $maxSide) {
            $s = $maxSide / max($w, $h);
            $im = imagescale($im, (int)($w * $s), (int)($h * $s), IMG_BICUBIC);
            $w = imagesx($im);
            $h = imagesy($im);
        }
        $font = APP_ROOT . '/assets/fonts/DejaVuSans-Bold.ttf';
        $size = max(11, (int)round(min($w, $h) / 42));
        $lh = (int)round($size * 1.7);
        $band = $lh * count($lines) + $size;
        $bg = imagecolorallocatealpha($im, 0, 0, 0, 50);
        imagefilledrectangle($im, 0, $h - $band, $w, $h, $bg);
        $white = imagecolorallocate($im, 255, 255, 255);
        $yellow = imagecolorallocate($im, 255, 214, 0);
        foreach ($lines as $i => $t) {
            imagettftext($im, $size, 0, (int)($size * 0.8), $h - $band + $lh * ($i + 1), $i === 0 ? $yellow : $white, $font, $t);
        }
        $ok = imagejpeg($im, $path, 88);
        imagedestroy($im);
        return $ok;
    }
}
