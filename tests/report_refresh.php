<?php
declare(strict_types=1);
namespace App\Core {
    final class Auth {public static function is(string ...$roles):bool{return in_array('controller',$roles,true);}}
    final class AuditLog {public static array $events=[];public static function write(...$args):void{self::$events[]=$args;}}
    final class DB {
        public static array $r=[]; public static array $template=[]; public static int $writes=0;public static bool $locked=false;
        public static function tx(callable $fn):mixed {self::$locked=true;try{return $fn();}finally{self::$locked=false;}}
        public static function one(string $sql,array $args=[]):?array {
            if(str_contains($sql,'FROM reports')){if(!self::$locked||!str_contains($sql,'FOR UPDATE'))throw new \RuntimeException('no row lock');return $args[0]===90?self::$r:null;}
            if(str_contains($sql,'FROM report_templates'))return self::$template;
            if(str_contains($sql,'FROM projects'))return ['id'=>106];
            throw new \RuntimeException($sql);
        }
        public static function update(string $table,array $data,string $where,array $args=[]):int {
            if(!self::$locked||$table!=='reports'||$where!=='id=? AND status="draft"'||$args!==[90]||array_keys($data)!==['data_json','updated_at'])throw new \RuntimeException('unsafe write');
            self::$writes++; self::$r=array_replace(self::$r,$data);return 1;
        }
    }
}
namespace App\Services {
    final class VisitPlanService {public static function days(string $p):array{return ['2026-12-22','2027-01-20'];}}
    final class ReportMediaService {
        public static bool $approved=false;
        public static function collect(string $kind,?array $p,string $from,string $to):array {
            if($p!==['id'=>106]||$from!=='2026-12-22'||$to!=='2027-01-20')throw new \RuntimeException('wrong scope');
            return ['images'=>self::$approved&&$kind==='photo'?[['id'=>25,'kind'=>'photo','project_id'=>106]]:[],'note'=>''];
        }
    }
}
namespace {
    use App\Core\DB;use App\Core\AuditLog;use App\Services\ReportService as RS;use App\Services\ReportMediaService as Media;
    function now_utc():string{return '2026-12-29 08:00:00';}
    function check($x,$msg){if(!$x)throw new \RuntimeException($msg);}
    require __DIR__.'/../app/Services/ReportService.php';
    $before=['_meta'=>['built_at'=>'2026-12-22 00:00:00'],'progress'=>['kpi'=>['actual'=>92]],'monthly_photos'=>['images'=>[],'note'=>''],'monthly_satellite'=>['images'=>[],'note'=>'']];
    DB::$r=['id'=>90,'status'=>'draft','project_id'=>106,'template_id'=>1,'period'=>'1405-10','data_json'=>json_encode($before),'content_json'=>'{"summary":"manual text"}','approved_by'=>null,'review_assignee_id'=>null];
    DB::$template=['sections_json'=>json_encode([['type'=>'auto','source'=>'monthly_photos','key'=>'monthly_photos'],['type'=>'auto','source'=>'monthly_satellite','key'=>'monthly_satellite'],['type'=>'auto','source'=>'progress','key'=>'progress']])];
    $out=RS::refreshDraft(90,'media',7,8);check($out['updated']===[]&&DB::$writes===0,'no-op before approval');
    Media::$approved=true;$out=RS::refreshDraft(90,'media',7,8);$data=json_decode(DB::$r['data_json'],true);
    check($out['updated']===['monthly_photos']&&$data['monthly_photos']['images'][0]['id']===25,'approved image included');
    check($data['progress']===$before['progress']&&DB::$r['content_json']==='{"summary":"manual text"}'&&DB::$r['status']==='draft'&&DB::$r['approved_by']===null,'manual, KPI and status unchanged');
    check(count(AuditLog::$events)===1,'audit');
    check(RS::refreshDraft(90,'media',7,8)['updated']===[]&&DB::$writes===1,'idempotent');
    foreach(['review','approved','published'] as $status){DB::$r['status']=$status;try{RS::refreshDraft(90,'media',7,8);throw new \RuntimeException('frozen report modified');}catch(\DomainException $e){check($e->getMessage()==='not_editable','frozen denied');}}
    DB::$r['status']='draft';Media::$approved=false;RS::refreshDraft(90,'media',7,8);check(json_decode(DB::$r['data_json'],true)['monthly_photos']['images']===[],'revoked photo removed');
    echo "Report snapshot refresh fixtures passed\n";
}
