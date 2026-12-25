<?php
declare(strict_types=1);
// Synthetic DB-edge integration fixture for actual service methods. No production data.
namespace App\Core {
    final class Auth {
        public static string $role='admin'; public static int $uid=1; public static bool $scope=true;
        public static function is(string ...$roles):bool { return in_array(self::$role,$roles,true); }
        public static function id():int { return self::$uid; }
        public static function canViewProject(int $id):bool { return self::$scope && $id===7; }
    }
    final class DB {
        public static array $visit=['id'=>81,'project_id'=>7,'inspector_id'=>2,'status'=>'quarantined','source'=>'api','checkin_at'=>'2026-01-02 09:00:00','checkout_at'=>'2026-01-02 09:00:00','last_loc_at'=>null,'plan_id'=>null,'rep_confirmed_at'=>null,'summary'=>'old'];
        public static array $checks=[1=>['id'=>1,'wbs_code'=>'A','result'=>'na','observed_progress'=>null,'note'=>null],2=>['id'=>2,'wbs_code'=>'A','result'=>'na','observed_progress'=>null,'note'=>null],3=>['id'=>3,'wbs_code'=>'B','result'=>'na','observed_progress'=>50,'note'=>null]];
        public static array $media=[11=>['id'=>11,'visit_id'=>81,'project_id'=>7,'wbs_code'=>'A','quarantine'=>'pending'],12=>['id'=>12,'visit_id'=>82,'project_id'=>7,'wbs_code'=>'A','quarantine'=>'none']];
        public static array $links=[]; public static array $audit=[]; public static bool $tx=false;
        public static function tx(callable $fn):mixed { $old=[self::$visit,self::$checks,self::$links,self::$audit];self::$tx=true;try{return $fn();}catch(\Throwable $e){[self::$visit,self::$checks,self::$links,self::$audit]=$old;throw $e;}finally{self::$tx=false;}}
        public static function one(string $sql,array $args):?array {
            if(str_contains($sql,'FROM visits')) {if(!self::$tx||!str_contains($sql,'FOR UPDATE'))throw new \Exception('lock'); return $args[0]===self::$visit['id']?self::$visit:null;}
            if(str_contains($sql,'FROM visit_media')) { $m=self::$media[$args[0]]??null; return $m && $m['visit_id']===$args[1] && $m['project_id']===$args[2]?$m:null; }
            throw new \Exception('unexpected query '.$sql);
        }
        public static function all(string $sql,array $args):array {
            if(str_contains($sql,'FROM visit_checks')) return array_values(self::$checks);
            if(str_contains($sql,'FROM visit_check_media')) return array_map(fn($id)=>['media_id'=>$id],self::$links[$args[0]]??[]);
            if(str_contains($sql,'FROM checklist_items')) return [['id'=>99,'wbs_code'=>'A','text'=>'fixture']];
            throw new \Exception('unexpected query '.$sql);
        }
        public static function update(string $table,array $set,string $where,array $args):int {
            if(!self::$tx)throw new \Exception('outside transaction');
            if($table==='visits')self::$visit=array_replace(self::$visit,$set);
            elseif($table==='visit_checks')self::$checks[$args[0]]=array_replace(self::$checks[$args[0]],$set);
            else throw new \Exception('unexpected write '.$table);
            return 1;
        }
        public static function run(string $sql,array $args):void { if(!self::$tx||!str_contains($sql,'DELETE FROM visit_check_media'))throw new \Exception('unexpected run');self::$links[$args[0]]=[]; }
        public static function insert(string $table,array $record):int {
            if(!self::$tx)throw new \Exception('outside transaction');
            if($table==='visits'){self::$visit=['id'=>81]+$record;return 81;}
            if($table==='visit_checks'){self::$checks[99]=['id'=>99]+$record;return 99;}
            if($table==='visit_check_media'){self::$links[$record['check_id']][]=$record['media_id'];return 1;}
            throw new \Exception('unexpected insert '.$table);
        }
    }
    final class AuditLog {
        public static bool $fail=false;
        public static function write(string $a,string $e,int $id,array $details,int $actor,bool $strict):void { if(!DB::$tx||!$strict||self::$fail)throw new \RuntimeException('audit_failure'); DB::$audit[]=['action'=>$a,'details'=>$details,'actor'=>$actor]; }
    }
}
namespace App\Services { final class Geo { public static function check(array $p,float $lat,float $lng):array { return ['inside'=>true,'distance'=>0]; } } }
namespace {
    function latin_digits(string $s):string{return strtr($s,array_combine(preg_split('//u','۰۱۲۳۴۵۶۷۸۹',-1,PREG_SPLIT_NO_EMPTY),str_split('0123456789')));}
    function now_utc():string{return '2026-01-03 00:00:00';}
    require __DIR__.'/../app/Core/Jalali.php'; require __DIR__.'/../app/Services/VisitManagementService.php'; require __DIR__.'/../app/Services/VisitService.php';
    use App\Core\DB; use App\Core\Auth; use App\Core\AuditLog; use App\Services\VisitManagementService as V; use App\Services\VisitService;
    function eq($a,$b){if($a!==$b)throw new \Exception('mismatch '.json_encode([$a,$b]));}
    function reject(callable $f,string $error):void{try{$f();}catch(\Throwable $e){eq($e->getMessage(),$error);return;}throw new \Exception('expected reject '.$error);}
    eq(V::date('2024-02-29'),'2024-02-29');eq(V::date('۱۴۰۳/۰۱/۰۱'),'2024-03-20');
    reject(fn()=>V::date('2024-02-31'),'bad_date');reject(fn()=>V::date('1402/12/30'),'bad_date');reject(fn()=>V::date('2099-01-01'),'future_visit_date');
    reject(fn()=>V::coordinates(['lat'=>12]),'bad_coordinates');reject(fn()=>V::coordinates(['lat'=>91,'lng'=>1]),'bad_coordinates');eq(V::coordinates(['lat'=>0,'lng'=>0]),[0.0,0.0]);
    V::reschedule(81,'2026-01-03','test',1,5);eq(DB::$visit['checkin_at'],'2026-01-03 09:00:00');eq(DB::$visit['id'],81);eq(DB::$audit[0]['details']['before']['checkin_at'],'2026-01-02 09:00:00');
    V::updateReport(81,['checks'=>[['check_id'=>1,'wbs'=>'A','progress'=>0,'result'=>'nok','evidence_ids'=>[11]],['check_id'=>3,'wbs'=>'B','progress'=>null,'note'=>'unknown']]],1,5);
    eq(DB::$checks[1]['observed_progress'],0.0);eq(DB::$checks[3]['observed_progress'],null);eq(DB::$checks[2]['result'],'na');eq(DB::$links[1],[11]);eq(DB::$media[11]['quarantine'],'pending');
    $before=[DB::$checks,DB::$visit,DB::$links,DB::$audit];
    reject(fn()=>V::updateReport(81,['summary'=>'bad','checks'=>[['check_id'=>1,'wbs'=>'A','progress'=>45],['check_id'=>999,'wbs'=>'B','progress'=>50]]],1,5),'check_not_in_visit');
    reject(fn()=>V::updateReport(81,['checks'=>[['wbs'=>'A','progress'=>50]]],1,5),'ambiguous_check');
    reject(fn()=>V::updateReport(81,['checks'=>[['check_id'=>1,'wbs'=>'B','progress'=>50]]],1,5),'check_not_in_visit');
    reject(fn()=>V::updateReport(81,['checks'=>[['check_id'=>1,'wbs'=>'A','evidence_ids'=>[12]]]],1,5),'bad_evidence_scope');
    foreach([true,-1,101,12.345,'0'] as $bad)reject(fn()=>V::updateReport(81,['checks'=>[['check_id'=>1,'wbs'=>'A','progress'=>$bad]]],1,5),'bad_progress');
    reject(fn()=>V::updateReport(81,['checks'=>[['check_id'=>1,'wbs'=>'A','progress'=>2],['check_id'=>1,'wbs'=>'A','progress'=>3]]],1,5),'duplicate_check');
    eq([DB::$checks,DB::$visit,DB::$links,DB::$audit],$before);
    Auth::$role='employer'; reject(fn()=>V::updateReport(81,['summary'=>'no'],1,5),'forbidden');
    Auth::$role='inspector';Auth::$uid=3;reject(fn()=>V::updateReport(81,['summary'=>'no'],3,5),'forbidden');
    Auth::$uid=2;Auth::$scope=false;reject(fn()=>V::updateReport(81,['summary'=>'no'],2,5),'forbidden');
    Auth::$scope=true; Auth::$role='admin';Auth::$uid=1;DB::$visit['status']='approved';reject(fn()=>V::updateReport(81,['summary'=>'no'],1,5),'not_editable');reject(fn()=>V::reschedule(81,'2026-01-03','reason',1,5),'not_editable');DB::$visit['status']='quarantined';
    AuditLog::$fail=true;reject(fn()=>V::updateReport(81,['summary'=>'bad','checks'=>[['check_id'=>1,'wbs'=>'A','progress'=>80]]],1,5),'audit_failure');eq([DB::$checks,DB::$visit,DB::$links,DB::$audit],$before);AuditLog::$fail=false;
    eq(VisitService::createRecorded(['id'=>7,'code'=>'LAB','lat'=>30,'lng'=>50],2,'2026-01-02',30,50,'test','api',1,5),81);
    eq(DB::$visit['inside'],0);eq(DB::$visit['status'],'quarantined');eq(DB::$checks[99]['wbs_code'],'A');
    echo "Issue #8 PHP synthetic DB-edge integration tests passed\n";
}
