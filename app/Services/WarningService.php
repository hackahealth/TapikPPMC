<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Jalali;

/** Early-warning rules, evaluated nightly by cron. */
final class WarningService
{
    public const RULES = [
        'spi' => 'شاخص عملکرد زمانی (SPI) پایین',
        'no_progress' => 'عدم ثبت پیشرفت تأییدشده',
        'permit' => 'انقضای مجوز اتصال',
        'no_baseline' => 'نبود برنامه پایه تأییدشده',
        'cod_risk' => 'خطر عدم بهره‌برداری در موعد',
        'no_visit' => 'بازدید میدانی انجام نشده',
        'doc_reject' => 'رد مکرر مدارک',
        'claim_gap' => 'فاصله ادعای متقاضی با پیشرفت تأییدشده',
        'quarantine' => 'مدارک قرنطینه بررسی‌نشده',
    ];

    public static function evaluate(array $p): array
    {
        if (!empty($p['monitoring_paused'])) return [];
        $found = [];
        $pid = (int)$p['id'];
        $age = (time() - strtotime($p['created_at'] . ' UTC')) / 86400;
        $done = $p['status'] === 'operating';
        $s = ProgressService::summary($pid);

        if ($s['spi'] !== null && !$done) {
            if ($s['spi'] < 0.75) $found['spi'] = ['red', 'SPI برابر ' . num($s['spi'], 2) . ' است (پیشرفت ' . num($s['actual'], 1) . '٪ در برابر برنامه ' . num($s['planned'], 1) . '٪).'];
            elseif ($s['spi'] < 0.9) $found['spi'] = ['yellow', 'SPI برابر ' . num($s['spi'], 2) . ' است.'];
        }
        $last = max(
            (string)DB::value('SELECT MAX(r.reviewed_at) FROM document_revisions r JOIN documents d ON d.id = r.document_id WHERE d.project_id = ? AND r.review_code IN ("A","B")', [$pid]),
            (string)DB::value('SELECT MAX(reviewed_at) FROM visits WHERE project_id = ? AND status = "approved"', [$pid]),
            $p['created_at']
        );
        $since = (time() - strtotime($last . ' UTC')) / 86400;
        if (!$done && $age > 60) {
            if ($since > 120) $found['no_progress'] = ['red', 'بیش از ' . fa_digits((int)$since) . ' روز است که پیشرفت تأییدشده جدیدی ثبت نشده است.'];
            elseif ($since > 60) $found['no_progress'] = ['yellow', fa_digits((int)$since) . ' روز بدون پیشرفت تأییدشده.'];
        }
        $exp = Jalali::parse((string)$p['connection_permit_validity']);
        if ($exp && !$done) {
            $d = (strtotime($exp) - time()) / 86400;
            if ($d < 0) $found['permit'] = ['red', 'اعتبار مجوز اتصال در ' . fa_digits(Jalali::format($exp)) . ' منقضی شده است.'];
            elseif ($d < 60) $found['permit'] = ['yellow', 'اعتبار مجوز اتصال تا ' . fa_digits((int)$d) . ' روز دیگر تمام می‌شود.'];
        }
        if (!$done && !ProgressService::baseline($pid) && $age > 30) {
            $found['no_baseline'] = [$age > 60 ? 'red' : 'yellow', 'برنامه پایه تأییدشده ثبت نشده است.'];
        }
        if (!$done && $p['cod_planned']) {
            $d = (strtotime($p['cod_planned']) - time()) / 86400;
            if ($d < 0 && $s['actual'] < 100) $found['cod_risk'] = ['red', 'موعد بهره‌برداری (' . fa_digits(Jalali::format($p['cod_planned'])) . ') گذشته و پیشرفت ' . num($s['actual'], 1) . '٪ است.'];
            elseif ($d < 90 && $s['actual'] < 70) $found['cod_risk'] = ['red', 'کمتر از ۳ ماه تا موعد بهره‌برداری و پیشرفت ' . num($s['actual'], 1) . '٪.'];
        }
        if (in_array($p['status'], ['site_prep', 'construction', 'grid', 'partial'], true)) {
            $lv = DB::value('SELECT MAX(checkin_at) FROM visits WHERE project_id = ? AND status IN ("submitted","approved")', [$pid]);
            $d = $lv ? (time() - strtotime($lv . ' UTC')) / 86400 : 999;
            if ($d > 60) $found['no_visit'] = ['red', $lv ? fa_digits((int)$d) . ' روز از آخرین بازدید گذشته است.' : 'هنوز بازدید میدانی ثبت نشده است.'];
            elseif ($d > 35) $found['no_visit'] = ['yellow', fa_digits((int)$d) . ' روز از آخرین بازدید گذشته است.'];
        }
        $rej = (int)DB::value('SELECT COUNT(*) FROM document_revisions r JOIN documents d ON d.id = r.document_id WHERE d.project_id = ? AND r.review_code IN ("C","D") AND r.reviewed_at > ?', [$pid, gmdate('Y-m-d', strtotime('-90 days'))]);
        if ($rej >= 3) $found['doc_reject'] = ['yellow', fa_digits($rej) . ' مدرک در ۹۰ روز اخیر رد یا برگشت داده شده است.'];
        if ($s['claimed'] - $s['actual'] > 10) $found['claim_gap'] = ['yellow', 'ادعای متقاضی ' . num($s['claimed'], 1) . '٪ و پیشرفت تأییدشده ' . num($s['actual'], 1) . '٪ است.'];
        $q = (int)DB::value('SELECT COUNT(*) FROM visit_media WHERE project_id = ? AND quarantine = "pending" AND created_at < ?', [$pid, gmdate('Y-m-d H:i:s', strtotime('-7 days'))]);
        if ($q) $found['quarantine'] = ['yellow', fa_digits($q) . ' مورد بیش از ۷ روز در قرنطینه مانده است.'];
        return $found;
    }

    /** Evaluate all projects; returns newly raised red warnings. */
    public static function run(): array
    {
        $newRed = [];
        foreach (DB::all('SELECT * FROM projects WHERE monitoring_paused=0') as $p) {
            $found = self::evaluate($p);
            $open = [];
            foreach (DB::all('SELECT * FROM warnings WHERE project_id = ? AND resolved_at IS NULL', [$p['id']]) as $w) $open[$w['rule']] = $w;
            foreach ($found as $rule => [$level, $msg]) {
                if (isset($open[$rule])) {
                    $upd = ['level' => $level, 'message' => $msg, 'last_seen' => now_utc()];
                    if ($level === 'red' && $open[$rule]['level'] !== 'red') { $upd['notified'] = 0; $newRed[] = [$p, $msg]; }
                    DB::update('warnings', $upd, 'id = ?', [$open[$rule]['id']]);
                    unset($open[$rule]);
                } else {
                    DB::insert('warnings', ['project_id' => $p['id'], 'rule' => $rule, 'level' => $level, 'message' => $msg, 'first_seen' => now_utc(), 'last_seen' => now_utc()]);
                    if ($level === 'red') $newRed[] = [$p, $msg];
                }
            }
            foreach ($open as $w) DB::update('warnings', ['resolved_at' => now_utc()], 'id = ?', [$w['id']]);
        }
        if ($newRed) {
            $txt = "هشدار زودهنگام (قرمز):\n";
            foreach (array_slice($newRed, 0, 15) as [$p, $m]) $txt .= '• ' . $p['code'] . ' ' . $p['investor'] . ': ' . $m . "\n";
            Notify::role(['admin', 'controller'], $txt, false);
        }
        return $newRed;
    }
}
