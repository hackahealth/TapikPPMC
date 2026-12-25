<?php
declare(strict_types=1);
require __DIR__.'/../app/Services/FieldProgressEvidenceService.php';
use App\Services\FieldProgressEvidenceService as Evidence;

$visit=['id'=>71,'project_id'=>7,'status'=>'approved','checkin_at'=>'2026-01-02 09:00:00','reviewed_at'=>'2026-01-02 11:00:00'];
$leaves=[
    'A'=>['project_id'=>7,'wbs_code'=>'A','is_leaf'=>1,'approved_progress'=>30],
    'B'=>['project_id'=>7,'wbs_code'=>'B','is_leaf'=>1,'approved_progress'=>0],
    'C'=>['project_id'=>7,'wbs_code'=>'C','is_leaf'=>1,'approved_progress'=>20],
];
$checks=[['id'=>201,'visit_id'=>71,'wbs_code'=>'A']];
$def=['rows'=>[['wbs'=>'B','label'=>'Synthetic equipment'],['wbs'=>'C','label'=>'Synthetic unfilled'],['wbs'=>'B','label'=>'another matching observation']]];
$minutes=['id'=>301,'visit_id'=>71,'definition_json'=>json_encode($def),'values_json'=>json_encode(['rows'=>['Observed yes',' ', '0']]),'updated_at'=>'2026-01-02 10:30:00'];
$call=static fn(array $codes,array $v,array $l,array $c,?array $m,int $pid=7,string $date='2026-01-02') => Evidence::validateBatch($v,$pid,$date,$codes,$l,$c,$m);
$count=0;
$test=static function(bool $ok,string $label) use (&$count): void { if (!$ok) throw new RuntimeException($label); $count++; };
$reject=static function(callable $fn,string $expected) use ($test): void {
    try { $fn(); throw new RuntimeException('unexpected acceptance'); }
    catch (DomainException $e) { $test($e->getMessage()===$expected,$expected); }
};
$mut=static fn(array $row,array $changes): array => array_replace($row,$changes);
$result=$call(['A','B'],$visit,$leaves,$checks,$minutes);
$test($result['A']['evidence']===['source'=>'visit_check','check_ids'=>[201]],'check path unchanged');
$test($result['B']['evidence']['source']==='visit_minutes' && $result['B']['evidence']['minutes_id']===301,'saved observation source');
$test($result['B']['evidence']['rows']===[['row_number'=>1,'observation_sha256'=>hash('sha256','Observed yes')],['row_number'=>3,'observation_sha256'=>hash('sha256','0')]],'exact stored rows and zero hash');
$test($result['B']['previous']===0.0,'previous zero preserved');
$reject(fn()=> $call(['A','B','C'],$visit,$leaves,$checks,$minutes),'wbs_not_in_visit'); // partial batch cannot return
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,null),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['values_json'=>'{}'])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['values_json'=>json_encode(['header'=>['yes'],'footer'=>['yes']])])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['values_json'=>json_encode(['rows'=>[' ',null,"\u{200B}\u{00A0}"]])])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['values_json'=>json_encode(['rows'=>[true,0,['yes']]])])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['values_json'=>'broken json'])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['definition_json'=>'broken json'])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['definition_json'=>json_encode(['rows'=>[['wbs'=>'b']]])])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['updated_at'=>null])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['updated_at'=>'2026-01-02 12:00:00'])),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$mut($minutes,['visit_id'=>72])),'wbs_not_in_visit');
$reject(fn()=> $call(['A'],$visit,$leaves,[['id'=>201,'visit_id'=>72,'wbs_code'=>'A']],null),'wbs_not_in_visit');
$reject(fn()=> $call(['B'],$mut($visit,['status'=>'submitted']),$leaves,$checks,$minutes),'approved_visit_and_date_required');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$minutes,8),'approved_visit_and_date_required');
$reject(fn()=> $call(['B'],$visit,$leaves,$checks,$minutes,7,'2026-01-03'),'approved_visit_and_date_required');
$reject(fn()=> $call(['B'],$visit,$mut($leaves,['B'=>$mut($leaves['B'],['is_leaf'=>0])]),$checks,$minutes),'unknown_wbs_leaf');
$reject(fn()=> $call(['B'],$visit,$mut($leaves,['B'=>$mut($leaves['B'],['project_id'=>8])]),$checks,$minutes),'unknown_wbs_leaf');
$reject(fn()=> $call(['B'],$visit,$mut($leaves,['B'=>$mut($leaves['B'],['wbs_code'=>'b'])]),$checks,$minutes),'unknown_wbs_leaf');
$reject(fn()=> $call(['UNKNOWN'],$visit,$leaves,$checks,$minutes),'unknown_wbs_leaf');
echo "Field approval evidence: $count fixture cases passed\n";
