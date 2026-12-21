<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Jalali;

/**
 * Commissioning (COD) forecast per plant: the latest of three methods
 *  - rate: recent approved progress rate (last 90 days of snapshots)
 *  - spi:  planned duration stretched by 1/SPI
 *  - gate: minimum remaining time implied by unfinished hard milestones
 */
final class ForecastService
{
    public const CATEGORIES = ['certain' => 'قطعی', 'likely' => 'محتمل', 'unlikely' => 'کم‌احتمال'];
    public const CAT_COLORS = ['certain' => 'success', 'likely' => 'warning text-dark', 'unlikely' => 'secondary'];

    /** [wbs leaf, min % done, months still needed if not reached] */
    private const GATES = [
        ['1.2.2', 100, 10, 'مجوز اتصال به شبکه'],
        ['1.2.3', 100, 9, 'تملک زمین'],
        ['1.5', 50, 9, 'تامین مالی'],
        ['3.1.1', 50, 7, 'خرید تجهیزات'],
        ['3.1.3', 100, 4, 'ورود تجهیزات به کارگاه'],
        ['3.2.3', 100, 2, 'نصب پنل'],
        ['3.2.7', 100, 2, 'خط و پست بلافصل'],
        ['4.3', 1, 1, 'تست و راه‌اندازی'],
    ];

    public static function compute(array $p): ?array
    {
        $remaining = max(0, (float)$p['capacity_mw'] - (float)$p['operating_mw']);
        if (!empty($p['monitoring_paused']) || $remaining <= 0.0001 || $p['status'] === 'operating') {
            DB::run('DELETE FROM forecasts WHERE project_id = ?', [$p['id']]);
            return null;
        }
        $sum = ProgressService::summary((int)$p['id']);
        $leaf = array_column($sum['leaves'], 'approved_progress', 'code');
        $today = time();
        $notes = [];

        // rate method
        $old = DB::one('SELECT actual, snap_date FROM progress_snapshots WHERE project_id = ? AND snap_date <= ? ORDER BY snap_date DESC LIMIT 1', [$p['id'], date('Y-m-d', strtotime('-60 days'))])
            ?? DB::one('SELECT actual, snap_date FROM progress_snapshots WHERE project_id = ? ORDER BY snap_date LIMIT 1', [$p['id']]);
        $rateDate = null;
        if ($old && ($days = (strtotime(date('Y-m-d')) - strtotime($old['snap_date'])) / 86400) >= 30) {
            $rate = ($sum['actual'] - (float)$old['actual']) / $days;
            if ($rate > 0.005) {
                $rateDate = date('Y-m-d', (int)($today + (100 - $sum['actual']) / $rate * 86400));
            } else {
                $rateDate = date('Y-m-d', strtotime('+36 months'));
                $notes[] = 'پیشرفت در ۲ ماه اخیر تقریباً صفر';
            }
        }

        // SPI method
        $spiDate = null;
        $sch = ProgressService::activeSchedule((int)$p['id']);
        if ($sch && $sum['spi'] !== null && $sum['spi'] > 0.05) {
            $start = strtotime((string)DB::value('SELECT MIN(planned_start) FROM schedule_items WHERE schedule_id = ?', [$sch['id']]));
            $cod = strtotime((string)$sch['cod_date']);
            $spiDate = date('Y-m-d', (int)max($today, $start + ($cod - $start) / min(1.0, $sum['spi'])));
        } elseif ($sch) {
            $spiDate = $sch['cod_date'];
        }

        // gate method
        $gateMonths = 0;
        foreach (self::GATES as [$code, $need, $months, $label]) {
            if ((float)($leaf[$code] ?? 0) < $need && $months > $gateMonths) {
                $gateMonths = $months;
                $notes['gate'] = 'گلوگاه: ' . $label;
            }
        }
        $gateDate = date('Y-m-d', strtotime("+$gateMonths months"));

        $cands = array_filter([$rateDate, $spiDate, $gateDate]);
        $forecast = $cands ? max($cands) : ($p['cod_planned'] ?: null);
        $six = date('Y-m-d', strtotime('+6 months'));
        $noPermit = str_contains((string)$p['connection_permit_validity'], 'صادر نشده');
        if ($noPermit) $notes[] = 'مجوز اتصال صادر نشده';
        $cat = 'unlikely';
        if (!$noPermit && $forecast && $forecast <= $six && $sum['actual'] >= 80 && (float)($leaf['3.1.3'] ?? 0) >= 100) {
            $cat = 'certain';
        } elseif (!$noPermit && $forecast && $sum['actual'] >= 45 && (float)($leaf['3.1.1'] ?? 0) >= 50) {
            $cat = 'likely';
        }
        if ((float)$p['operating_mw'] > 0 && $cat === 'unlikely') $cat = 'likely';
        $row = ['project_id' => $p['id'], 'computed_at' => now_utc(), 'forecast_cod' => $forecast, 'category' => $cat,
            'method_rate' => $rateDate, 'method_spi' => $spiDate, 'method_gate' => $gateDate, 'remaining_mw' => $remaining,
            'notes' => mb_substr(implode('؛ ', $notes), 0, 500)];
        DB::run('REPLACE INTO forecasts (project_id, computed_at, forecast_cod, category, method_rate, method_spi, method_gate, remaining_mw, notes)
                 VALUES (?,?,?,?,?,?,?,?,?)', array_values($row));
        return $row;
    }

    /** MW expected per Jalali month for the next N months, by category. */
    public static function byMonth(int $months = 6, ?array $scope = null): array
    {
        [$jy, $jm] = Jalali::fromGregorian((int)date('Y'), (int)date('n'), (int)date('j'));
        $out = [];
        for ($i = 0; $i < $months; $i++) {
            $m = (($jm - 1 + $i) % 12) + 1;
            $y = $jy + intdiv($jm - 1 + $i, 12);
            [$gy, $gm, $gd] = Jalali::toGregorian($y, $m, 1);
            $start = sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
            $nm = $m === 12 ? 1 : $m + 1;
            $ny = $m === 12 ? $y + 1 : $y;
            [$gy2, $gm2, $gd2] = Jalali::toGregorian($ny, $nm, 1);
            $end = sprintf('%04d-%02d-%02d', $gy2, $gm2, $gd2);
            if ($i === 0) $start = '1900-01-01'; // overdue forecasts count in the current month
            $params = [$start, $end];
            $sc = '';
            if ($scope !== null) {
                if (!$scope) { $sc = ' AND 1=0'; } else { $sc = ' AND project_id IN (' . implode(',', array_map('intval', $scope)) . ')'; }
            }
            $r = ['label' => Jalali::monthName($m) . ' ' . fa_digits($y), 'certain' => 0.0, 'likely' => 0.0, 'unlikely' => 0.0];
            foreach (DB::all("SELECT category, SUM(remaining_mw) mw FROM forecasts WHERE forecast_cod >= ? AND forecast_cod < ? $sc GROUP BY category", $params) as $c) {
                $r[$c['category']] = round((float)$c['mw'], 2);
            }
            $out[] = $r;
        }
        return $out;
    }
}
