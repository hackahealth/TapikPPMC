<?php
declare(strict_types=1);
// Synthetic PHP regression test; no files or production DB are accessed.
namespace App\Core {
    final class DB {
        public static array $record;
        public static function one(string $sql, array $args):array {
            return ['id'=>7, 'code'=>'LAB', 'lat'=>32.3,'lng'=>54.1,'capacity_mw'=>20];
        }
        public static function insert(string $table,array $data):int {
            if ($table !== 'visit_media') throw new \RuntimeException('unexpected table');
            self::$record=$data; return 42;
        }
    }
    final class AuditLog {
        public static function write(...$args):void {}
    }
}
namespace App\Services {
    final class ImageStamp {
        public static function exif(string $path):array { return []; }
        public static function stamp(...$args):bool { throw new \RuntimeException('already stamped photo must not be changed'); }
    }
    final class FileStore {
        public static function storeFile(string $tmp,string $name,string $folder,bool $uploaded):array {
            return ['path'=>'fixture','name'=>$name,'sha256'=>hash('sha256','fixture'),'size'=>7];
        }
    }
}
namespace {
    use App\Services\VisitMediaMetadata as M;
    use App\Services\VisitService;
    use App\Core\DB;
    function now_utc():string { return gmdate('Y-m-d H:i:s'); }
    function check(bool $ok):void { if (!$ok) throw new \RuntimeException('assertion failed'); }
    require __DIR__.'/../app/Services/VisitMediaMetadata.php';
    require __DIR__.'/../app/Services/VisitService.php';
    require __DIR__.'/../app/Services/Geo.php';
    require __DIR__.'/../app/Core/Utm.php';
    $now=strtotime('2026-01-03T00:00:00Z');
    $meta=M::parse(['taken_at'=>'2026-01-02T13:20:42+03:30','lat'=>32.3,'lng'=>54.1],$now);
    check($meta===['lat'=>32.3,'lng'=>54.1,'taken_at'=>'2026-01-02 09:50:42']);
    check(M::parse([], $now)===['lat'=>null,'lng'=>null,'taken_at'=>null]);
    check(M::parse(['lat'=>0,'lng'=>0], $now)['lat']===0.0);
    foreach ([['lat'=>32.3],['lat'=>90,'lng'=>54.1],['lat'=>32.3,'lng'=>181],
        ['taken_at'=>'2026-02-31T13:20:42+03:30'],['taken_at'=>'2026-01-02T13:20:42'],
        ['taken_at'=>'2026-01-04T00:00:00Z']] as $bad) {
        try { M::parse($bad,$now); throw new \RuntimeException('invalid metadata accepted'); }
        catch (\InvalidArgumentException $expected) {}
    }
    $visit=['id'=>81,'project_id'=>7,'inside'=>0,'status'=>'approved','last_loc_at'=>null];
    $r=VisitService::attach($visit,1,'fixture','fixture.webp',null,$meta['lat'],$meta['lng'],null,'api','photo',true,$meta['taken_at']);
    check($r['quarantine']==='pending' && DB::$record['quarantine']==='pending');
    check(DB::$record['taken_at']===$meta['taken_at'] && DB::$record['created_at']!==$meta['taken_at']);
    check(DB::$record['stamped']===1 && DB::$record['sha256']===hash('sha256','fixture'));
    check(DB::$record['utm']!==null);
    $visit['inside']=1;
    $r=VisitService::attach($visit,1,'fixture','fixture.webp',null,$meta['lat'],$meta['lng'],null,'api','photo',true,$meta['taken_at']);
    check($r['quarantine']==='pending'); // claimed metadata does not become verified live GPS
    echo "Issue #21 metadata and quarantine fixture OK\n";
}
