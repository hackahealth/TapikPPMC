<?php
declare(strict_types=1);
namespace App\Mcp;

final class Resolver
{
    public static function norm(string $s): string {
        $s=strtr($s,['ي'=>'ی','ى'=>'ی','ك'=>'ک','ۀ'=>'ه','ة'=>'ه','۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9','‌'=>' ','ـ'=>'']);
        $s=preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u','',$s);
        $s=mb_strtolower($s,'UTF-8');
        return trim(preg_replace('/[^\p{L}\p{N}.]+/u',' ',$s));
    }
    public static function projects(array $rows,string $query,?float $capacity=null): array {
        $q=self::norm($query);
        // Capacity abbreviations can be joined to the number: ۱۰م, 10MW, 10 مگاوات.
        if(preg_match('/(?:^|\s)(\d+(?:\.\d+)?)\s*(?:مگاوات|مگا\s+وات|mw|م)(?:\s|$)/u',$q,$m)){
            $mentioned=(float)$m[1];
            if($capacity!==null&&abs($capacity-$mentioned)>0.01)throw new \InvalidArgumentException('Conflicting capacity filters');
            $capacity=$mentioned;$q=trim(str_replace($m[0],' ',$q));
        }
        $parts=array_values(array_filter(explode(' ',$q),fn($t)=>!in_array($t,['','نیرو','نیروگاه','خورشیدی','پروژه','شرکت','مگاوات','mw','مگا','وات','م'],true)));
        if(!$parts && $capacity===null)throw new \InvalidArgumentException('Use a meaningful project name, code or capacity');
        $matches=[];
        foreach($rows as $r){
            if($capacity!==null&&(!isset($r['capacity_mw'])||abs((float)$r['capacity_mw']-$capacity)>0.01))continue;
            $name=self::norm((string)($r['name']??''));$hay=$name.' '.self::norm((string)($r['investor']??'')).' '.self::norm((string)($r['code']??''));
            foreach($parts as $t)if(!str_contains($hay,$t))continue 2;
            $matches[]=array_intersect_key($r,array_flip(['id','code','name','capacity_mw','county','status']));
        }
        return ['count'=>count($matches),'matches'=>array_slice($matches,0,20),'selection_required'=>true,'truncated'=>count($matches)>20,'note'=>'نام، ظرفیت و شناسه را تطبیق دهید؛ در صورت ابهام پروژه را انتخاب نکنید.'];
    }
    public static function inspectors(array $rows,string $query,?int $project=null): array {
        $q=self::norm($query);$terms=array_values(array_filter(explode(' ',$q),fn($t)=>!in_array($t,['','مهندس','بازرس','آقای','خانم','دکتر'],true)));
        if(!$terms)throw new \InvalidArgumentException('Use a meaningful inspector name');
        $matches=[];
        foreach($rows as $r){if(empty($r['is_active'])||!in_array($r['role']??'', ['admin','controller','inspector'],true))continue;
            $name=self::norm((string)($r['full_name']??''));foreach($terms as $t)if(!str_contains($name,$t))continue 2;
            if($project!==null && ($r['role']??'')==='inspector'&&!in_array($project,array_map('intval',$r['project_ids']??[]),true))continue;
            $matches[]=array_intersect_key($r,array_flip(['id','full_name','role']));
        }
        return ['count'=>count($matches),'matches'=>array_slice($matches,0,20),'selection_required'=>true,'note'=>'اعضای فعال؛ مجوز و برنامه بازدید در زمان ثبت دوباره بررسی می‌شود. در صورت نبود بازرس، حدس نزنید.'];
    }
}
