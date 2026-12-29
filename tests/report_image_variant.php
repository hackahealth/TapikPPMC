<?php
declare(strict_types=1);
namespace App\Core {
    final class DB {
        public static array $row=[]; public static bool $approved=true;
        public static function one(string $sql,array $args=[]):?array {
            if (!str_contains($sql,'m.quarantine IN ("none","approved")') || !str_contains($sql,'v.status="approved"') || !str_contains($sql,'m.id=? AND m.project_id=?')) throw new \RuntimeException('unsafe media query');
            return self::$approved && $args===[25,106] ? self::$row : null;
        }
    }
}
namespace App\Services {final class FileStore {public static function path(string $p):string{return $p;}}}
namespace {
use App\Core\DB;
use App\Services\ReportMediaService as Media;
use App\Services\ReportImageVariant as Variant;
require __DIR__.'/../app/Services/ReportMediaService.php';
require __DIR__.'/../app/Services/ReportImageVariant.php';
function check($x,$msg){if(!$x)throw new RuntimeException($msg);}
check(extension_loaded('gd'),'GD required for variant tests');
$root=sys_get_temp_dir().'/ppmc-variant-'.bin2hex(random_bytes(6));mkdir($root,0700);define('APP_ROOT',$root);
function cleanup(string $p):void {if(is_dir($p)){foreach(scandir($p) as $f)if($f!=='.'&&$f!=='..')cleanup($p.'/'.$f);rmdir($p);}else unlink($p);}
try {
    $im=imagecreatetruecolor(2048,1536); mt_srand(7);
    for($y=0;$y<1536;$y+=8)for($x=0;$x<2048;$x+=8)imagefilledrectangle($im,$x,$y,$x+7,$y+7,mt_rand(0,0xffffff));
    imagestring($im,5,1700,1480,'2026-12-23 12:37:05',0xffffff);
    $path=$root.'/original.png';imagepng($im,$path,0);imagedestroy($im);
    $sha=hash_file('sha256',$path);$verified=['path'=>$path,'sha256'=>$sha];
    DB::$row=['stored_path'=>$path,'sha256'=>$sha];
    $report=['project_id'=>106,'data_json'=>json_encode(['monthly_photos'=>['images'=>[['kind'=>'photo','id'=>25,'project_id'=>106,'sha256'=>$sha]]]])];
    $approved=Media::find($report,'photo',25);check($approved!==null,'approved evidence scoped');
    $preview=Variant::resolve($approved,'photo','preview');$print=Variant::resolve($verified,'photo','print');
    check($preview['mime']==='image/jpeg'&&getimagesize($preview['path'])[0]===960,'preview size and MIME');
    check($print['mime']==='image/jpeg'&&getimagesize($print['path'])[0]===1280,'print size and MIME');
    check($preview['path']!==$print['path']&&filesize($preview['path'])<filesize($path),'separate smaller preview');
    check(Variant::resolve($verified,'photo','preview')===$preview,'warm cache same bytes and ETag');
    $sat=Variant::resolve($verified,'satellite','print');check($sat['mime']==='image/png'&&$sat['path']!==$print['path'],'lossless map variant');
    check(Variant::resolve($verified,'photo','original')['path']===$path&&hash_file('sha256',$path)===$sha,'original immutable');
    try{Variant::resolve($verified,'photo','../x');throw new RuntimeException('invalid profile accepted');}catch(InvalidArgumentException $e){}
    DB::$approved=false;check(Media::find($report,'photo',25)===null,'warm cache cannot bypass revoked approval');
    DB::$approved=true;check(Media::find(array_replace($report,['project_id'=>107]),'photo',25)===null,'cross project denied despite cache');
    file_put_contents($path,'tampered');check(Media::find($report,'photo',25)===null,'tampered original denied despite cache');
    echo 'Report image variant fixtures passed: '.filesize($path).' / '.filesize($preview['path']).' / '.filesize($print['path'])." bytes\n";
} finally {cleanup($root);}
}
