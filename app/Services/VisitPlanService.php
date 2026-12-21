<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\DB;
use App\Core\Jalali;
use App\Core\Settings;

/**
 * Automatic monthly visit planning.
 *  - every active plant at least once a month, plants with an open red warning twice
 *  - plants in development: once every 3 months
 *  - plants grouped by county and ordered by nearest neighbour so one trip covers close plants
 *  - working days Saturday..Wednesday, minus holidays from settings; daily capacity per inspector
 */
final class VisitPlanService
{
    public const STATUSES = ['draft' => 'پیش‌نویس', 'approved' => 'تأییدشده', 'done' => 'انجام شد', 'missed' => 'انجام نشد', 'cancelled' => 'لغو'];
    public const STATUS_COLORS = ['draft' => 'secondary', 'approved' => 'primary', 'done' => 'success', 'missed' => 'danger', 'cancelled' => 'light text-dark'];

    /** Jalali period "1405-09" of the month after today (or of today with $offset = 0). */
    public static function period(int $offset = 1): string
    {
        [$jy, $jm] = Jalali::fromGregorian((int)date('Y'), (int)date('n'), (int)date('j'));
        $m = $jm - 1 + $offset;
        return sprintf('%04d-%02d', $jy + intdiv($m, 12), $m % 12 + 1);
    }

    public static function label(string $period): string
    {
        [$y, $m] = array_map('intval', explode('-', $period));
        return Jalali::monthName($m) . ' ' . fa_digits($y);
    }

    /** Gregorian dates of the Jalali month. */
    public static function days(string $period): array
    {
        [$y, $m] = array_map('intval', explode('-', $period));
        [$gy, $gm, $gd] = Jalali::toGregorian($y, $m, 1);
        [$ny, $nm, $nd] = Jalali::toGregorian($m === 12 ? $y + 1 : $y, $m === 12 ? 1 : $m + 1, 1);
        $out = [];
        for ($t = mktime(12, 0, 0, $gm, $gd, $gy), $end = mktime(12, 0, 0, $nm, $nd, $ny); $t < $end; $t += 86400) $out[] = date('Y-m-d', $t);
        return $out;
    }

    public static function workingDays(string $period): array
    {
        $hol = [];
        foreach (preg_split('/[\s,،]+/u', latin_digits((string)Settings::get('holidays', ''))) as $h) {
            if ($h !== '' && ($g = Jalali::parse($h))) $hol[$g] = true;
        }
        return array_values(array_filter(self::days($period), fn($d) => in_array((int)date('w', strtotime($d)), [6, 0, 1, 2, 3], true) && !isset($hol[$d])));
    }

    /** Plants to visit with the number of visits and the reason. */
    public static function demand(): array
    {
        $out = [];
        $red = array_flip(array_map('intval', array_column(DB::all('SELECT DISTINCT project_id FROM warnings WHERE resolved_at IS NULL AND level = "red"'), 'project_id')));
        foreach (DB::all('SELECT * FROM projects WHERE monitoring_paused=0 AND status NOT IN ("operating","suspended") ORDER BY county, row_no') as $p) {
            $pid = (int)$p['id'];
            if ($p['status'] === 'development') {
                $last = DB::value('SELECT MAX(checkin_at) FROM visits WHERE project_id = ? AND status IN ("submitted","approved")', [$pid]);
                if ($last && strtotime($last . ' UTC') > strtotime('-80 days')) continue;
                $out[] = ['p' => $p, 'n' => 1, 'priority' => 1, 'why' => 'در حال توسعه (فصلی)'];
                continue;
            }
            $n = isset($red[$pid]) ? 2 : 1;
            $out[] = ['p' => $p, 'n' => $n, 'priority' => $n, 'why' => $n === 2 ? 'دارای هشدار قرمز' : 'بازدید ماهانه'];
        }
        return $out;
    }

    /** Nearest-neighbour ordering starting from the plant nearest to Yazd city. */
    private static function order(array $items): array
    {
        $cur = [31.8974, 54.3569];
        $out = [];
        $noLoc = array_values(array_filter($items, fn($i) => !$i['p']['lat']));
        $left = array_values(array_filter($items, fn($i) => (bool)$i['p']['lat']));
        while ($left) {
            $best = 0; $bd = INF;
            foreach ($left as $k => $i) {
                $d = Geo::distanceM($cur[0], $cur[1], (float)$i['p']['lat'], (float)$i['p']['lng']);
                if ($d < $bd) { $bd = $d; $best = $k; }
            }
            $cur = [(float)$left[$best]['p']['lat'], (float)$left[$best]['p']['lng']];
            $out[] = $left[$best];
            array_splice($left, $best, 1);
        }
        return array_merge($out, $noLoc);
    }

    /** Builds the draft plan; replaces existing draft rows of the period. Returns number of rows. */
    public static function generate(string $period, ?int $userId = null): int
    {
        $inspectors = DB::all('SELECT id, full_name FROM users WHERE role = "inspector" AND is_active = 1 ORDER BY id');
        if (!$inspectors) throw new \RuntimeException('هیچ بازرس فعالی تعریف نشده است.');
        $days = self::workingDays($period);
        if (!$days) throw new \RuntimeException('روز کاری در این ماه یافت نشد.');
        $cap = max(1, (int)(Settings::get('visit_daily_capacity') ?: 3));
        $iids = array_map('intval', array_column($inspectors, 'id'));
        $assigned = [];
        foreach (DB::all('SELECT m.project_id, m.user_id FROM project_members m JOIN users u ON u.id = m.user_id WHERE u.role = "inspector" AND u.is_active = 1') as $r) {
            $assigned[(int)$r['project_id']] ??= (int)$r['user_id'];
        }
        $kept = DB::all('SELECT project_id FROM visit_plans WHERE period = ? AND status NOT IN ("draft","cancelled")', [$period]);
        $keptCount = array_count_values(array_map('intval', array_column($kept, 'project_id')));

        // group by county; county groups go to the least loaded inspector unless the plant has an assigned inspector
        $load = array_fill_keys($iids, 0);
        $byInsp = array_fill_keys($iids, []);
        $groups = [];
        foreach (self::demand() as $d) {
            $d['n'] -= $keptCount[(int)$d['p']['id']] ?? 0;
            if ($d['n'] <= 0) continue;
            $a = $assigned[(int)$d['p']['id']] ?? null;
            if ($a && isset($load[$a])) { $byInsp[$a][] = $d; $load[$a] += $d['n']; continue; }
            $groups[$d['p']['county'] ?: '-'][] = $d;
        }
        uasort($groups, fn($a, $b) => array_sum(array_column($b, 'n')) <=> array_sum(array_column($a, 'n')));
        foreach ($groups as $g) {
            asort($load);
            $i = array_key_first($load);
            foreach ($g as $d) $byInsp[$i][] = $d;
            $load[$i] += array_sum(array_column($g, 'n'));
        }

        return DB::tx(function () use ($period, $byInsp, $days, $cap, $userId) {
            DB::run('DELETE FROM visit_plans WHERE period = ? AND status = "draft"', [$period]);
            $W = count($days);
            $rows = 0;
            foreach ($byInsp as $iid => $items) {
                if (!$items) continue;
                $items = self::order($items);
                $first = array_chunk($items, $cap);
                $second = array_chunk(array_values(array_filter($items, fn($d) => $d['n'] >= 2)), $cap);
                $used = [];
                $place = function (array $chunks, int $from, int $span, string $note) use (&$used, $days, $W, $iid, $period, &$rows) {
                    $k = count($chunks);
                    foreach ($chunks as $ci => $chunk) {
                        $idx = min($W - 1, $from + (int)floor($ci * $span / max(1, $k)));
                        while (isset($used[$idx]) && $idx < $W - 1) $idx++;
                        $used[$idx] = true;
                        foreach ($chunk as $d) {
                            DB::insert('visit_plans', ['period' => $period, 'project_id' => $d['p']['id'], 'inspector_id' => $iid, 'planned_date' => $days[$idx],
                                'priority' => $d['priority'], 'status' => 'draft', 'auto' => 1, 'note' => $note ?: $d['why'], 'created_at' => now_utc()]);
                            $rows++;
                        }
                    }
                };
                $place($first, 0, $second ? (int)ceil($W / 2) : $W, '');
                if ($second) $place($second, (int)ceil($W / 2), (int)floor($W / 2), 'بازدید دوم (هشدار قرمز)');
            }
            AuditLog::write('visit_plan.generate', 'visit_plan', $period, ['rows' => $rows], $userId);
            return $rows;
        });
    }

    public static function approve(string $period, int $userId): int
    {
        $rows = DB::all('SELECT vp.*, p.name, p.county FROM visit_plans vp JOIN projects p ON p.id = vp.project_id WHERE vp.period = ? AND vp.status = "draft" ORDER BY vp.planned_date', [$period]);
        if (!$rows) return 0;
        DB::run('UPDATE visit_plans SET status = "approved" WHERE period = ? AND status = "draft"', [$period]);
        AuditLog::write('visit_plan.approve', 'visit_plan', $period, ['rows' => count($rows)], $userId);
        $by = [];
        foreach ($rows as $r) if ($r['inspector_id']) $by[(int)$r['inspector_id']][] = $r;
        foreach ($by as $iid => $list) {
            $t = 'برنامه بازدید ' . self::label($period) . " شما تأیید شد:\n";
            foreach ($list as $r) $t .= '• ' . jweekday($r['planned_date']) . ' ' . fa_digits(Jalali::format($r['planned_date'])) . ' — ' . $r['name'] . ' (' . $r['county'] . ")\n";
            Notify::user($iid, $t, true);
        }
        return count($rows);
    }

    /** cron: mark overdue approved visits as missed; on day 20 draft next month's plan. */
    public static function cron(): array
    {
        $missed = DB::run('UPDATE visit_plans SET status = "missed" WHERE status = "approved" AND planned_date < ?', [date('Y-m-d', strtotime('-3 days'))])->rowCount();
        $made = 0;
        [, , $jd] = Jalali::fromGregorian((int)date('Y'), (int)date('n'), (int)date('j'));
        $next = self::period(1);
        if ($jd >= 20 && Settings::get('visit_auto', '1') === '1' && !DB::value('SELECT COUNT(*) FROM visit_plans WHERE period = ?', [$next])) {
            try {
                $made = self::generate($next);
                if ($made) Notify::role(['admin', 'controller'], 'پیش‌نویس برنامه بازدید ' . self::label($next) . ' (' . fa_digits($made) . ' بازدید) آماده تأیید است.', false);
            } catch (\Throwable $e) {
                error_log('visit plan: ' . $e->getMessage());
            }
        }
        return ['missed' => $missed, 'drafted' => $made];
    }
}
