<?php
declare(strict_types=1);
// Only loaded by the temporary isolated HTTP test; never shipped in the deployment ZIP.
namespace App\Core {
    final class DB {
        public static function one(string $sql,array $args=[]):?array {
            if (str_contains($sql,'FROM api_tokens')) {
                $known=['read-token'=>'read','write-token'=>'read,write','revoked-token'=>null,'inactive-token'=>'read'];
                foreach ($known as $token=>$scope) if (hash_equals(hash('sha256',$token),$args[0])) {
                    return $scope===null?null:['id'=>5,'user_id'=>2,'scopes'=>$scope,'is_active'=>$token!=='inactive-token','last_used_at'=>gmdate('Y-m-d H:i:s')];
                }
                return null;
            }
            if (str_contains($sql,'FROM users')) return ['id'=>2,'full_name'=>'Synthetic inspector','role'=>'inspector','is_active'=>1];
            if (str_contains($sql,'FROM projects')) return ['id'=>9,'code'=>'LAB-9'];
            if (str_contains($sql,'FROM visit_media')) return ['id'=>42,'user_id'=>2,'project_id'=>7,'visit_inspector_id'=>2,'visit_status'=>'approved','quarantine'=>'none','stored_path'=>'fixture.bin','original_name'=>'fixture.bin','sha256'=>hash('sha256','fixture')];
            throw new \RuntimeException('Unexpected fixture query: '.$sql);
        }
        public static function all(string $sql,array $args=[]):array {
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
