<?php
declare(strict_types=1);
// Unit fixture exercising actual ProgressService logic (no production DB).
namespace App\Core {
    final class DB {
        public static ?float $direct = null;
        public static array $write = [];
        public static function all(string $sql, array $params): array {
            if (str_contains($sql,'FROM documents')) return [['mdl_code'=>null,'status'=>'approved','approved_progress'=>75,'claimed_progress'=>80]];
            throw new \RuntimeException('unexpected query '.$sql);
        }
        public static function value(string $sql, array $params): mixed {
            if (str_contains($sql,'MAX(c.observed_progress)')) return 60;
            if (str_contains($sql,'field_progress_approvals')) {
                if (!str_contains($sql,'v.status = "approved"')) throw new \RuntimeException('invalidated visit must not participate');
                return self::$direct;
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
    foreach ([[null,75.0],[0.0,0.0],[88.25,88.25],[25.0,25.0]] as [$direct,$expected]) {
        \App\Core\DB::$direct=$direct;
        \App\Services\ProgressService::recalcWbs(7,'TEST');
        if (\App\Core\DB::$write !== [$expected,90.0,'2026-01-02 00:00:00',7,'TEST']) throw new \RuntimeException('bad recalculation');
    }
    echo "4 recalculation cases OK (synthetic DB boundary)\n";
}
