<?php
declare(strict_types=1);
namespace App\Services\Bot;

use App\Core\DB;
use App\Services\ProgressReportService as Progress;
use App\Services\Otp;

trait ProgressFlow
{
    private function progressFlow(string $chat,array $p,string $text,array $data,array $msg): void
    {
        $uid=(int)$this->user['id'];
        $pid=(int)$p['id'];
        $state=$this->state['state'];
        $start=$state==='plant';
        if ($start) {
            try {
                $data=['pid'=>$pid,'report'=>Progress::createDraft($pid,$uid)];
            } catch (\RuntimeException) {
                $this->reply($chat,'گزارش قبلی در حال بررسی است یا ایجاد پیش‌نویس ممکن نیست.');
                return;
            }
        }
        $r=DB::one("SELECT * FROM progress_reports WHERE id=? AND project_id=? AND status='draft'",[$data['report'],$pid]);
        if (!$r) { $this->expiredFlow($chat); return; }
        $items=array_column(Progress::items((int)$r['id']),null,'wbs_code');
        $menu=['keyboard'=>[[['text'=>'فهرست بندها'],['text'=>'ثبت نهایی گزارش']],[['text'=>'منوی اصلی']]],'resize_keyboard'=>true];
        $title=$p['name'].' · گزارش '.num($r['report_no'])."\n";
        if ($start || $text==='فهرست بندها') {
            $this->go($chat,'progress',$data);
            $out=$title;
            foreach ($items as $item) {
                $out.=$item['wbs_code'].' · '.$item['title'].' · '.($item['claimed_progress']??'—')."\n";
            }
            foreach (mb_str_split($out,3400) as $page) $this->bot->sendMessage($chat,$page);
            $this->bot->sendMessage($chat,"کد بند، درصد و توضیح را بنویسید. نمونه:\n2.1 40 اجرای فونداسیون\nسپس مدرک همان بند را پیوست کنید. برای ورود از MSP، فایل XML مطابق الگوی پایه را بفرستید.",$menu);
            return;
        }
        if ($text==='ثبت نهایی گزارش' || $state==='progress_sign') {
            if ($errors=Progress::submitProblems($r)) {
                $this->go($chat,'progress',$data);
                $this->bot->sendMessage($chat,implode("\n",$errors),$menu);
                return;
            }
            $otp=null;
            if (Otp::enabled()) {
                if ($state!=='progress_sign') {
                    $this->requestSignature($chat,'progress_sign',$data);
                    return;
                }
                $otp=$this->signatureCode($chat,'progress_sign',$data,$text);
                if (!$otp) return;
            }
            Progress::submit($r,$uid,$otp);
            $this->go($chat,null);
            $this->reply($chat,$title.'برای بررسی ارسال شد.');
            return;
        }
        $photo=!empty($msg['photo'])?end($msg['photo']):null;
        $file=$msg['document']??$photo??$msg['video']??null;
        if ($file) {
            $name=$file['file_name']??($photo?'photo.jpg':'video.mp4');
            $msp=strtolower(pathinfo($name,PATHINFO_EXTENSION))==='xml';
            if (!$msp && !isset($items[$data['wbs']??''])) {
                $this->bot->sendMessage($chat,'ابتدا کد بند و درصد را بنویسید.',$menu);
                return;
            }
            if (($file['file_size']??0)>52428800 || !($tmp=$this->bot->download($file['file_id']))) {
                $this->bot->sendMessage($chat,'دریافت فایل انجام نشد. سقف ربات ۵۰ مگابایت است.',$menu);
                return;
            }
            try {
                $upload=['tmp_name'=>$tmp,'name'=>$name];
                if ($msp) {
                    $n=Progress::fromMsp($r,$upload,$uid,true);
                    $result=num($n).' بند از XML وارد شد.';
                } else {
                    Progress::addFile($r,$data['wbs'],$upload,$uid,true);
                    $result='پیوست بند '.$data['wbs'].' ثبت شد.';
                }
            } catch (\Throwable) {
                $result='فایل پذیرفته نشد. نوع فایل یا الگوی MSP را بررسی کنید.';
            } finally { @unlink($tmp); }
            $this->bot->sendMessage($chat,$title.$result,$menu);
            return;
        }
        if (preg_match('/^([0-9.]+)\s+([0-9]+(?:\.[0-9]+)?)\s*[%٪]?\s*(.*)$/us',latin_digits($text),$m)
            && isset($items[$m[1]]) && (float)$m[2]<=100) {
            DB::update('progress_report_items',['claimed_progress'=>$m[2],'note'=>mb_substr($m[3],0,500)],'id=?',[$items[$m[1]]['id']]);
            $data['wbs']=$m[1];
            $this->go($chat,'progress',$data);
            $this->bot->sendMessage($chat,$title.'بند '.$m[1].' ذخیره شد. اکنون مستندات این بند را بفرستید.',$menu);
            return;
        }
        $this->bot->sendMessage($chat,'کد بند و درصد را مانند 2.1 40 وارد کنید.',$menu);
    }

    private function requestSignature(string $chat,string $step,array $data): void
    {
        $data['ref']=bin2hex(random_bytes(16));
        $result=Otp::send($this->user['mobile'],$step,$this->bot->platform,$data['ref'],(int)$this->user['id'],'امضای ارسال');
        if (!$result['ok']) {
            $this->bot->sendMessage($chat,'کد امضا ارسال نشد. پیش‌نویس محفوظ است.');
            return;
        }
        $this->go($chat,$step,$data);
        $this->bot->sendMessage($chat,'کد شش رقمی امضای ارسال را وارد کنید.',['keyboard'=>[[['text'=>'منوی اصلی']]],'resize_keyboard'=>true]);
    }

    private function signatureCode(string $chat,string $step,array $data,string $text): ?int
    {
        $otp=preg_match('/^\d{6}$/D',latin_digits($text)) ? Otp::verify($step,$this->bot->platform,$data['ref'],$text) : null;
        if (!$otp) $this->bot->sendMessage($chat,'کد صحیح نیست یا منقضی شده. برای شروع دوباره به منوی اصلی برگردید.');
        return $otp;
    }
}
