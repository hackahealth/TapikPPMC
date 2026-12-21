<?php
declare(strict_types=1);
namespace App\Services\Bot;

use App\Core\AuditLog;
use App\Core\DB;
use App\Services\DocumentService;
use App\Services\MinutesService;
use App\Services\ProgressService;
use App\Services\ProjectService as PS;
use App\Services\VisitCalendar;
use App\Services\VisitPlanService as Plans;
use App\Services\VisitService as VS;

trait Panel
{
    use ProgressFlow;
    private function pages(string $chat,string $text): void
    {
        foreach (mb_str_split($text,3500) as $page) $this->reply($chat,$page);
    }

    private function plants(): array
    {
        return match ($this->user['role']) {
            'applicant'=>$this->myProjects(),
            'inspector'=>VS::projectsFor((int)$this->user['id']),
            'admin','controller'=>DB::all('SELECT * FROM projects ORDER BY row_no,id'),
            default=>[],
        };
    }

    private function plant(int $id): ?array
    {
        foreach ($this->plants() as $p) if ((int)$p['id']===$id) return $p;
        return null;
    }

    private function listPlants(string $chat,string $search='',int $page=0): void
    {
        $norm=fn($v)=>str_replace(['ي','ك'],['ی','ک'],mb_strtolower(latin_digits($v)));
        $rows=array_values(array_filter($this->plants(),fn($p)=>str_contains(
            $norm(implode(' ',[$p['code'],$p['name'],$p['county'],$p['investor'],$p['location_desc']])), $norm($search))));
        $slice=array_slice($rows,$page*10,10);
        $out="نیروگاه را انتخاب کنید یا نام، شهر، کد یا سرمایه‌گذار را بنویسید.\n";
        $keys=[];
        foreach ($slice as $i=>$p) {
            $out.=fa_digits($i+1).". {$p['name']} ({$p['code']}) · {$p['county']} · {$p['investor']}\n";
            $keys[]=[['text'=>($i+1).' · '.mb_substr($p['name'],0,28)]];
        }
        if (!$slice) $out.="موردی پیدا نشد.\n";
        $nav=[];
        if ($page) $nav[]=['text'=>'صفحه قبل'];
        if (count($rows)>($page+1)*10) $nav[]=['text'=>'صفحه بعد'];
        if ($nav) $keys[]=$nav;
        $keys[]=[['text'=>'منوی اصلی']];
        $this->go($chat,'plants',['ids'=>array_column($slice,'id'),'q'=>$search,'page'=>$page]);
        $this->bot->sendMessage($chat,$out,['keyboard'=>$keys,'resize_keyboard'=>true]);
    }

    private function card(string $chat,array $p): void
    {
        $pid=(int)$p['id'];
        $s=ProgressService::summary($pid);
        $text="{$p['name']} ({$p['code']})\n{$p['county']} · {$p['investor']}\nپیشرفت تأییدشده ".num($s['actual'],1)."٪\n";
        $point=$p['lat']!==null && $p['lng']!==null;
        $locked=PS::locationLocked($p);
        $coords=$p['lat'].','.$p['lng'];
        $text.=$point ? "موقعیت ".($locked?'(قفل)':'')." $coords\nمسیریابی https://www.google.com/maps/dir/?api=1&destination=$coords\n" : "موقعیت ثبت نشده است.\n";
        $keys=[];
        if ($p['monitoring_paused']) $text.="متوقف، خارج از پایش\n";
        if ($this->user['role']==='applicant') {
            $text.=$p['owner_member']?"نقش شما: متقاضی\n":"نقش شما: رابط\n";
            $keys[]=[['text'=>'آخرین گزارش'],['text'=>'وضعیت مدارک']];
            $keys[]=[['text'=>'گزارش پیشرفت جدید']];
            $keys[]=[['text'=>'ارسال سند یا نامه'],['text'=>'ارسال تصاویر و توضیحات']];
            if (!$locked && !$p['polygon_geojson']) $keys[]=[['text'=>'ثبت یا اصلاح موقعیت']];
            if ($p['owner_member']) $keys[]=[['text'=>'مدیریت رابط']];
        } else {
            $last=DB::one("SELECT v.checkin_at,u.full_name FROM visits v JOIN users u ON u.id=v.inspector_id WHERE v.project_id=? AND v.status IN ('approved','submitted') ORDER BY v.checkin_at DESC LIMIT 1",[$pid]);
            $text.="تماس: {$p['applicant_rep_name']} ".($p['applicant_rep_mobile'] ?: 'ثبت نشده')."\n";
            foreach (DB::all("SELECT u.full_name,u.mobile FROM users u JOIN project_members m ON u.id=m.user_id WHERE m.project_id=? AND u.is_active=1 AND u.role='applicant'",[$pid]) as $a) $text.=$a['full_name'].' '.($a['mobile']?:'—')."\n";
            $text.='آخرین بازدید: '.($last ? jdatetime($last['checkin_at']).' · '.$last['full_name'] : 'ندارد')."\n";
            $rule='نیاز ندارد';
            if (!$p['monitoring_paused'] && !in_array($p['status'],['operating','suspended'],true)) {
                if ($p['status']==='development') $rule='فصلی'.(!$last || strtotime($last['checkin_at'].' UTC')<=strtotime('-80 days')?'، موعد رسیده':'');
                else $rule=DB::value("SELECT 1 FROM warnings WHERE project_id=? AND level='red' AND resolved_at IS NULL",[$pid])?'دو بار در ماه':'یک بار در ماه';
            }
            $text.="تناوب بازدید: $rule";
            $liaison=DB::one('SELECT l.mobile FROM project_liaisons l JOIN users u ON u.id=l.user_id AND l.mobile=u.mobile JOIN project_members m ON m.user_id=l.owner_id AND m.project_id=l.project_id WHERE l.project_id=? AND u.is_active=1',[$pid]);
            if ($liaison) $text.="\nرابط: ".$liaison['mobile'];
            if ($point && !$p['location_approved_at'] && in_array($this->user['role'],['admin','inspector'],true)) $keys[]=[['text'=>'تأیید نهایی موقعیت']];
            if (!$p['monitoring_paused']) $keys[]=[['text'=>'شروع بازدید این نیروگاه','request_location'=>true]];
            if ($this->user['role']==='admin') $keys[]=[['text'=>$p['monitoring_paused']?'بازگشت به پایش':'توقف پایش']];
        }
        $keys[]=[['text'=>'نیروگاه‌ها'],['text'=>'منوی اصلی']];
        $this->go($chat,'plant',['pid'=>$pid,'coords'=>$coords]);
        $this->bot->sendMessage($chat,$text,['keyboard'=>$keys,'resize_keyboard'=>true]);
    }

    private function evidence(string $chat,int $pid,bool $report): void
    {
        $out='';
        if ($report) {
            $r=DB::one("SELECT title,content_json FROM reports WHERE project_id=? AND status='published' ORDER BY period DESC,id DESC LIMIT 1",[$pid]);
            if ($r) {
                $out=$r['title']."\n";
                foreach (json_decode((string)$r['content_json'],true) ?: [] as $part) if (is_string($part)) $out.=$part."\n";
            }
            $v=DB::one("SELECT summary,checkin_at FROM visits WHERE project_id=? AND status='approved' ORDER BY checkin_at DESC LIMIT 1",[$pid]);
            if ($v) $out.='آخرین بازدید تأییدشده '.jdatetime($v['checkin_at'])."\n".$v['summary']."\n";
            $r=DB::one("SELECT report_no,report_date,note,status FROM progress_reports WHERE project_id=? AND status<>'draft' ORDER BY report_date DESC,id DESC LIMIT 1",[$pid]);
            if ($r) $out.='گزارش پیشرفت '.num($r['report_no']).' · '.jdate($r['report_date']).' · '.(['submitted'=>'در بررسی','reviewed'=>'بررسی شده','returned'=>'برگشت داده شده'][$r['status']]??'')."\n".$r['note'];
        } else {
            foreach(DB::all('SELECT title,status FROM documents WHERE project_id=? ORDER BY id DESC',[$pid]) as $d) $out.=$d['title'].' — '.(DocumentService::STATUSES[$d['status']]??$d['status'])."\n";
            foreach(DB::all('SELECT original_name,quarantine FROM visit_media WHERE project_id=? AND user_id=? AND visit_id IS NULL ORDER BY id DESC',[$pid,$this->user['id']]) as $f) $out.=($f['original_name']?:'یادداشت').' — '.(['pending'=>'در انتظار','approved'=>'تأیید','rejected'=>'رد'][$f['quarantine']]??'ثبت شده')."\n";
        }
        $this->pages($chat,$out ?: 'موردی ثبت نشده است.');
    }

    private function calendarList(string $chat,string $period): void
    {
        $events=VisitCalendar::events($this->user,$period,true);
        $out=Plans::label($period)."\n";
        foreach ($events as $day=>$rows) {
            $out.="\n".jweekday($day).' '.jdate($day)."\n";
            foreach ($rows as $r) $out.="• {$r['name']} · ".($r['full_name']?:'بدون بازرس').' · '.$r['label']."\n";
        }
        $this->pages($chat,$out.($events?'':'بازدید یا برنامه‌ای ثبت نشده است.'));
        $this->go($chat,'calendar',['period'=>$period]);
        $this->bot->sendMessage($chat,'ماه را انتخاب کنید یا مثلاً ۱۴۰۵/۱۰ بنویسید.', ['keyboard'=>[[['text'=>'ماه قبل'],['text'=>'ماه جاری'],['text'=>'ماه بعد']],[['text'=>'منوی اصلی']]],'resize_keyboard'=>true]);
    }

    private function minutesForm(string $chat,string $text): void
    {
        $open=VS::openVisit((int)$this->user['id']);
        $d=$this->data();
        if (!$open || ($text!=='صورت‌جلسه بازدید' && ($d['visit']??null)!=$open['id']) || !($m=MinutesService::forVisit($open))) {
            $this->go($chat,null);
            $this->reply($chat,'بازدید باز یا قالب فعال در دسترس نیست.');
            return;
        }
        $fields=[];
        foreach (['header','rows','footer'] as $section) {
            foreach ($m['def'][$section]??[] as $i=>$f) if (empty($f['source'])) $fields[]=[$section,$i,$f['label']];
        }
        $index=$text==='صورت‌جلسه بازدید'?0:(int)$d['index'];
        if ($text!=='صورت‌جلسه بازدید' && isset($fields[$index])) {
            [$sec,$i]=$fields[$index];
            if ($text==='قبلی') $index=max(0,$index-1);
            else {
                if ($text!=='رد کردن') {
                    $m['values'][$sec][$i]=$text;
                    MinutesService::save($m,$m['values']);
                    AuditLog::write('minutes.bot','visit',$open['id'],['field'=>$sec,'index'=>$i],(int)$this->user['id']);
                }
                $index++;
            }
        }
        if (!isset($fields[$index])) {
            $this->go($chat,null);
            $this->reply($chat,'صورت‌جلسه ذخیره شد. برای ارسال گزارش به بررسی، پایان بازدید را بزنید.');
            return;
        }
        [$sec,$i,$label]=$fields[$index];
        $this->go($chat,'minutes',['visit'=>$open['id'],'index'=>$index]);
        $this->bot->sendMessage($chat,$open['name'].' · '.num($index+1).' از '.num(count($fields))."\n".$label."\n".($m['values'][$sec][$i]??''),
            ['keyboard'=>[[['text'=>'قبلی'],['text'=>'رد کردن']],[['text'=>'منوی اصلی']]],'resize_keyboard'=>true]);
    }

    private function panel(string $chat,array $msg,string $text,bool $edited): bool
    {
        $state=$this->state['state'];
        $d=$this->data();
        $role=$this->user['role'];
        $uid=(int)$this->user['id'];
        $app=$role==='applicant';
        $admin=$role==='admin';
        if ($edited) return $app || !isset($msg['location']) || !VS::openVisit($uid);
        if ($text==='منوی اصلی' || str_starts_with($text,'/start') || $text==='/cancel') {
            $this->go($chat,null);
            $this->reply($chat,'منوی اصلی · '.$this->user['full_name']);
            return true;
        }
        if ($text==='تقویم بازدید' || $text==='/calendar' || ($state==='calendar' && $text!=='')) {
            $period=VisitCalendar::period($text);
            if ($state==='calendar' && in_array($text,['ماه قبل','ماه بعد'],true)) $period=VisitCalendar::shift($d['period'],$text==='ماه قبل'?-1:1);
            $this->calendarList($chat,$period);
            return true;
        }
        if ($text==='نیروگاه‌ها' || $text==='/plants') {
            $this->listPlants($chat);
            return true;
        }
        if ($state==='plants' && $text!=='') {
            if (in_array($text,['صفحه قبل','صفحه بعد'],true)) $this->listPlants($chat,$d['q'],max(0,$d['page']+($text==='صفحه بعد'?1:-1)));
            elseif (preg_match('/^(\d+)(?: · .*|)$/u',latin_digits($text),$m) && isset($d['ids'][$m[1]-1]) && ($p=$this->plant((int)$d['ids'][$m[1]-1]))) $this->card($chat,$p);
            else $this->listPlants($chat,mb_substr($text,0,100));
            return true;
        }
        if ($admin && ($text==='اعضای ربات' || str_starts_with($text,'/member '))) {
            if (preg_match('/^\/member (bale-\d+|telegram-\d+) (block|unblock|message)(?: (.+))?$/sD',$text,$m)) {
                $ok=Members::act($uid,$m[1],$m[2],$m[3]??'');
                $this->reply($chat,$ok?'انجام شد.':'انجام نشد. وضعیت اتصال و متن را بررسی کنید.');
            } else {
                $out="به جای bale-12 شناسه عضو را بنویسید.\n/member bale-12 message متن پیام\n/member bale-12 block\n/member bale-12 unblock\n";
                foreach (Members::rows() as $key=>$r) $out.=$key.' · '.$r['name'].' · '.($r['blocked']?'مسدود':($r['ready']?'فعال':'ورود لازم'))."\n";
                $this->pages($chat,$out);
            }
            return true;
        }
        if (in_array($role,['admin','controller','inspector'],true)) {
            if ($text==='صورت‌جلسه بازدید' || ($state==='minutes' && $text!=='')) {
                $this->minutesForm($chat,$text);
                return true;
            }
            if (str_starts_with($text,'/check ')) {
                $open=VS::openVisit($uid);
                if ($open && preg_match('/^\/check (\d+) (ok|nok|na) (\d{1,3})(?: (.*))?$/uD',latin_digits($text),$m) && (int)$m[3]<=100
                    && DB::value('SELECT id FROM visit_checks WHERE id=? AND visit_id=?',[$m[1],$open['id']])) {
                    DB::update('visit_checks',['result'=>$m[2],'observed_progress'=>$m[3],'note'=>mb_substr($m[4]??'',0,500)],'id=? AND visit_id=?',[$m[1],$open['id']]);
                    $this->reply($chat,'نتیجه بند ذخیره شد.');
                } else $this->reply($chat,'شماره بند، نتیجه و درصد را بررسی کنید. نمونه: /check 12 ok 80');
                return true;
            }
        }
        if ($app && isset($d['doc'])) {
            $doc=DB::one('SELECT project_id,status FROM documents WHERE id=?',[$d['doc']]);
            if (!$doc || !in_array($doc['status'],['planned','draft','revise','approved_comments'],true)) return $this->expiredFlow($chat);
            $d['pid']=$doc['project_id'];
        }
        $p=isset($d['pid'])?$this->plant((int)$d['pid']):null;
        if (isset($d['pid']) && !$p) return $this->expiredFlow($chat);
        if ($app && isset($msg['location'])) {
            if ($state!=='pin' || !$p || PS::locationLocked($p) || $p['polygon_geojson']) return $this->expiredFlow($chat);
            $lat=(float)($msg['location']['latitude']??0);
            $lng=(float)($msg['location']['longitude']??0);
            if ($lat<24 || $lat>40 || $lng<44 || $lng>64) {
                $this->reply($chat,'مختصات خارج از محدوده معتبر است.');
                return true;
            }
            if (($msg['location']['live_period']??0)>0) {
                $this->bot->sendMessage($chat,'برای ثبت نیروگاه یک پین ثابت از نقشه بفرستید.');
                return true;
            }
            $this->go($chat,'pin_confirm',['pid'=>$p['id'],'lat'=>$lat,'lng'=>$lng]);
            $this->confirmButton($chat,"{$p['name']} · {$p['code']}\nثبت موقعیت $lat,$lng ؟");
            return true;
        }
        if (!$p) return false;
        $pid=(int)$p['id'];
        if ($app && (($state==='plant' && $text==='گزارش پیشرفت جدید') || in_array($state,['progress','progress_sign'],true))) {
            $this->progressFlow($chat,$p,$text,$d,$msg);
            return true;
        }
        if ($app && $state==='doc_sign') {
            if ($otp=$this->signatureCode($chat,'doc_sign',$d,$text)) $this->submitDoc($chat,$otp);
            return true;
        }
        if ($state==='plant') {
            if (!$app && (str_contains($text,'پایان بازدید') || str_contains($text,'چک‌لیست') || $text==='/finish')) {
                $this->go($chat,null);
                return false;
            }
            if ($app && $text==='ارسال سند یا نامه') return $this->afterProject($chat,'doc',$p);
            if ($app && $text==='ارسال تصاویر و توضیحات') return $this->afterProject($chat,'info',$p);
            if ($app && in_array($text,['آخرین گزارش','وضعیت مدارک'],true)) {
                $this->evidence($chat,$pid,$text==='آخرین گزارش');
                $this->card($chat,$p);
                return true;
            }
            if ($app && $text==='ثبت یا اصلاح موقعیت' && !PS::locationLocked($p) && !$p['polygon_geojson']) {
                $this->go($chat,'pin',['pid'=>$pid]);
                $this->bot->sendMessage($chat,"موقعیت {$p['name']} را از نقشه پیوست کنید یا در محل دکمه زیر را بزنید.",
                    ['keyboard'=>[[['text'=>'موقعیت فعلی من','request_location'=>true]],[['text'=>'منوی اصلی']]],'resize_keyboard'=>true]);
                return true;
            }
            if ($app && $text==='مدیریت رابط' && $p['owner_member']) {
                $mobile=DB::value('SELECT mobile FROM project_liaisons WHERE project_id=?',[$pid]) ?: 'ندارد';
                $this->go($chat,'liaison',['pid'=>$pid]);
                $this->bot->sendMessage($chat,"{$p['name']} · رابط فعلی: $mobile\nشماره موبایل رابط را بنویسید یا «حذف رابط» را بزنید.",
                    ['keyboard'=>[[['text'=>'حذف رابط'],['text'=>'منوی اصلی']]],'resize_keyboard'=>true]);
                return true;
            }
            if ($admin && in_array($text,['توقف پایش','بازگشت به پایش'],true)) {
                $this->go($chat,'pause_confirm',['pid'=>$pid,'paused'=>(int)($text==='توقف پایش')]);
                $this->confirmButton($chat,$p['name'].' · '.$text.($text==='توقف پایش'?' و لغو برنامه‌های آینده؟':'؟'));
                return true;
            }
            if (in_array($role,['admin','inspector'],true) && $text==='تأیید نهایی موقعیت') {
                if ($d['coords']!==$p['lat'].','.$p['lng']) return $this->expiredFlow($chat);
                $this->reply($chat,PS::approveLocation($p,$uid)?'موقعیت تأیید و قفل شد.':'تأیید انجام نشد.');
                $this->card($chat,$p);
                return true;
            }
            if (!$app && isset($msg['location']) && !$edited && ($active=VS::openVisit($uid)) && $active['project_id']!=$pid) {
                $this->reply($chat,'ابتدا بازدید قبلی را به پایان برسانید: '.$active['name']);
                $this->go($chat,null);
                return true;
            }
            if (!$app && isset($msg['location']) && !$edited && !VS::openVisit($uid) && !$p['monitoring_paused'] && $this->inspector($chat)) {
                $loc=$msg['location'];
                $result=VS::checkin($uid,$p,(float)$loc['latitude'],(float)$loc['longitude'],isset($loc['horizontal_accuracy'])?(float)$loc['horizontal_accuracy']:null,$this->bot->platform);
                $this->go($chat,null);
                $this->reply($chat,$p['name']."\n".$result['message']."\nتصویر فرم، فایل، صدا یا فیلم را بفرستید.");
                return true;
            }
            if (!$app && isset($msg['location']) && $p['monitoring_paused']) return $this->expiredFlow($chat);
            if ($text!=='') {
                $this->card($chat,$p);
                return true;
            }
        }
        if ($state==='liaison' && $app && $p['owner_member']) {
            $mobile=$text==='حذف رابط'?'':normalize_mobile($text);
            if ($text!=='حذف رابط' && !preg_match('/^09\d{9}$/D',$mobile)) {
                $this->bot->sendMessage($chat,'شماره معتبر وارد کنید.');
                return true;
            }
            $this->go($chat,'liaison_confirm',['pid'=>$pid,'mobile'=>$mobile]);
            $this->confirmButton($chat,$p['name'].' · '.($mobile?"دسترسی به اسناد، گزارش‌ها و ثبت موقعیت برای $mobile جایگزین رابط فعلی شود؟":'رابط حذف شود؟'));
            return true;
        }
        if (in_array($state,['liaison_confirm','pin_confirm','pause_confirm'],true)) {
            if ($text==='تأیید') {
                if ($state==='liaison_confirm' && $app && $p['owner_member']) {
                    $ok=BotAccess::delegate($pid,$uid,$d['mobile']);
                    $this->reply($chat,$ok?'دسترسی به‌روز شد. رابط با شماره خودش و /start وارد می‌شود.':'شماره یا مجوز رابط معتبر نیست.');
                } elseif ($state==='pin_confirm' && $app && !$p['polygon_geojson'] && !PS::locationLocked($p)) {
                    PS::update($pid,['lat'=>$d['lat'],'lng'=>$d['lng']]);
                } elseif ($state==='pause_confirm' && $admin) PS::update($pid,['monitoring_paused'=>$d['paused']]);
                else return $this->expiredFlow($chat);
            }
            $this->card($chat,$this->plant($pid)??$p);
            return true;
        }
        return false;
    }

    private function confirmButton(string $chat,string $text): void
    {
        $this->bot->sendMessage($chat,$text,['keyboard'=>[[['text'=>'تأیید'],['text'=>'منوی اصلی']]],'resize_keyboard'=>true]);
    }

    private function expiredFlow(string $chat): bool
    {
        $this->go($chat,null);
        $this->reply($chat,'این مرحله دیگر معتبر نیست. نیروگاه را دوباره انتخاب کنید.');
        return true;
    }
}
