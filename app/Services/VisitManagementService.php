<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Jalali;

/** Manual visit administration. It never approves visits, progress or evidence. */
final class VisitManagementService
{
    public static function date(mixed $raw): string
    {
        if (!is_string($raw)) throw new \DomainException('bad_date');
        $raw = trim(latin_digits($raw));
        if (!preg_match('~^(\d{4})([/.-])(\d{1,2})\2(\d{1,2})$~D', $raw, $m)) throw new \DomainException('bad_date');
        [$y,$mo,$d] = [(int)$m[1],(int)$m[3],(int)$m[4]];
        if ($y >= 1900 && $y <= 2099 && checkdate($mo,$d,$y)) $date = sprintf('%04d-%02d-%02d',$y,$mo,$d);
        elseif ($y >= 1300 && $y <= 1499 && $mo >= 1 && $mo <= 12 && $d >= 1 && $d <= ($mo <= 6 ? 31 : 30)) {
            [$gy,$gm,$gd] = Jalali::toGregorian($y,$mo,$d);
            if (Jalali::fromGregorian($gy,$gm,$gd) !== [$y,$mo,$d]) throw new \DomainException('bad_date');
            $date = sprintf('%04d-%02d-%02d',$gy,$gm,$gd);
        } else throw new \DomainException('bad_date');
        // These are actual recorded visits. Future appointments belong in visit plans.
        if ($date > date('Y-m-d')) throw new \DomainException('future_visit_date');
        return $date;
    }

    public static function coordinates(array $b): array
    {
        $lat = $b['lat'] ?? null; $lng = $b['lng'] ?? null;
        if ($lat === null && $lng === null) return [null,null];
        if ((!is_int($lat) && !is_float($lat)) || (!is_int($lng) && !is_float($lng)) || !is_finite((float)$lat) || !is_finite((float)$lng) || abs($lat)>90 || abs($lng)>180)
            throw new \DomainException('bad_coordinates');
        return [(float)$lat,(float)$lng];
    }

    public static function canEdit(array $v): bool
    {
        return Auth::canViewProject((int)$v['project_id']) && (Auth::is('admin','controller') || (Auth::is('inspector') && (int)$v['inspector_id'] === Auth::id()));
    }

    /** Exact existing checklist row; WBS-only is accepted only when unambiguous. */
    public static function checkChanges(array $checks, array $rows): array
    {
        if (!array_is_list($checks) || count($checks)>200) throw new \DomainException('bad_checks');
        $out=[];
        foreach ($checks as $item) {
            if (!is_array($item) || array_is_list($item) || array_diff(array_keys($item),['check_id','wbs','result','progress','note','evidence_ids'])) throw new \DomainException('bad_check');
            $wbs=$item['wbs']??null;
            if (!is_string($wbs) || trim($wbs)==='' || strlen($wbs)>20) throw new \DomainException('bad_wbs');
            if (array_key_exists('check_id',$item) && (!is_int($item['check_id']) || $item['check_id']<=0)) throw new \DomainException('bad_check_id');
            $matches=array_values(array_filter($rows,fn($r)=>$r['wbs_code']===$wbs && (!isset($item['check_id']) || (int)$r['id']===$item['check_id'])));
            if (count($matches)!==1) throw new \DomainException(count($matches)>1?'ambiguous_check':'check_not_in_visit');
            $row=$matches[0]; $id=(int)$row['id'];
            if (isset($out[$id])) throw new \DomainException('duplicate_check');
            $set=[];
            if (array_key_exists('result',$item)) {
                if (!in_array($item['result'],['ok','nok','na'],true)) throw new \DomainException('bad_result');
                $set['result']=$item['result'];
            }
            if (array_key_exists('progress',$item)) {
                $p=$item['progress'];
                if ($p!==null && ((!is_int($p)&&!is_float($p)) || !is_finite((float)$p) || $p<0 || $p>100 || abs($p-round($p,2))>0.0000001)) throw new \DomainException('bad_progress');
                $set['observed_progress']=$p===null?null:round((float)$p,2);
            }
            if (array_key_exists('note',$item)) {
                if ($item['note']!==null && (!is_string($item['note']) || mb_strlen($item['note'])>500)) throw new \DomainException('bad_note');
                $set['note']=$item['note'];
            }
            $evidence=null;
            if (array_key_exists('evidence_ids',$item)) {
                $evidence=$item['evidence_ids'];
                if (!is_array($evidence)||!array_is_list($evidence)||count($evidence)>50) throw new \DomainException('bad_evidence');
                $seen=[];
                foreach ($evidence as $mid) { if (!is_int($mid)||$mid<1||isset($seen[$mid])) throw new \DomainException('bad_evidence'); $seen[$mid]=true; }
            }
            if (!$set && $evidence===null) throw new \DomainException('empty_check');
            $out[$id]=['before'=>$row,'set'=>$set,'evidence'=>$evidence];
        }
        return $out;
    }

    private static function lockedVisit(int $id): array
    {
        $v=DB::one('SELECT * FROM visits WHERE id=? FOR UPDATE',[$id]);
        if (!$v) throw new \OutOfBoundsException('not_found');
        if (!self::canEdit($v)) throw new \UnexpectedValueException('forbidden');
        if (!in_array($v['status'],['open','submitted','quarantined'],true)) throw new \UnexpectedValueException('not_editable');
        return $v;
    }

    public static function reschedule(int $id, string $date, string $reason, int $actor, int $token): void
    {
        DB::tx(function() use ($id,$date,$reason,$actor,$token) {
            $v=self::lockedVisit($id);
            // Live GPS/confirmed visits and plan-linked records require a separate reviewed correction.
            if ($v['source']!=='api' || !$v['checkout_at'] || $v['last_loc_at'] || $v['plan_id'] || $v['rep_confirmed_at']) throw new \UnexpectedValueException('recorded_visit_only');
            if (substr($v['checkin_at'],0,10)!==substr($v['checkout_at'],0,10)) throw new \UnexpectedValueException('recorded_visit_only');
            $new=['checkin_at'=>$date.substr($v['checkin_at'],10),'checkout_at'=>$date.substr($v['checkout_at'],10)];
            $before=['checkin_at'=>$v['checkin_at'],'checkout_at'=>$v['checkout_at']];
            if ($before===$new) return;
            DB::update('visits',$new,'id = ?',[$id]);
            AuditLog::write('visit.reschedule','visit',$id,['before'=>$before,'after'=>$new,'reason'=>$reason,'token'=>$token],$actor,true);
        });
    }

    public static function updateReport(int $id, array $b, int $actor, int $token): void
    {
        if (array_diff(array_keys($b),['summary','mode','checks'])) throw new \DomainException('bad_report');
        $checks=$b['checks']??[];
        if (!is_array($checks)|| (array_key_exists('checks',$b) && $b['checks']===null)) throw new \DomainException('bad_checks');
        $hasSummary=array_key_exists('summary',$b);
        if ($hasSummary && (!is_string($b['summary']) || mb_strlen($b['summary'])>20000)) throw new \DomainException('bad_summary');
        $mode=$b['mode']??'replace';
        if (!in_array($mode,['replace','append'],true)||(!$hasSummary && array_key_exists('mode',$b))) throw new \DomainException('bad_mode');
        if (!$hasSummary && !$checks) throw new \DomainException('empty_report');
        DB::tx(function() use ($id,$b,$checks,$hasSummary,$mode,$actor,$token) {
            $v=self::lockedVisit($id);
            $rows=DB::all('SELECT c.* FROM visit_checks c JOIN project_wbs pw ON pw.project_id=? AND pw.wbs_code=c.wbs_code JOIN wbs_items w ON w.code=c.wbs_code AND w.is_leaf=1 WHERE c.visit_id=? FOR UPDATE',[$v['project_id'],$id]);
            $changes=self::checkChanges($checks,$rows);
            // Resolve every evidence reference before any update. Never change media quarantine or location records.
            foreach ($changes as $change) foreach ($change['evidence']??[] as $mid) {
                $m=DB::one('SELECT * FROM visit_media WHERE id=? AND visit_id=? AND project_id=? FOR UPDATE',[$mid,$id,$v['project_id']]);
                if (!$m || $m['quarantine']==='rejected' || ($m['wbs_code']!==null && $m['wbs_code']!=='' && $m['wbs_code']!==$change['before']['wbs_code'])) throw new \DomainException('bad_evidence_scope');
            }
            $audit=[];
            foreach ($changes as $cid=>$change) {
                $old=$change['before']; $set=$change['set']; $e=$change['evidence'];
                $before=array_intersect_key($old,$set);
                if ($set) DB::update('visit_checks',$set,'id = ? AND visit_id = ?',[$cid,$id]);
                $entry=['check_id'=>$cid,'wbs'=>$old['wbs_code'],'before'=>$before,'after'=>$set];
                if ($e!==null) {
                    $entry['before_evidence']=array_map('intval',array_column(DB::all('SELECT media_id FROM visit_check_media WHERE check_id=? ORDER BY media_id',[$cid]),'media_id'));
                    DB::run('DELETE FROM visit_check_media WHERE check_id=?',[$cid]);
                    foreach ($e as $mid) DB::insert('visit_check_media',['check_id'=>$cid,'media_id'=>$mid]);
                    $entry['after_evidence']=$e;
                }
                $audit[]=$entry;
            }
            $details=['checks'=>$audit,'token'=>$token];
            if ($hasSummary) {
                $old=(string)($v['summary']??''); $sum=trim($b['summary']);
                $new=$mode==='append' && $old!=='' && $sum!=='' ? $old."\n\n".$sum : ($mode==='append' && $sum===''?$old:$sum);
                if (mb_strlen($new)>20000) throw new \DomainException('bad_summary');
                DB::update('visits',['summary'=>$new===''?null:$new],'id = ?',[$id]);
                // Limit log size: summaries are retained as hashes; check-level old/new fields remain explicit.
                $details['summary']=['before_sha256'=>hash('sha256',$old),'after_sha256'=>hash('sha256',$new),'mode'=>$mode];
            }
            // TEXT audit column is bounded (64 KiB); fail atomically rather than truncate.
            if (strlen(json_encode($details,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))>60000) throw new \DomainException('batch_too_large');
            AuditLog::write('visit.api_report','visit',$id,$details,$actor,true);
        });
    }
}
