<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\AuditLog;

/** Explicit managerial decisions, not applicant claims or field-observation evidence. */
final class AdminProgressService
{
    public static function approve(int $projectId, array $actor, ?int $tokenId, array $body): array
    {
        if (($actor['role'] ?? '') !== 'admin' || (int)($actor['id'] ?? 0) < 1) {
            throw new \DomainException('admin_required');
        }
        $visit = $body['visit_id'] ?? null;
        $date = $body['date'] ?? null;
        $items = $body['items'] ?? null;
        $request = $body['request_id'] ?? null;
        if (($body['confirm'] ?? false) !== true || !is_string($request) ||
            !preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $request) ||
            ($visit !== null && (!is_int($visit) || $visit < 1)) ||
            !is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ||
            !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)) ||
            $date > date('Y-m-d') || !is_array($items) || !array_is_list($items) ||
            count($items) < 1 || count($items) > 100) {
            throw new \DomainException('invalid_input');
        }
        $clean = [];
        foreach ($items as $item) {
            if (!is_array($item)) throw new \DomainException('invalid_item');
            $w = $item['wbs'] ?? null;
            $value = $item['progress'] ?? null;
            $reason = $item['reason'] ?? null;
            if (!is_string($w) || $w === '' || strlen($w) > 20 || isset($clean[$w]) ||
                (!is_int($value) && !is_float($value)) || !is_finite((float)$value) || $value < 0 || $value > 100 ||
                !is_string($reason) || mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 1000) {
                throw new \DomainException('invalid_item');
            }
            $clean[$w] = ['progress'=>round((float)$value,2), 'reason'=>trim($reason)];
        }

        return DB::tx(function () use ($projectId,$actor,$tokenId,$visit,$date,$request,$clean) {
            if (!DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$projectId]))
                throw new \DomainException('project_not_found');
            if ($visit !== null) {
                $v = DB::one('SELECT * FROM visits WHERE id=? AND project_id=? FOR UPDATE',[$visit,$projectId]);
                if (!$v || $v['status'] !== 'approved' || substr($v['checkin_at'],0,10) !== $date)
                    throw new \DomainException('approved_visit_and_date_required');
            }
            $existing = DB::all('SELECT * FROM field_progress_approvals WHERE project_id=? AND request_id=? ORDER BY id',[$projectId,$request]);
            if ($existing) {
                if (count($existing) !== count($clean)) throw new \DomainException('request_id_conflict');
                $out = [];
                foreach ($existing as $row) {
                    $w = $row['wbs_code'];
                    if (($row['source'] ?? 'visit') !== 'admin_direct' || !isset($clean[$w]) ||
                        ($row['visit_id'] === null ? null : (int)$row['visit_id']) !== $visit ||
                        ($row['token_id'] === null ? null : (int)$row['token_id']) !== $tokenId ||
                        $row['observed_date'] !== $date || (int)$row['approved_by'] !== (int)$actor['id'] ||
                        (float)$row['approved_progress'] !== $clean[$w]['progress'] || $row['reason'] !== $clean[$w]['reason'])
                        throw new \DomainException('request_id_conflict');
                    $out[] = ['id'=>(int)$row['id'],'wbs'=>$w,'previous'=>(float)$row['previous_progress'],
                        'approved'=>(float)$row['approved_progress'],'source'=>'admin_direct'];
                }
                $summary = ProgressService::summary($projectId); unset($summary['leaves']);
                return ['ok'=>true,'replayed'=>true,'items'=>$out,'progress'=>$summary];
            }
            $leaves = [];
            foreach ($clean as $w => $item) {
                $leaf = DB::one('SELECT pw.project_id,pw.wbs_code,pw.approved_progress,wi.is_leaf FROM project_wbs pw JOIN wbs_items wi ON wi.code=pw.wbs_code WHERE pw.project_id=? AND pw.wbs_code=? AND wi.is_leaf=1 FOR UPDATE',[$projectId,$w]);
                if (!$leaf || (int)$leaf['is_leaf'] !== 1) throw new \DomainException('unknown_wbs_leaf');
                $leaves[$w] = $leaf;
            }
            $out = [];
            foreach ($clean as $w => $item) {
                $previous = (float)$leaves[$w]['approved_progress'];
                $approval = DB::insert('field_progress_approvals',[
                    'project_id'=>$projectId,'visit_id'=>$visit,'source'=>'admin_direct','wbs_code'=>$w,
                    'observed_date'=>$date,'request_id'=>$request,'token_id'=>$tokenId,
                    'approved_progress'=>$item['progress'],'previous_progress'=>$previous,
                    'reason'=>$item['reason'],'approved_by'=>(int)$actor['id'],'created_at'=>now_utc()]);
                ProgressService::recalcWbs($projectId,(string)$w);
                $out[] = ['id'=>$approval,'wbs'=>(string)$w,'previous'=>$previous,
                    'approved'=>$item['progress'],'source'=>'admin_direct','reason'=>$item['reason']];
            }
            ProgressService::snapshot($projectId);
            AuditLog::write('wbs.admin_approval','project',$projectId,[
                'source'=>'admin_direct','visit_id'=>$visit,'date'=>$date,'request_id'=>$request,
                'items'=>$out,'token'=>$tokenId,'role'=>'admin'],(int)$actor['id'],true);
            $summary = ProgressService::summary($projectId); unset($summary['leaves']);
            return ['ok'=>true,'items'=>$out,'progress'=>$summary];
        });
    }
}
