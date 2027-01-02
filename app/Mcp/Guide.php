<?php
declare(strict_types=1);
namespace App\Mcp;

/** Guidance is data, never an authorization grant. Core schemas remain the source of truth. */
final class Guide
{
    public const GROUPS = [
        'projects'=>['whoami','list_projects','get_project','get_documents','find_project'],
        'progress'=>['get_progress','approve_field_progress','approve_admin_progress','get_field_progress_history','set_project_wbs_dates','get_progress_report','review_progress_report','review_schedule','get_forecast','list_warnings'],
        'visits'=>['get_visits','get_visit','get_visit_minutes','preview_visit','create_visit','reschedule_visit','set_visit_checks','write_visit_report','review_visit','get_project_gallery','view_visit_media','upload_visit_media','audio_to_report','decide_quarantine_media','download_visit_minutes_docx','download_visit_minutes_pdf','find_inspector'],
        'reports'=>['list_reports','get_report','create_report','refresh_report','write_report_sections','get_queue','list_pending','review_document'],
        'accounts'=>['upsert_projects','upsert_user','list_users','delete_user','delete_project'],
        'system'=>['list_backups','run_backup','list_activity','verify_activity','ai_models','setup_bot','get_settings','update_settings','check_update','apply_update','reset_data'],
        'sms'=>['sms_status','sms_credit','sms_lines','sms_history','sms_delivery','sms_test','sms_test_otp','sms_send','sms_configure'],
    ];
    public const READ = ['whoami','list_projects','get_project','get_documents','find_project','find_inspector','get_progress','get_field_progress_history','get_progress_report','get_forecast','list_warnings','get_visits','get_visit','get_visit_minutes','get_project_gallery','view_visit_media','download_visit_minutes_docx','download_visit_minutes_pdf','list_reports','get_report','get_queue','list_pending','list_users','list_backups','list_activity','verify_activity','ai_models','get_settings','check_update','sms_status','sms_credit','sms_lines','sms_history','sms_delivery'];
    private const PLAN = [
        'projects'=>'ابتدا whoami، سپس find_project با نام کوتاه/ظرفیت. فقط پس از تطبیق نام و ظرفیت از شناسه واقعی برای get_project استفاده کنید.',
        'progress'=>'get_project سپس get_progress؛ WBS و درصدهای واقعی را بخوانید. درصد جدید را از شواهد معتبر و تصمیم صریح کاربر بگیرید؛ پس از ثبت get_progress و تاریخچه را بازخوانی کنید.',
        'visits'=>'find_project و get_visits؛ تاریخ واقعی عکس و نام بازرس را روشن کنید، find_inspector؛ پس از ثبت get_visit و get_visit_minutes. فایل را کلاینت از بایت واقعی منتقل کند؛ گزارش و شواهد در انتظار تأیید مدیر هستند.',
        'reports'=>'list_reports سپس get_report؛ از داده همان گزارش استفاده کنید. refresh_report را فقط برای دامنه موردنظر اجرا و get_report را بازخوانی کنید؛ گزارش را بدون دستور پر نکنید.',
        'accounts'=>'شناسه/نام دقیق و دامنه دسترسی را بازخوانی کنید. برای ساخت، ویرایش یا حذف، تغییر و هویت را پیش‌نمایش و با دستور روشن کاربر اقدام کنید.',
        'system'=>'ابتدا وضعیت و نقش را بررسی کنید. تغییر تنظیمات، بکاپ، نصب و پاک‌سازی فقط با درخواست روشن و کنترل‌های موجود؛ خطا یا نبود مدرک نصب، به معنی موفقیت نیست.',
        'sms'=>'ابتدا وضعیت و اعتبار و گیرنده واقعی را بررسی کنید. ارسال، آزمون و تغییر تنظیمات فقط با دستور صریح کاربر؛ سوابق را بازخوانی کنید.',
    ];
    private const AFTER = [
        'preview_visit'=>'در صورت can_create=true، نام پروژه، بازرس، تاریخ و خلاصه را با کاربر تطبیق دهید؛ در Lite با همان ورودی+preview_hash+confirm ثبت کنید.',
        'create_visit'=>'get_visit و get_visit_minutes با شناسه بازدید برگشتی؛ پروژه، تاریخ، بازرس، وضعیت و قرنطینه را مقایسه کنید.',
        'reschedule_visit'=>'get_visit و get_visit_minutes؛ تاریخ ذخیره‌شده را کنترل کنید.',
        'write_visit_report'=>'get_visit_minutes و get_visit؛ متن و بندها را کنترل کنید. پیش‌نویس ≠ تأیید.',
        'set_visit_checks'=>'get_visit؛ تک‌تک بندهای ارسالی و وضعیت را بازخوانی کنید.',
        'upload_visit_media'=>'get_visit و get_project_gallery؛ وجود media.id و هش/وضعیت قرنطینه را بازخوانی کنید. در صورت شکست، فایل را بارگذاری‌شده اعلام نکنید.',
        'review_visit'=>'get_visit؛ وضعیت ثبت‌شده را کنترل کنید.',
        'create_report'=>'get_report با ID برگشتی؛ پروژه و دوره را تطبیق دهید.',
        'refresh_report'=>'get_report؛ بررسی کنید متن و درصد خارج از دامنه تغییر نکرده باشد.',
        'write_report_sections'=>'get_report و متن هر بخش؛ موفقیت فقط با بازخوانی.',
        'approve_field_progress'=>'get_progress و get_field_progress_history؛ تغییر دقیق WBS و تاریخ را تطبیق دهید.',
        'approve_admin_progress'=>'get_progress و get_field_progress_history؛ تغییر دقیق WBS و تاریخ را تطبیق دهید.',
        'set_project_wbs_dates'=>'get_progress؛ تاریخ هر WBS را کنترل کنید.',
        'upsert_projects'=>'find_project و get_project؛ شناسه و مقادیر ذخیره‌شده را کنترل کنید.',
        'upsert_user'=>'list_users؛ شناسه، نقش و عضویت‌ها را کنترل کنید و رمز را افشا نکنید.',
        'delete_user'=>'list_users؛ حذف را تأیید کنید.',
        'delete_project'=>'find_project؛ حذف را تأیید کنید.',
        'sms_send'=>'sms_history و sms_delivery با شناسه برگشتی؛ ارسال را با تحویل اشتباه نگیرید.',
        'sms_test'=>'sms_history؛ تحویل را حدس نزنید.',
        'sms_test_otp'=>'sms_history؛ تحویل را حدس نزنید.',
        'sms_configure'=>'sms_status؛ تنظیمات را بازخوانی کنید.',
        'apply_update'=>'whoami و check_update؛ نسخه پس از نصب را کنترل کنید.',
        'update_settings'=>'get_settings؛ مقادیر مجاز را بازخوانی کنید.',
        'run_backup'=>'list_backups؛ وجود بکاپ و وضعیت را کنترل کنید.',
        'audio_to_report'=>'اگر apply=false باشد صرفاً پیشنهاد است. اگر apply=true و مجاز بود، get_visit_minutes را بازخوانی کنید.',
        'decide_quarantine_media'=>'get_visit یا get_project_gallery؛ وضعیت مدیا را کنترل کنید.',
        'review_progress_report'=>'get_progress_report و get_progress؛ فقط وضعیت و درصد ثبت شده را اعلام کنید.',
        'review_document'=>'get_documents و list_pending؛ وضعیت واقعی تأیید را کنترل کنید.',
        'review_schedule'=>'list_pending و get_progress؛ وضعیت برنامه را کنترل کنید.',
        'setup_bot'=>'پاسخ ثبت webhook و وضعیت را بررسی کنید؛ موفقیت سرویس خارجی را حدس نزنید.',
        'reset_data'=>'فقط مجوز صریح پاک‌سازی و تأیید لازم؛ نتیجه با list_projects و list_activity کنترل شود.',
    ];
    public static function instructions(bool $lite=false): string {
        return 'PPMC / تاپیک: پاسخ فارسی. ابتدا whoami سپس get_tool_guide برای گردش کار. این سرور تاریخ، ID، نوع JSON و مجوزها را کنترل می‌کند. ابتدا پروژه و بازرس را از جستجوی واقعی انتخاب کنید؛ اگر نتیجه مبهم است سؤال کنید. تاریخ را از عکس/کاربر بگیرید، نه امروز. arguments باید object باشد، نه رشته params_json. برای عکس، کلاینت باید بایت واقعی را منتقل کند؛ base64 نسازید. پیش‌نویس و قرنطینه با تأیید تفاوت دارند. تنها با پاسخ موفق ابزار و بازخوانی نتیجه ادعای ثبت کنید؛ درصد پیشرفت یا ID را حدس نزنید. ' . ($lite?'Lite: ابزارهای محدود و کم‌حجم؛ ابزارهای مدیریتی و عملیات پیشرفته در MCP کامل هستند.':'Full:  ابزارهای کامل؛ عملیات حساس فقط با درخواست صریح و نقش/مجوز مناسب.');
    }
    public static function topic(string $name): ?string { foreach(self::GROUPS as $group=>$names) if(in_array($name,$names,true))return $group;return null; }
    public static function readOnly(string $name): bool { return in_array($name,self::READ,true)||$name==='get_tool_guide'||$name==='preview_visit'; }
    public static function next(string $name): string {return self::AFTER[$name]??(self::readOnly($name)?'نتیجه واقعی را بررسی و شناسه یا اطلاعات لازم را برای گام بعد بردارید.':'پاسخ موفق و وضعیت ذخیره شده را از ابزار خواندنی مرتبط بازبینی کنید.');}
    public static function decorate(object $tool): object {
        $tool=clone $tool; $topic=self::topic($tool->name);
        if($topic!==null) $tool->description .= ' | '.(self::readOnly($tool->name)?'خواندنی':'تغییر/عملیات: فقط با دستور روشن').' | راهنما: get_tool_guide(tool="'.$tool->name.'").';
        return $tool;
    }
    public static function get(array $catalog,array $args,bool $lite): array {
        $by=[];foreach($catalog as $t)$by[$t->name]=$t;
        if(isset($args['tool'])) {
            $name=$args['tool']; if(!isset($by[$name]))throw new \InvalidArgumentException('Unknown or unavailable tool; use tools/list');
            $t=$by[$name];$topic=self::topic($name);
            return ['tool'=>$name,'topic'=>$topic,'description'=>$t->description,'read_only'=>self::readOnly($name),'inputSchema'=>$t->inputSchema,'workflow'=>$topic===null?'راهنمای یک گروه یا ابزار را درخواست کنید.':self::PLAN[$topic],'after'=>self::next($name),'example_only'=>self::example($t->inputSchema),'example_warning'=>'Synthetic schema example only. Never execute these placeholders; use real IDs and confirmed inputs.'];
        }
        if(isset($args['topic'])) {
            $topic=$args['topic'];if(!isset(self::GROUPS[$topic]))throw new \InvalidArgumentException('Unknown topic');
            return ['topic'=>$topic,'workflow'=>self::PLAN[$topic],'tools'=>array_values(array_intersect(self::GROUPS[$topic],array_keys($by))),'note'=>$lite?'ابزارهای خارج از Lite در MCP کامل قابل بررسی هستند.':'برای schema و مثال هر ابزار get_tool_guide(tool=نام) را اجرا کنید.'];
        }
        return ['instructions'=>self::instructions($lite),'topics'=>array_keys(self::GROUPS),'available_count'=>count($by),'server_date_tehran'=>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Tehran')))->format('Y-m-d'),'timezone'=>'Asia/Tehran','usage'=>'get_tool_guide({"topic":"visits"}) یا get_tool_guide({"tool":"create_visit"})'];
    }
    /** Schema-derived examples, never execute literal placeholders; use real IDs and ask if unclear. */
    private static function example(object $schema,string $key=''): mixed {
        if(isset($schema->enum))return $schema->enum[0];
        $type=is_array($schema->type??null)?$schema->type[0]:($schema->type??'object');
        if($type==='object'){$out=new \stdClass;foreach($schema->required??[] as $k)$out->$k=self::example($schema->properties->$k,$k);return $out;}
        if($type==='array')return array_fill(0,max(1,$schema->minItems??0),self::example($schema->items??(object)['type'=>'object'],$key));
        if($type==='integer')return max(1,$schema->minimum??1);
        if($type==='number')return max(0,$schema->minimum??0);
        if($type==='boolean')return false;
        if($type==='null')return null;
        if($key==='date')return '2026-01-15';
        if($key==='period')return '1405-08';
        if($key==='data_base64')return '<host file bytes; never generate>';
        if($key==='preview_hash')return str_repeat('0',64);
        if($key==='request_id')return 'EXAMPLE-DO-NOT-USE-0001';
        if(in_array($key,['id','project_id'],true))return 'LAB-7';
        if($key==='wbs')return '2.1.1';
        if($key==='query')return 'نیروگاه نمونه';
        if($key==='q')return 'نمونه';
        if($key==='confirm')return 'DELETE-ALL';
        return str_repeat('X',max(1,$schema->minLength??1));
    }
}
