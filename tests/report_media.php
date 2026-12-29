<?php
declare(strict_types=1);
namespace App\Core {
    final class DB {
        public static array $photos=[]; public static array $sat=[];
        public static function all(string $sql,array $args=[]):array {
            $photo=str_contains($sql,'FROM visit_media');
            if ($photo) {
                if (!str_contains($sql,'m.type="photo"') || !str_contains($sql,'v.status="approved"') || !str_contains($sql,'m.quarantine IN ("none","approved")') || !str_contains($sql,'v.project_id=m.project_id') || !str_contains($sql,'m.taken_at BETWEEN')) throw new \RuntimeException('unsafe photo select');
                $records=self::$photos;
            } else {
                if (!str_contains($sql,'m.report_status="approved"') || !str_contains($sql,'m.report_reviewed_by IS NOT NULL') || (!str_contains($sql,'m.captured_at BETWEEN') && !str_contains($sql,'m.captured_at < ?')) || !str_contains($sql,'m.report_reviewed_at IS NOT NULL')) throw new \RuntimeException('unsafe satellite select');
                $records=self::$sat;
            }
            $prior=str_contains($sql,'m.captured_at < ?');
            $pid=$args[$prior?1:2]??null;
            if ($pid!==null && !str_contains($sql,'m.project_id=?')) throw new \RuntimeException('missing project scope');
            if ($pid===null && !str_contains($sql,'p.monitoring_paused=0')) throw new \RuntimeException('missing portfolio scope');
            $rows=array_values(array_filter($records,fn($m)=>$m['eligible']&&!empty($m['stored_path'])&&!empty($m['sha256'])&&($prior?$m['captured_at']<$args[0]:$m['captured_at']>=$args[0]&&$m['captured_at']<=$args[1])&&($pid!==null?$m['project_id']===$pid:empty($m['paused']))));
            usort($rows,fn($a,$b)=>[$a['project_id'],$a['captured_at'],$a['id']]<=>[$b['project_id'],$b['captured_at'],$b['id']]);
            return $rows;
        }
        public static function one(string $sql,array $args=[]):?array {
            if (!str_contains($sql,'m.id=? AND m.project_id=?')) throw new \RuntimeException('unsafe lookup');
            foreach(str_contains($sql,'FROM visit_media')?self::$photos:self::$sat as $m) if ($m['id']===$args[0]&&$m['project_id']===$args[1]&&$m['eligible'])return $m;
            return null;
        }
    }
}
namespace App\Services {
    final class FileStore {public static function path(string $path):string{return $path;}}
    final class SatelliteService {public const SOURCES=['sentinel'=>'Sentinel'];}
}
namespace {
    use App\Core\DB;
    use App\Core\Docx;
    use App\Services\ReportMediaService as Media;
    use App\Services\ReportService as RS;
    require __DIR__.'/../app/Services/ReportMediaService.php';
    require __DIR__.'/../app/Services/ReportService.php';
    require __DIR__.'/../app/Core/Docx.php';
    function check($x,$label){if(!$x)throw new \RuntimeException($label);}
    $tmp=tempnam(sys_get_temp_dir(),'ppmcpic');
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0c0AAAAASUVORK5CYII=');
    file_put_contents($tmp,$png);
    $p=['id'=>1,'project_id'=>7,'captured_at'=>'2026-12-23 09:00:00','note'=>'field','sha256'=>hash('sha256',$png),'stored_path'=>$tmp,'code'=>'YZ-7','name'=>'Fixture','eligible'=>true];
    DB::$photos=[$p,array_replace($p,['id'=>2,'eligible'=>false]),array_replace($p,['id'=>3,'project_id'=>8]),array_replace($p,['id'=>4,'captured_at'=>'2026-11-23 00:00:00'])];
    $sat=array_replace($p,['id'=>11,'captured_at'=>'2026-12-23','source'=>'sentinel','resolution_m'=>10,'cloud_pct'=>2]);
    DB::$sat=[$sat,array_replace($sat,['id'=>12,'eligible'=>false])];
    $photos=Media::collect('photo',['id'=>7],'2026-12-22','2027-01-20');
    $sats=Media::collect('satellite',['id'=>7],'2026-12-22','2027-01-20');
    check(array_column($photos['images'],'id')===[1],'month project and quarantine');
    check(array_column($sats['images'],'id')===[11],'only approved satellite');
    DB::$sat=[
        array_replace($sat,['id'=>21,'captured_at'=>'2026-12-21']),
        array_replace($sat,['id'=>22,'captured_at'=>'2026-12-10']),
        array_replace($sat,['id'=>23,'captured_at'=>'2026-12-21','eligible'=>false]),
        array_replace($sat,['id'=>24,'captured_at'=>'2027-01-21']),
        array_replace($sat,['id'=>25,'captured_at'=>'2026-12-21','stored_path'=>'']),
        array_replace($sat,['id'=>31,'project_id'=>8,'captured_at'=>'2026-12-20']),
        array_replace($sat,['id'=>32,'project_id'=>8,'captured_at'=>'2026-12-23']),
        array_replace($sat,['id'=>41,'project_id'=>9,'captured_at'=>'2026-12-20','paused'=>true]),
    ];
    $ref=Media::collect('satellite',['id'=>7],'2026-12-22','2027-01-20');
    check(array_column($ref['images'],'id')===[21],'latest approved earlier capture only');
    check($ref['images'][0]['date']==='2026-12-21'&&$ref['images'][0]['reference']===true&&str_contains($ref['images'][0]['caption'],'دوره قبل'),'true capture date and prior label');
    check(Media::find(['project_id'=>7,'data_json'=>json_encode(['monthly_satellite'=>$ref])],'satellite',21)!==null,'reference is renderable');
    $satSections=json_encode([['key'=>'monthly_satellite','source'=>'monthly_satellite','type'=>'auto','title'=>'تصاویر ماهواره‌ای تأییدشده ماه']]);
    check(RS::sections(['status'=>'published','data_json'=>json_encode(['monthly_satellite'=>$ref]),'sections_json'=>$satSections])[0]['title']==='تصاویر ماهواره‌ای تأییدشده','reference heading matches snapshot');
    check(RS::sections(['status'=>'published','data_json'=>json_encode(['monthly_satellite'=>$sats]),'sections_json'=>$satSections])[0]['title']==='تصاویر ماهواره‌ای تأییدشده ماه','existing frozen heading unchanged');
    $overall=Media::collect('satellite',null,'2026-12-22','2027-01-20');
    check(array_column($overall['images'],'id')===[32,21],'per-project fallback, monthly priority, paused excluded');
    check(Media::collect('satellite',['id'=>10],'2026-12-22','2027-01-20')['images']===[],'no other project reference');
    DB::$sat=[$sat,array_replace($sat,['id'=>12,'eligible'=>false])];
    $r=['project_id'=>7,'data_json'=>json_encode(['monthly_photos'=>$photos,'monthly_satellite'=>$sats])];
    check(Media::find($r,'photo',1)!==null,'approved snapshot');
    check(Media::find($r,'photo',3)===null,'unlisted media');
    check(Media::find(array_replace($r,['project_id'=>8]),'photo',1)===null,'other project denied');
    DB::$sat[0]['eligible']=false;
    check(Media::find($r,'satellite',11)===null,'revoked approval denied');
    check(RS::canApprove(['status'=>'review','review_assignee_id'=>3],['id'=>3,'role'=>'controller']),'selected controller');
    check(!RS::canApprove(['status'=>'review','review_assignee_id'=>3],['id'=>1,'role'=>'admin']),'not selected admin');
    check(RS::canApprove(['status'=>'review'],['id'=>1,'role'=>'admin']),'admin default');
    check(!RS::canApprove(['status'=>'draft','review_assignee_id'=>3],['id'=>3,'role'=>'controller']),'draft cannot approve');
    check(!RS::canApprove(['status'=>'review','review_assignee_id'=>3],['id'=>3,'role'=>'applicant']),'applicant cannot approve');
    $sections=json_encode([['key'=>'monthly_photos','source'=>'monthly_photos','type'=>'auto']]);
    check(RS::sections(['status'=>'published','data_json'=>'{}','sections_json'=>$sections])===[],'old published report unchanged');
    check(count(RS::sections(['status'=>'draft','data_json'=>'{}','sections_json'=>$sections]))===1,'new section in draft');
    $d=new Docx();
    check($d->image($tmp),'embed PNG');
    $out=tempnam(sys_get_temp_dir(),'ppmcdocx');file_put_contents($out,$d->build('Fixture'));
    $z=new \ZipArchive();check($z->open($out)===true,'zip opens');
    check($z->getFromName('word/media/image1.png')===$png,'actual binary embedded');
    check(str_contains($z->getFromName('word/document.xml'),'r:embed="rIdImage1"'),'drawing references image');
    check(str_contains($z->getFromName('word/_rels/document.xml.rels'),'Target="media/image1.png"'),'relationship');
    $z->close();unlink($out);
    file_put_contents($tmp,'bad');check(Media::find($r,'photo',1)===null,'tampered file denied');unlink($tmp);
    echo "report media and approval tests passed\n";
}
