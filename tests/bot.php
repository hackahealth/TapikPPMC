<?php
declare(strict_types=1);
// CLI only. Requires an empty disposable MariaDB database. No outbound traffic.
namespace App\Services\Bot {
    function curl_init($url){ return $url; }
    function curl_setopt_array($c,$opts){
        if (isset($opts[CURLOPT_FILE])) fwrite($opts[CURLOPT_FILE],'%PDF synthetic');
        elseif (str_ends_with($c,'/sendMessage')) $GLOBALS['messages'][]=json_decode($opts[CURLOPT_POSTFIELDS],true);
    }
    function curl_getinfo($c,$key){return 200;}
    function curl_exec($c){return '{"ok":true,"result":{"file_path":"test.pdf"}}';}
    function curl_error($c){return '';}
    function curl_close($c){}
}
namespace App\Sms {
    function curl_init($url){return $url;}
    function curl_setopt_array($c,$opts){}
    function curl_setopt($c,$k,$v){$GLOBALS['sms'][]=json_decode($v,true);}
    function curl_exec($c){return '{"status":1,"data":{"messageId":42}}';}
    function curl_error($c){return '';}
    function curl_getinfo($c,$key){return 200;}
    function curl_close($c){}
}
namespace {
use App\Core\{Auth,Config,DB,Settings,Migrator};
use App\Services\Bot\{BotAccess,BotClient,BotHandler,Members};
use App\Services\{VisitCalendar,VisitPlanService,VisitService,ProjectService,MinutesService};

if (PHP_SAPI!=='cli' || !getenv('PPMC_TEST_SOCKET')) exit(1);
foreach (['RETURNTRANSFER','TIMEOUT','CONNECTTIMEOUT','CUSTOMREQUEST','HTTPHEADER','POSTFIELDS','POST','FILE','FOLLOWLOCATION'] as $i=>$c) if (!defined('CURLOPT_'.$c)) define('CURLOPT_'.$c,$i);
if (!defined('CURLINFO_HTTP_CODE')) define('CURLINFO_HTTP_CODE',99);
$temp=sys_get_temp_dir().'/ppmc-fixture-'.bin2hex(random_bytes(5));
mkdir($temp.'/storage/tmp',0700,true);
symlink(dirname(__DIR__).'/install',$temp.'/install');
define('APP_ROOT',$temp);
register_shutdown_function(function() use ($temp) {
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $item) $item->isLink() || !$item->isDir() ? unlink($item->getPathname()) : rmdir($item->getPathname());
    rmdir($temp);
});
spl_autoload_register(function($class){require dirname(__DIR__).'/app/'.str_replace('\\','/',substr($class,4)).'.php';});
require dirname(__DIR__).'/app/Core/functions.php';
date_default_timezone_set('Asia/Tehran');
Config::load(['app'=>['key'=>'test']]);
$pdo=new PDO('mysql:unix_socket='.getenv('PPMC_TEST_SOCKET').';charset=utf8mb4',getenv('USER'),'',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$db='ppmc_test_'.bin2hex(random_bytes(5));
$pdo->exec("CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(fn()=>$pdo->exec("DROP DATABASE $db"));
$pdo->exec("USE $db");
DB::setPdo($pdo);
if ($old=getenv('PPMC_TEST_PREVIOUS_SCHEMA')) $pdo->exec(file_get_contents($old));
Migrator::runSchema($pdo);
Migrator::runSchema($pdo);
function check($cond,$name){if (!$cond) throw new Exception($name); echo "OK $name\n";}
function message($pf,$chat,$m) {
    $b=new BotHandler(new BotClient($pf,'fake','https://invalid.test'));
    $b->handle(['message'=>['chat'=>['id'=>$chat,'type'=>'private'],'from'=>['id'=>$chat]]+(is_string($m)?['text'=>$m]:$m)]);
    return end($GLOBALS['messages'])['text']??'';
}
function login($pf,$chat,$mobile){
    message($pf,$chat,'/start');
    message($pf,$chat,['contact'=>['user_id'=>$chat,'phone_number'=>$mobile]]);
    $code=end($GLOBALS['sms'])['parameters'][0]['value'];
    check(!str_contains(message($pf,$chat,'000000'),'ورود موفق'),"reject bad OTP $pf");
    check(str_contains(message($pf,$chat,$code),'ورود موفق'),"login $pf");
}
Settings::set('sms_driver','smsir');
Settings::set('sms_cfg_smsir',json_encode(['api_key'=>'fake','line'=>'3000','template_id'=>'123']));
Settings::set('bale_token','test');
Settings::set('telegram_token','test');
$messages=$sms=[];
foreach(['applicant','inspector','admin'] as $i=>$role)DB::insert('users',['username'=>$role,'full_name'=>$role,'role'=>$role,'mobile'=>'0912000000'.$i,'password_hash'=>'x','created_at'=>now_utc()]);
foreach(['one','two','three'] as $i=>$code) {
    $pid=DB::insert('projects',['code'=>$code,'name'=>$code,'investor'=>'owner','status'=>'construction','created_at'=>now_utc()]);
    if ($i<2) foreach ([1,2] as $u) DB::insert('project_members',['user_id'=>$u,'project_id'=>$pid,'created_at'=>now_utc()]);
}
message('bale',11,['contact'=>['user_id'=>33,'phone_number'=>'09120000000']]);
check(!$sms,'foreign contact');
login('bale',11,'09120000000');
login('telegram',12,'09120000000');
check(!str_contains(message('telegram',12,'نیروگاه‌ها'),'three'),'scope');
message('bale',11,'نیروگاه‌ها');
check(str_contains(message('bale',11,'1'),'one'),'choose plant');
message('bale',11,'مدیریت رابط');
message('bale',11,'09120000004');
message('bale',11,'تأیید');
check(count(BotAccess::projects(4))===1,'liaison from menu');
check(BotAccess::delegate(2,1,'09120000004') && count(BotAccess::projects(4))===2,'shared liaison');
check(!BotAccess::delegate(1,4,'09120000005'),'no redelegation');
login('bale',14,'09120000004');
message('bale',14,'نیروگاه‌ها');
message('bale',14,'1');
message('bale',14,'ثبت یا اصلاح موقعیت');
message('bale',14,['location'=>['latitude'=>31.8,'longitude'=>54.3]]);
message('bale',14,'تأیید');
$p=DB::one('SELECT * FROM projects WHERE id=1');
check((float)$p['lat']===31.8,'pin by liaison');
check(BotAccess::delegate(1,1,'') && count(BotAccess::projects(4))===1,'independent revoke');
check(str_contains(message('bale',14,'وضعیت مدارک'),'معتبر نیست'),'recheck on action');
login('telegram',22,'09120000001');
message('telegram',22,'نیروگاه‌ها');
message('telegram',22,'1');
message('telegram',22,'تأیید نهایی موقعیت');
ProjectService::update(1,['lat'=>32]);
check((float)DB::value('SELECT lat FROM projects WHERE id=1')===31.8,'inspector location lock');
$period=VisitPlanService::period(0);
$plan=DB::insert('visit_plans',['period'=>$period,'planned_date'=>date('Y-m-d'),'status'=>'approved','inspector_id'=>2,'project_id'=>1,'created_at'=>now_utc()]);
$admin=DB::one('SELECT * FROM users WHERE id=3');
$tomorrow=date('Y-m-d',strtotime('+1 day'));
$future=DB::insert('visit_plans',['period'=>$period,'planned_date'=>$tomorrow,'status'=>'approved','inspector_id'=>2,'project_id'=>2,'created_at'=>now_utc()]);
DB::run("UPDATE visit_plans SET status='draft' WHERE id=?",[$plan]);
check(VisitCalendar::remind(new DateTimeImmutable('today 08:55'))['accepted']===0,'no early reminder');
check(VisitCalendar::remind(new DateTimeImmutable('today 09:00'))['accepted']===5,'two SMS and three connected bots');
check(VisitCalendar::remind(new DateTimeImmutable('today 09:15'))['accepted']===0,'no duplicates');
DB::run("UPDATE visit_plans SET status='cancelled' WHERE id=?",[$future]);
DB::run("UPDATE visit_plans SET status='approved' WHERE id=?",[$plan]);
check(count(VisitCalendar::events($admin,$period))===1,'monthly plan');
$days=VisitPlanService::days($period);
$events=VisitCalendar::events($admin,$period);
Auth::setUser($admin);
ob_start();
require dirname(__DIR__).'/app/Views/visit_plans/calendar.php';
$html=ob_get_clean();
check(str_contains($html,'inspector') && str_contains($html,'one') && substr_count($html,'<td ')%7===0,'calendar grid');
$rows=Members::rows();
ob_start();
require dirname(__DIR__).'/app/Views/users/bots.php';
$html=ob_get_clean();
check(str_contains($html,'telegram-2') && str_contains($html,'bale-1'),'member panel');
check(Members::act(3,'telegram-2','message','demo') && end($messages)['chat_id']==='22','admin message');
check(count(VisitCalendar::events(DB::one('SELECT * FROM users WHERE id=4'),$period,true))===0,'calendar scope');
check(VisitCalendar::shift('1404-12',1)==='1405-01','year boundary');
MinutesService::seed();
message('telegram',22,['location'=>['latitude'=>31.8,'longitude'=>54.3]]);
check((int)VisitService::openVisit(2)['plan_id']===$plan,'selected plant check-in');
$pdf=['document'=>['file_id'=>'test','file_name'=>'form.pdf']];
message('telegram',22,$pdf);
check(DB::value('SELECT type FROM visit_media LIMIT 1')==='file','visit attachment');
message('telegram',22,'صورت‌جلسه بازدید');
message('telegram',22,'مشاهده بازرس');
check((bool)DB::value('SELECT updated_at FROM visit_minutes'),'minutes');
message('telegram',22,'منوی اصلی');
message('telegram',22,'✅ پایان بازدید');
message('telegram',22,'گزارش آزمایشی بازدید');
$day=VisitCalendar::events($admin,$period)[date('Y-m-d')];
check(count($day)===1 && !$day[0]['plan'] && $day[0]['full_name']==='inspector','visit replaces plan');
DB::insert('wbs_items',['code'=>'2.1','title'=>'Test','evidence_type'=>'paper','weight'=>100]);
DB::insert('project_wbs',['project_id'=>2,'wbs_code'=>'2.1','weight'=>100]);
message('bale',14,'نیروگاه‌ها');
message('bale',14,'1');
message('bale',14,'ارسال سند یا نامه');
message('bale',14,'0');
message('bale',14,'1');
message('bale',14,'نامه تست');
message('bale',14,'پیشرفت ۳۰');
message('bale',14,$pdf);
message('bale',14,'📤 ارسال برای بررسی');
check(DB::value('SELECT status FROM documents LIMIT 1')==='draft','no unsigned submit');
message('bale',14,end($sms)['parameters'][0]['value']);
check(DB::value('SELECT status FROM documents LIMIT 1')==='submitted','signed document by liaison');
message('bale',14,'نیروگاه‌ها');
message('bale',14,'1');
message('bale',14,'گزارش پیشرفت جدید');
message('bale',14,'2.1 40');
message('bale',14,'ثبت نهایی گزارش');
check(DB::value('SELECT status FROM progress_reports LIMIT 1')==='draft','evidence required');
message('bale',14,$pdf);
message('bale',14,'ثبت نهایی گزارش');
message('bale',14,end($sms)['parameters'][0]['value']);
check(DB::value('SELECT status FROM progress_reports LIMIT 1')==='submitted','signed progress');
ProjectService::update(2,['lat'=>31.5,'lng'=>54.8]);
ProjectService::update(2,['lat'=>32.4]);
check((float)DB::value('SELECT lat FROM projects WHERE id=2')===31.5,'submitted report locks position');
check(Members::act(3,'bale-1','block'),'block');
check(!Members::act(3,'bale-1','message','demo'),'no message to blocked account');
$n=count($messages);
message('bale',11,'نیروگاه‌ها');
check(count($messages)===$n && str_contains(message('telegram',12,'نیروگاه‌ها'),'one'),'block isolated');
check(Members::act(3,'bale-1','unblock') && !BotAccess::allowed(DB::one('SELECT * FROM users WHERE id=1'),'bale'),'unblock requires login');
$next=DB::insert('visit_plans',['period'=>$period,'planned_date'=>$tomorrow,'status'=>'approved','inspector_id'=>2,'project_id'=>1,'created_at'=>now_utc()]);
ProjectService::update(1,['monitoring_paused'=>1]);
check(DB::value('SELECT status FROM visit_plans WHERE id=?',[$next])==='cancelled','cancel future visits');
check(count(VisitCalendar::events($admin,$period))===1,'history preserved');
check(!VisitService::canInspect(2,1) && count(VisitPlanService::demand())===2,'pause');
}
