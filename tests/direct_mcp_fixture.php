<?php
declare(strict_types=1);
// Only loaded by the temporary isolated HTTP test; never shipped in the deployment ZIP.
namespace App\Core {
    final class DB {
        public static function value(string $sql,array $args=[]): int { if(str_contains($sql,'FROM project_members'))return 1;throw new \RuntimeException('Unexpected fixture value query'); }
        public static function one(string $sql,array $args=[]):?array {
            if (str_contains($sql,'FROM api_tokens')) {
                $known=['read-token'=>'read','write-token'=>'read,write','revoked-token'=>null,'inactive-token'=>'read'];
                foreach ($known as $token=>$scope) if (hash_equals(hash('sha256',$token),$args[0])) {
                    return $scope===null?null:['id'=>5,'user_id'=>2,'scopes'=>$scope,'is_active'=>$token!=='inactive-token','last_used_at'=>gmdate('Y-m-d H:i:s')];
                }
                return null;
            }
            if (str_contains($sql,'FROM users')) return ['id'=>2,'full_name'=>'Synthetic inspector','role'=>'inspector','is_active'=>1];
            if(str_contains($sql,'FROM projects')) { if (($args[0]??null)==='LAB-7' || ($args[0]??null)===7) return ['id'=>7,'code'=>'LAB-7','name'=>'Fixture solar site','capacity_mw'=>10]; return ['id'=>9,'code'=>'LAB-9']; }
            if (str_contains($sql,'FROM visit_media')) return ['id'=>42,'user_id'=>2,'project_id'=>7,'visit_inspector_id'=>2,'visit_status'=>'approved','quarantine'=>'none','stored_path'=>'fixture.bin','original_name'=>'fixture.bin','sha256'=>hash('sha256','fixture')];
            throw new \RuntimeException('Unexpected fixture query: '.$sql);
        }
        public static function all(string $sql,array $args=[]):array {
            if (str_contains($sql,'FROM projects WHERE') && str_contains($sql,'capacity_mw')) { if(!str_contains($sql,'id IN (7)'))throw new \RuntimeException('scope missing'); return [['id'=>7,'code'=>'LAB-7','name'=>'نیروگاه راستین مهر آرمان نوین','investor'=>'راستین مهر','capacity_mw'=>10,'county'=>'Test county','status'=>'construction']]; }
            if (str_contains($sql,'FROM visits WHERE') && str_contains($sql,'DATE(checkin_at)')) return ($args[2]??'')==='2026-01-17'?[['id'=>99,'status'=>'quarantined']]:[];
            if (str_contains($sql,'FROM project_members')) return [['project_id'=>7]];
            throw new \RuntimeException('Unexpected fixture query: '.$sql);
        }
    }
    final class AuditLog { public static function write(...$args):void {} }
    final class Settings { public static function siteName():string {return 'Fixture';} }
}
namespace {
    // Bootstrap copied to a sandbox directory. No real install, database, network or credentials.
    define('APP_ROOT',dirname(__DIR__));define('APP_VERSION','fixture');
    spl_autoload_register(function(string $class):void {
        if(str_starts_with($class,'App\\')) require APP_ROOT.'/app/'.str_replace('\\','/',substr($class,4)).'.php';
    });
    require APP_ROOT.'/app/Core/functions.php';
    \App\Core\Config::load(['app'=>['url'=>'https://fixture.invalid']]);
    // The local HTTP fixture simulates a TLS-terminated request; actual deployment must use HTTPS.
    if (getenv('PPMC_TEST_HTTP')==='1') $_SERVER['HTTPS']='on';
}
