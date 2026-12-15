<?php
declare(strict_types=1);

namespace App\Core;

/** Gregorian ⇄ Jalali (Shamsi) conversion. */
final class Jalali
{
    public static function fromGregorian(int $gy, int $gm, int $gd): array
    {
        $g_d_m = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100)
            + intdiv($gy2 + 399, 400) + $gd + $g_d_m[$gm - 1];
        $jy = -1595 + (33 * intdiv($days, 12053));
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }
        return [$jy, $jm, $jd];
    }

    public static function toGregorian(int $jy, int $jm, int $jd): array
    {
        $jy += 1595;
        $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4)
            + $jd + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $gy += 100 * intdiv(--$days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $sal_a = [0, 31, (($gy % 4 == 0 && $gy % 100 != 0) || ($gy % 400 == 0)) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        for ($gm = 0; $gm < 13 && $gd > $sal_a[$gm]; $gm++) {
            $gd -= $sal_a[$gm];
        }
        return [$gy, $gm, $gd];
    }

    /** Format a Gregorian 'Y-m-d[ H:i:s]' string as Jalali. Supports Y m d H i s. */
    public static function format(string $datetime, string $format = 'Y/m/d'): string
    {
        $ts = strtotime($datetime);
        if ($ts === false) {
            return '';
        }
        [$jy, $jm, $jd] = self::fromGregorian((int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts));
        return strtr($format, [
            'Y' => (string)$jy,
            'm' => str_pad((string)$jm, 2, '0', STR_PAD_LEFT),
            'd' => str_pad((string)$jd, 2, '0', STR_PAD_LEFT),
            'H' => date('H', $ts),
            'i' => date('i', $ts),
            's' => date('s', $ts),
        ]);
    }

    /** Parse '1405/08/23' (Persian or Latin digits, / or -) → '2026-11-14'. Null if invalid. */
    public static function parse(?string $s): ?string
    {
        $s = trim(latin_digits((string)$s));
        if ($s === '' || !preg_match('~^(\d{4})[/\-.](\d{1,2})[/\-.](\d{1,2})$~', $s, $m)) {
            return null;
        }
        [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        if ($y > 1700) { // already Gregorian
            return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
        }
        if ($mo < 1 || $mo > 12 || $d < 1 || $d > ($mo <= 6 ? 31 : 30)) {
            return null;
        }
        [$gy, $gm, $gd] = self::toGregorian($y, $mo, $d);
        return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
    }

    public static function monthName(int $m): string
    {
        return ['', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'][$m] ?? '';
    }
}
