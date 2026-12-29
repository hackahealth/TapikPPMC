<?php
declare(strict_types=1);
// Unit fixture exercising actual ProgressService logic (no production DB).
namespace App\Core {
    final class DB {
        public static ?float $direct = null;
        public static ?float $laterVisit = null;
        public static ?float $laterReport = null;
        public static ?float $laterDocument = null;
        public static array $write = [];
        public static function one(string $sql, array $params): ?array {
            if (!str_contains($sql,'field_progress_approvals') || !str_contains($sql,'v.status="approved"') || !str_contains($sql,'a.source="admin_direct"') || !str_contains($sql,'LEFT JOIN visits')) throw new \RuntimeException('invalidated visit must not participate');
            return self::$direct === null ? null : ['approved_progress'=>self::$direct,'created_at'=>'2026-01-02 00:00:00'];
        }
        public static function all(string $sql, array $params): array {
            if (str_contains($sql,'FROM documents')) {
                $docs = [['mdl_code'=>null,'status'=>'approved','approved_progress'=>75,'claimed_progress'=>80,'current_reviewed_at'=>'2026-01-01 00:00:00']];
                if (self::$laterDocument !== null) $docs[] = ['mdl_code'=>null,'status'=>'approved','approved_progress'=>self::$laterDocument,'claimed_progress'=>80,'current_reviewed_at'=>'2026-01-03 00:00:00'];
                return $docs;
            }
            throw new \RuntimeException('unexpected query '.$sql);
        }
        public static function value(string $sql, array $params): mixed {
            if (str_contains($sql,'MAX(c.observed_progress)')) {
                if (self::$direct !== null) {
                    if (!str_contains($sql,'v.reviewed_at > ?') || end($params)!=='2026-01-02 00:00:00') throw new \RuntimeException('old visit resurrected');
                    return self::$laterVisit;
                }
                return 60;
            }
            if (str_contains($sql,'FROM progress_report_items')) {
                if (!str_contains($sql,'r.reviewed_at > ?') || end($params)!=='2026-01-02 00:00:00') throw new \RuntimeException('old report resurrected');
                return self::$laterReport;
            }
            throw new \RuntimeException('unexpected query '.$sql);
        }
        public static function run(string $sql,array $params): void { self::$write=$params; }
    }
}
namespace App\Services {
    final class ProgressReportService {
        public static function latest(int $p,string $w): array { return [65,90]; }
    }
}
namespace {
    function now_utc(): string { return '2026-01-02 00:00:00'; }
    require __DIR__.'/../app/Services/ProgressService.php';
    $cases = [[null,null,null,null,75.0],[0.0,null,null,null,0.0],[88.25,null,null,null,88.25],[25.0,null,null,null,25.0],
              [25.0,41.0,null,null,41.0],[0.0,null,52.0,null,52.0],[0.0,null,null,33.0,33.0],
              [70.0,10.0,20.0,30.0,70.0],[0.0,null,null,null,0.0]];
    foreach ($cases as [$direct,$visit,$report,$doc,$expected]) {
        \App\Core\DB::$direct=$direct;
        \App\Core\DB::$laterVisit=$visit;
        \App\Core\DB::$laterReport=$report;
        \App\Core\DB::$laterDocument=$doc;
        \App\Services\ProgressService::recalcWbs(7,'TEST');
        if (\App\Core\DB::$write !== [$expected,90.0,'2026-01-02 00:00:00',7,'TEST']) throw new \RuntimeException('bad recalculation');
    }
    echo count($cases)." approval chronology cases OK (synthetic DB boundary)\n";
}
