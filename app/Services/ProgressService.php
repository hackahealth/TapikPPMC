<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * Progress calculations.
 * P_actual = Σ w_i·p_i (approved), P_plan(t) = Σ w_i·π_i(t), item deviation = w_i(p_i − π_i), SPI = P_actual / P_plan.
 */
final class ProgressService
{
    public const DESIGN_STEPS = ['submitted' => 30, 'C' => 30, 'B' => 70, 'A' => 100, 'D' => 0];

    /** Recompute approved and claimed progress of a WBS leaf from approved documents and visits. */
    public static function recalcWbs(int $projectId, string $wbs): void
    {
        $docs = DB::all('SELECT * FROM documents WHERE project_id = ? AND wbs_code = ? AND status <> "void"', [$projectId, $wbs]);
        $mdl = array_filter($docs, fn($d) => $d['mdl_code'] !== null);
        $approved = 0.0;
        $claimed = 0.0;
        if ($mdl) {
            $sum = 0.0;
            foreach ($mdl as $d) {
                $sum += self::designStep($d);
            }
            $approved = $sum / count($mdl);
        }
        foreach ($docs as $d) {
            if ($d['mdl_code'] === null && in_array($d['status'], ['approved', 'approved_comments'], true)) {
                $approved = max($approved, (float)$d['approved_progress']);
            }
            if (in_array($d['status'], ['submitted', 'approved', 'approved_comments', 'revise'], true)) {
                $claimed = max($claimed, (float)$d['claimed_progress']);
            }
        }
        // approved field visits (observed progress recorded by inspector and approved by controller)
        $obs = (float)DB::value('SELECT MAX(c.observed_progress) FROM visit_checks c JOIN visits v ON v.id = c.visit_id
                                 WHERE v.project_id = ? AND c.wbs_code = ? AND v.status = "approved"', [$projectId, $wbs]);
        $approved = max($approved, $obs);
        // progress reports confirmed by the applicant and reviewed by the consultant
        [$prApproved, $prClaimed] = ProgressReportService::latest($projectId, $wbs);
        if ($prApproved !== null) $approved = max($approved, $prApproved);
        if ($prClaimed !== null) $claimed = max($claimed, $prClaimed);
        // A direct controller approval is an explicit decision, not an applicant claim.
        // Keep it authoritative across recalculation, including approved downward corrections.
        $direct = DB::value('SELECT a.approved_progress FROM field_progress_approvals a JOIN visits v ON v.id=a.visit_id AND v.project_id=a.project_id WHERE a.project_id = ? AND a.wbs_code = ? AND v.status = "approved" AND DATE(v.checkin_at)=a.observed_date ORDER BY a.id DESC LIMIT 1', [$projectId, $wbs]);
        if ($direct !== null) $approved = (float)$direct;
        $claimed = max($claimed, $approved);
        DB::run('UPDATE project_wbs SET approved_progress = ?, claimed_progress = ?, updated_at = ? WHERE project_id = ? AND wbs_code = ?',
            [round(min(100, $approved), 2), round(min(100, $claimed), 2), now_utc(), $projectId, $wbs]);
    }

    public static function designStep(array $d): float
    {
        if ($d['status'] === 'planned' || $d['status'] === 'draft') return 0;
        if ($d['review_code'] && isset(self::DESIGN_STEPS[$d['review_code']])) return self::DESIGN_STEPS[$d['review_code']];
        return $d['current_rev'] > 0 ? self::DESIGN_STEPS['submitted'] : 0;
    }

    public static function recalcProject(int $projectId): void
    {
        foreach (DB::all('SELECT code FROM wbs_items WHERE is_leaf = 1') as $w) {
            self::recalcWbs($projectId, $w['code']);
        }
    }

    /** Leaf rows with weights, progress and plan dates from the approved schedule. */
    public static function leaves(int $projectId, ?string $onDate = null): array
    {
        $onDate ??= date('Y-m-d');
        $sch = self::activeSchedule($projectId);
        $plan = [];
        if ($sch) {
            foreach (DB::all('SELECT * FROM schedule_items WHERE schedule_id = ?', [$sch['id']]) as $it) {
                $plan[$it['wbs_code']] = $it;
            }
        }
        $rows = DB::all('SELECT w.code, w.title, w.evidence_type, pw.weight, pw.approved_progress, pw.claimed_progress
                         FROM wbs_items w JOIN project_wbs pw ON pw.wbs_code = w.code AND pw.project_id = ?
                         WHERE w.is_leaf = 1 ORDER BY w.sort_order', [$projectId]);
        foreach ($rows as &$r) {
            $p = $plan[$r['code']] ?? null;
            $r['planned_start'] = $p['planned_start'] ?? null;
            $r['planned_finish'] = $p['planned_finish'] ?? null;
            $r['planned_progress'] = $p ? self::plannedPct($p['planned_start'], $p['planned_finish'], $onDate) : null;
            $r['deviation'] = $r['planned_progress'] === null ? null : (float)$r['weight'] * ((float)$r['approved_progress'] - $r['planned_progress']) / 100;
        }
        return $rows;
    }

    /** Linear planned % of an activity at a date. */
    public static function plannedPct(string $start, string $finish, string $on): float
    {
        $s = strtotime($start);
        $f = strtotime($finish);
        $t = strtotime($on);
        if ($t <= $s) return 0.0;
        if ($t >= $f) return 100.0;
        return round(($t - $s) / max(1, $f - $s) * 100, 2);
    }

    public static function activeSchedule(int $projectId): ?array
    {
        return DB::one('SELECT * FROM schedules WHERE project_id = ? AND status = "approved" ORDER BY (kind = "recovery") DESC, reviewed_at DESC, id DESC LIMIT 1', [$projectId]);
    }

    public static function baseline(int $projectId): ?array
    {
        return DB::one('SELECT * FROM schedules WHERE project_id = ? AND kind = "baseline" AND status IN ("approved","superseded") ORDER BY id DESC LIMIT 1', [$projectId]);
    }

    /** @return array{actual:float,claimed:float,planned:?float,spi:?float,leaves:array} */
    public static function summary(int $projectId, ?string $onDate = null): array
    {
        $leaves = self::leaves($projectId, $onDate);
        $actual = $claimed = 0.0;
        $planned = null;
        foreach ($leaves as $l) {
            $actual += (float)$l['weight'] * (float)$l['approved_progress'] / 100;
            $claimed += (float)$l['weight'] * (float)$l['claimed_progress'] / 100;
            if ($l['planned_progress'] !== null) {
                $planned = ($planned ?? 0) + (float)$l['weight'] * $l['planned_progress'] / 100;
            }
        }
        $spi = ($planned !== null && $planned > 0.01) ? round($actual / $planned, 3) : null;
        return ['actual' => round($actual, 2), 'claimed' => round($claimed, 2), 'planned' => $planned === null ? null : round($planned, 2), 'spi' => $spi, 'leaves' => $leaves];
    }

    /** Planned S-curve points (monthly) for the active schedule. */
    public static function plannedCurve(int $projectId): array
    {
        $sch = self::activeSchedule($projectId);
        if (!$sch) return [];
        $items = DB::all('SELECT si.*, pw.weight FROM schedule_items si JOIN project_wbs pw ON pw.wbs_code = si.wbs_code AND pw.project_id = ? WHERE si.schedule_id = ?', [$projectId, $sch['id']]);
        if (!$items) return [];
        $start = min(array_column($items, 'planned_start'));
        $end = max(array_column($items, 'planned_finish'));
        $pts = [];
        for ($t = strtotime(date('Y-m-01', strtotime($start))); $t <= strtotime($end) + 31 * 86400; $t = strtotime('+1 month', $t)) {
            $d = date('Y-m-d', $t);
            $v = 0.0;
            foreach ($items as $i) {
                $v += (float)$i['weight'] * self::plannedPct($i['planned_start'], $i['planned_finish'], $d) / 100;
            }
            $pts[] = [$d, round($v, 2)];
        }
        return $pts;
    }

    public static function snapshot(int $projectId): void
    {
        $s = self::summary($projectId);
        DB::run('INSERT INTO progress_snapshots (project_id, snap_date, planned, actual, claimed, spi) VALUES (?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE planned = VALUES(planned), actual = VALUES(actual), claimed = VALUES(claimed), spi = VALUES(spi)',
            [$projectId, date('Y-m-d'), $s['planned'], $s['actual'], $s['claimed'], $s['spi']]);
    }
}
