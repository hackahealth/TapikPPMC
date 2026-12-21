<?php
use App\Services\VisitCalendar;
use App\Services\VisitPlanService;
use App\Core\Auth;
$offset=((int)date('w',strtotime($days[0]))+1)%7;
$today=date('Y-m-d');
?>
<h1 class="h4">تقویم بازدیدها</h1>
<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
<?php foreach ([-1=>'ماه قبل',0=>'ماه جاری',1=>'ماه بعد'] as $n=>$label): ?>
<a class="btn btn-outline-primary btn-sm" href="<?= url('visit-calendar?period='.($n?VisitCalendar::shift($period,$n):VisitPlanService::period(0))) ?>"><?= $label ?></a>
<?php endforeach; ?>
<strong class="mx-2"><?= e(VisitPlanService::label($period)) ?></strong>
<span class="text-primary">● برنامه</span><span class="text-success">● بازدید ثبت‌شده</span></div>
<div class="table-responsive"><table class="table table-bordered bg-white" style="table-layout:fixed;min-width:920px">
<thead class="table-light"><tr><?php foreach (['شنبه','یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه'] as $day): ?><th><?= $day ?></th><?php endforeach; ?></tr></thead>
<tbody>
<?php for ($i=0;$i<ceil((count($days)+$offset)/7)*7;$i++):
$date=$days[$i-$offset]??null;
if ($i%7===0) echo '<tr>'; ?>
<td class="align-top <?= $date===$today?'table-warning':'' ?>" style="height:110px">
<?php if ($date): ?><strong><?= num($i-$offset+1) ?></strong><?= $date===$today?' · امروز':'' ?>
<?php foreach ($events[$date]??[] as $r):
$color=$r['plan']?'primary':'success'; ?>
<div class="small mt-1 p-1 rounded bg-<?= $color ?> bg-opacity-10 border-start border-3 border-<?= $color ?>">
<b><?= e($r['name']) ?></b> <small><?= e($r['code']) ?></small><br><?= e($r['full_name']?:'بدون بازرس') ?><br>
<?php if (!$r['plan'] && Auth::is('admin','controller','employer')): ?><a href="<?= url('visits/'.$r['id']) ?>"><?= e($r['label']) ?></a>
<?php else: ?><?= e($r['label']) ?><?php endif; ?></div>
<?php endforeach; endif; ?></td>
<?php if ($i%7===6) echo '</tr>'; endfor; ?>
</tbody></table></div>
