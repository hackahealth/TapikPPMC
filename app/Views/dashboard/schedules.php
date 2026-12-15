<?php use App\Controllers\ScheduleController as SC; ?>
<h1 class="h4 mb-3">برنامه‌های زمان‌بندی در انتظار تأیید</h1>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover small mb-0"><thead class="table-light"><tr><th>ارسال</th><th>نیروگاه</th><th>نوع</th><th>نسخه</th><th>بهره‌برداری</th><th>ارسال‌کننده</th></tr></thead><tbody>
<?php foreach ($rows as $s): ?><tr role="button" onclick="location.href='<?= url('schedules/' . $s['id']) ?>'"><td><?= jdatetime($s['submitted_at']) ?></td><td><?= e($s['investor']) ?></td><td><?= e(SC::KINDS[$s['kind']]) ?></td><td><?= num($s['version']) ?></td><td><?= jdate($s['cod_date']) ?></td><td><?= e($s['submitter']) ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-4">موردی نیست.</td></tr><?php endif; ?>
</tbody></table></div></div>
