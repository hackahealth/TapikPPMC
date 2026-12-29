<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/** Immutable report references to private, reviewed photographic evidence. */
final class ReportMediaService
{
    private static function query(string $kind): string
    {
        return match($kind) {
            'photo' => 'SELECT m.id,m.project_id,m.taken_at AS captured_at,m.body AS note,m.sha256,m.stored_path,p.code,p.name FROM visit_media m JOIN visits v ON v.id=m.visit_id AND v.project_id=m.project_id JOIN projects p ON p.id=m.project_id WHERE m.type="photo" AND m.quarantine IN ("none","approved") AND v.status="approved"',
            'satellite' => 'SELECT m.id,m.project_id,m.captured_at,m.note,m.sha256,m.stored_path,p.code,p.name,m.source,m.resolution_m,m.cloud_pct FROM satellite_images m JOIN projects p ON p.id=m.project_id WHERE m.report_status="approved" AND m.report_reviewed_by IS NOT NULL AND m.report_reviewed_at IS NOT NULL',
            default => throw new \InvalidArgumentException('invalid report image type'),
        };
    }

    private static function metadata(string $kind,array $m): array
    {
        $note = mb_substr((string)($m['note'] ?? ''),0,500);
        if ($kind==='satellite') {
            $note = (SatelliteService::SOURCES[$m['source']] ?? $m['source'])
                . ($m['resolution_m']!==null ? '؛ تفکیک مکانی: '.$m['resolution_m'].' متر' : '')
                . ($m['cloud_pct']!==null ? '؛ ابر: '.$m['cloud_pct'].'٪' : '')
                . ($note!==''?'؛ '.$note:'');
        }
        return ['kind'=>$kind,'id'=>(int)$m['id'],'project_id'=>(int)$m['project_id'],'project'=>$m['code'].' — '.$m['name'],
            'date'=>substr((string)$m['captured_at'],0,10),'caption'=>$note,'sha256'=>(string)$m['sha256']];
    }

    public static function collect(string $kind,?array $p,string $from,string $to): array
    {
        $date=$kind==='photo'?'m.taken_at':'m.captured_at';
        $scope=$p?' AND m.project_id=?':' AND p.monitoring_paused=0';
        $valid=' AND m.stored_path IS NOT NULL AND m.stored_path <> "" AND m.sha256 IS NOT NULL';
        $order=' ORDER BY p.row_no,m.project_id,'.$date.',m.id';
        $args=[$from,$kind==='photo'?$to.' 23:59:59':$to];
        if ($p) $args[]=(int)$p['id'];
        $sql=self::query($kind).' AND '.$date.' BETWEEN ? AND ?'.$scope.$valid.$order;
        $images=[];
        $covered=[];
        foreach(DB::all($sql,$args) as $m) {
            $images[]=self::metadata($kind,$m);
            $covered[(int)$m['project_id']]=true;
        }
        // A satellite capture is not necessarily available each month. For each
        // project without an approved in-period capture, use the latest approved
        // capture strictly before the period. Never use a future or pending image.
        if ($kind==='satellite' && (!$p || !$images)) {
            $args=[$from];
            if ($p) $args[]=(int)$p['id'];
            $sql=self::query($kind).' AND '.$date.' < ?'.$scope.$valid.$order;
            $prior=[];
            foreach(DB::all($sql,$args) as $m) {
                $pid=(int)$m['project_id'];
                if (isset($covered[$pid])) continue;
                // Ascending date and id: the final row is the latest per project.
                $prior[$pid]=$m;
            }
            foreach($prior as $m) {
                $image=self::metadata($kind,$m);
                $image['reference']=true;
                $image['caption']='تصویر مرجع از دوره قبل؛ '.$image['caption'];
                $images[]=$image;
            }
        }
        return ['images'=>$images,'note'=>$images?'':($kind==='photo'?'در این ماه تصویری از بازدیدهای تأییدشده ثبت نشده است.':'تا پایان دوره گزارش، تصویر ماهواره‌ای تأییدشده‌ای وجود ندارد.')];
    }

    /** Require a matching snapshot reference, correct project scope, current approval and unmodified file. */
    public static function find(array $report,string $kind,int $id): ?array
    {
        if (!in_array($kind,['photo','satellite'],true) || $id<1) return null;
        $data=json_decode((string)($report['data_json']??''),true)?:[];
        foreach($data as $section) foreach($section['images']??[] as $i) {
            if (($i['kind']??'')!==$kind || (int)($i['id']??0)!==$id) continue;
            $pid=(int)($i['project_id']??0);
            if ($pid<1 || (!empty($report['project_id']) && (int)$report['project_id']!==$pid)) return null;
            $m=DB::one(self::query($kind).' AND m.id=? AND m.project_id=?',[$id,$pid]);
            if (!$m || empty($m['stored_path']) || empty($m['sha256']) || !hash_equals((string)$i['sha256'],(string)$m['sha256'])) return null;
            try { $path=FileStore::path($m['stored_path']); } catch(\Throwable) {return null;}
            if (!is_file($path) || !hash_equals((string)$m['sha256'],(string)hash_file('sha256',$path))) return null;
            $info=@getimagesize($path);
            if (!$info || !in_array($info['mime']??'',['image/jpeg','image/png','image/webp'],true)) return null;
            return ['path'=>$path,'stored_path'=>$m['stored_path'],'sha256'=>$m['sha256'],'metadata'=>$i];
        }
        return null;
    }
}
