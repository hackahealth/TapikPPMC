<?php
declare(strict_types=1);
// Exercise actual controller and evidence service with a synthetic transactional DB boundary.
namespace App\Core {
    final class Auth {
        public static string $role='controller'; public static bool $scope=true;
        public static function setUser(array $u):void {}
        public static function is(string ...$roles):bool { return in_array(self::$role,$roles,true); }
        public static function canViewProject(int $id):bool { return self::$scope && $id===7; }
    }
    final class DB {
        public static string $scopes='read,write'; public static bool $tx=false;
        public static array $visit=['id'=>71,'project_id'=>7,'status'=>'approved','checkin_at'=>'2026-01-02 09:00:00','reviewed_at'=>'2026-01-02 11:00:00'];
        public static array $leaves=[
            'A'=>['project_id'=>7,'wbs_code'=>'A','is_leaf'=>1,'approved_progress'=>30],
            'B'=>['project_id'=>7,'wbs_code'=>'B','is_leaf'=>1,'approved_progress'=>0],
            'C'=>['project_id'=>7,'wbs_code'=>'C','is_leaf'=>1,'approved_progress'=>20],
        ];
        public static array $checks=[['id'=>201,'visit_id'=>71,'wbs_code'=>'A']];
        public static array $minutes=['id'=>301,'visit_id'=>71,'definition_json'=>'{"rows":[{"wbs":"B"},{"wbs":"C"}]}','values_json'=>'{"rows":["Observed"," "]}','updated_at'=>'2026-01-02 10:30:00'];
        public static array $rows=[]; public static array $audit=[]; public static array $recalc=[]; public static int $snapshots=0; public static int $insertAttempts=0;
        public static function tx(callable $fn):mixed {
            $old=[self::$rows,self::$audit,self::$recalc,self::$snapshots];self::$tx=true;
            try{return $fn();}catch(\Throwable $e){[self::$rows,self::$audit,self::$recalc,self::$snapshots]=$old;throw $e;}finally{self::$tx=false;}
        }
        private static function lock(string $sql):void { if(!self::$tx||!str_contains($sql,'FOR UPDATE'))throw new \RuntimeException('missing transaction lock'); }
        public static function one(string $sql,array $args):?array {
            if(str_contains($sql,'FROM api_tokens'))return ['id'=>41,'user_id'=>9,'scopes'=>self::$scopes,'is_active'=>1,'last_used_at'=>date('Y-m-d H:i:s')];
            if(str_contains($sql,'FROM users'))return ['id'=>9,'role'=>Auth::$role];
            if(str_contains($sql,'FROM projects WHERE id = ? OR code = ?'))return ['id'=>7];
            self::lock($sql);
            if(str_contains($sql,'FROM projects'))return ['id'=>7];
            if(str_contains($sql,'FROM visits'))return self::$visit;
            if(str_contains($sql,'FROM project_wbs'))return self::$leaves[$args[1]]??null;
            if(str_contains($sql,'FROM visit_minutes'))return self::$minutes;
            throw new \RuntimeException('unexpected query '.$sql);
        }
        public static function all(string $sql,array $args):array {
            if(str_contains($sql,'FROM field_progress_approvals'))return array_values(array_filter(self::$rows,fn($r)=>$r['request_id']===$args[1]));
            self::lock($sql);
            if(str_contains($sql,'FROM visit_checks'))return self::$checks;
            throw new \RuntimeException('unexpected query '.$sql);
        }
        public static function insert(string $table,array $r):int {
            if(!self::$tx||$table!=='field_progress_approvals')throw new \RuntimeException('unauthorized write');
            self::$insertAttempts++;
            $id=count(self::$rows)+1;self::$rows[]=['id'=>$id]+$r;return $id;
        }
    }
    final class AuditLog {
        public static bool $fail=false;
        public static function write(string $a,string $e,int $id,array $details,int $actor,bool $strict):void {
            if(!DB::$tx||!$strict||self::$fail)throw new \RuntimeException('audit_failure');
            DB::$audit[]=['action'=>$a,'details'=>$details,'actor'=>$actor];
        }
    }
}
namespace App\Services {
    final class ProgressService {
        public static function recalcWbs(int $pid,string $wbs):void { if(!\App\Core\DB::$tx)throw new \RuntimeException('bad transaction');\App\Core\DB::$recalc[]=$wbs; }
        public static function snapshot(int $pid):void { \App\Core\DB::$snapshots++; }
        public static function summary(int $pid):array { return ['actual'=>42,'leaves'=>[]]; }
    }
}
namespace {
    final class ResponseSent extends RuntimeException { public function __construct(public array $body,public int $status) { parent::__construct('response'); } }
    function json_out(array $value,int $status=200):never{throw new ResponseSent($value,$status);}
    function now_utc():string{return '2026-01-02 12:00:00';}
    require __DIR__.'/../app/Services/FieldProgressEvidenceService.php';
    require __DIR__.'/../app/Controllers/ApiController.php';
    require __DIR__.'/../app/Services/AdminProgressService.php';
    use App\Core\DB; use App\Core\Auth; use App\Core\AuditLog; use App\Controllers\ApiController;
    $args=['visit_id'=>71,'date'=>'2026-01-02','request_id'=>'fixture-batch-0001','confirm'=>true,'items'=>[['wbs'=>'A','progress'=>44,'reason'=>'synthetic observation'],['wbs'=>'B','progress'=>0,'reason'=>'synthetic correction']]];
    function run(array $input):ResponseSent { $_SERVER['HTTP_AUTHORIZATION']='Bearer synthetic-only'; $_POST=$input;try{(new ApiController())->approveFieldProgress('LAB');}catch(ResponseSent $r){return $r;}throw new RuntimeException('missing response');}
    function eq(mixed $a,mixed $b):void{if($a!==$b)throw new RuntimeException('fixture mismatch '.json_encode([$a,$b]));}
    $bad=$args;$bad['items'][]=['wbs'=>'C','progress'=>10,'reason'=>'no saved observation'];
    $r=run($bad);eq($r->status,422);eq($r->body['error'],'wbs_not_in_visit');eq(DB::$insertAttempts,0);eq(DB::$rows,[]);eq(DB::$audit,[]);
    $original=[DB::$visit,DB::$checks,DB::$minutes];
    $r=run($args);eq($r->status,200);eq(count(DB::$rows),2);eq(DB::$recalc,['A','B']);eq(DB::$snapshots,1);
    eq(DB::$audit[0]['details']['items'][0]['evidence']['source'],'visit_check');
    eq(DB::$audit[0]['details']['items'][1]['evidence']['rows'][0]['observation_sha256'],hash('sha256','Observed'));
    eq(DB::$rows[1]['approved_progress'],0.0);eq([DB::$visit,DB::$checks,DB::$minutes],$original);
    $r=run($args);eq($r->body['replayed'],true);eq(DB::$insertAttempts,2);eq(count(DB::$audit),1);
    $conflict=$args;$conflict['items'][0]['progress']=45;$r=run($conflict);eq($r->body['error'],'request_id_conflict');
    $fresh=$args;$fresh['request_id']='fixture-batch-0002';
    DB::$scopes='read';eq(run($fresh)->status,403);DB::$scopes='read,write';
    Auth::$role='employer';eq(run($fresh)->status,403);Auth::$role='controller';
    Auth::$scope=false;eq(run($fresh)->status,403);Auth::$scope=true;
    eq(DB::$insertAttempts,2);
    AuditLog::$fail=true;try{run($fresh);throw new RuntimeException('expected audit failure');}catch(RuntimeException $e){eq($e->getMessage(),'audit_failure');}
    eq(count(DB::$rows),2);eq(DB::$recalc,['A','B']);eq(DB::$snapshots,1);eq(count(DB::$audit),1);eq([DB::$visit,DB::$checks,DB::$minutes],$original);
    echo "Field approval actual API fixture passed (atomic rejection, mixed evidence audit, replay, RBAC, strict audit rollback)\n";
    // Manager-only decisions use the real API and service, with no synthetic visit evidence.
    function adminRun(array $input):ResponseSent {
        $_SERVER['HTTP_AUTHORIZATION']='Bearer synthetic-only'; $_POST=$input;
        try{(new ApiController())->approveAdminProgress('LAB');}catch(ResponseSent $r){return $r;}
        throw new RuntimeException('missing response');
    }
    AuditLog::$fail=false; Auth::$role='admin';
    $direct=['date'=>'2026-01-02','request_id'=>'fixture-admin-0001','confirm'=>true,
        'items'=>[['wbs'=>'C','progress'=>100,'reason'=>'Manager assessment without attachment']]];
    $before=count(DB::$rows); $r=adminRun($direct);eq($r->status,200);
    eq(count(DB::$rows),$before+1);$row=end(DB::$rows);
    eq($row['source'],'admin_direct');eq($row['visit_id'],null);eq($row['approved_progress'],100.0);
    eq($r->body['progress']['actual'],42);eq(end(DB::$audit)['action'],'wbs.admin_approval');
    eq(adminRun($direct)->body['replayed'],true);eq(count(DB::$rows),$before+1);
    $conflict=$direct;$conflict['items'][0]['progress']=20;eq(adminRun($conflict)->body['error'],'request_id_conflict');
    $fresh=$direct;$fresh['request_id']='fixture-admin-0002';$fresh['items'][0]['progress']=0;
    $fresh['visit_id']=71;eq(adminRun($fresh)->status,200);$row=end(DB::$rows);eq($row['visit_id'],71);eq($row['approved_progress'],0.0);
    $bad=$fresh;$bad['request_id']='fixture-admin-0003';$bad['items'][]=['wbs'=>'MISSING','progress'=>50,'reason'=>'invalid item'];
    $before=count(DB::$rows);eq(adminRun($bad)->body['error'],'unknown_wbs_leaf');eq(count(DB::$rows),$before);
    $bad=$fresh;$bad['request_id']='fixture-admin-0004';$bad['items'][0]['progress']=101;
    eq(adminRun($bad)->body['error'],'invalid_item');eq(count(DB::$rows),$before);
    Auth::$role='controller';eq(adminRun($fresh)->status,403);Auth::$role='admin';
    DB::$scopes='read';eq(adminRun($fresh)->status,403);DB::$scopes='read,write';
    Auth::$scope=false;eq(adminRun($fresh)->status,403);Auth::$scope=true;
    $bad=$fresh;$bad['request_id']='fixture-admin-0005';$bad['date']='2026-01-03';
    eq(adminRun($bad)->body['error'],'approved_visit_and_date_required');
    $bad=$fresh;$bad['request_id']='fixture-admin-0006';$bad['confirm']=false;eq(adminRun($bad)->body['error'],'invalid_input');
    $bad=$fresh;$bad['request_id']='fixture-admin-0007';AuditLog::$fail=true;
    try{adminRun($bad);throw new RuntimeException('expected audit failure');}catch(RuntimeException $e){eq($e->getMessage(),'audit_failure');}
    eq(count(DB::$rows),$before);eq([DB::$visit,DB::$checks,DB::$minutes],$original);
    echo "Admin direct API fixture passed (all leaves, no attachment, optional visit, correction to zero, RBAC, atomicity, retry and audit rollback)\n";

}
