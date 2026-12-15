<?php use App\Core\Auth; use App\Core\Csrf; use App\Controllers\ScheduleController as SC;
$min = $items ? strtotime(min(array_column($items, 'planned_start'))) : 0; $max = $items ? strtotime(max(array_column($items, 'planned_finish'))) : 1; $span = max(1, $max - $min); ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'schedule']) ?>
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
  <h2 class="h5 mb-0"><?= e(SC::KINDS[$s['kind']]) ?> نسخه <?= num($s['version']) ?> <span class="badge bg-<?= SC::STATUS_COLORS[$s['status']] ?>"><?= e(SC::STATUSES[$s['status']]) ?></span></h2>
  <div class="small text-muted">تاریخ بهره‌برداری این برنامه: <b><?= jdate($s['cod_date']) ?></b> · منبع: <?= e($s['source']) ?><?php if ($s['source_file']): ?> · <a href="<?= url('schedules/' . $s['id'] . '/file') ?>">فایل اصلی</a><?php endif; ?></div>
</div>
<?php if ($s['note']): ?><div class="alert alert-light border small" style="white-space:pre-line"><?= e($s['note']) ?></div><?php endif; ?>
<?php if ($s['review_note']): ?><div class="alert alert-<?= $s['status'] === 'rejected' ? 'danger' : 'success' ?> small">نظر مشاور: <?= e($s['review_note']) ?></div><?php endif; ?>
<?php if ($s['status'] === 'draft' && Auth::is('admin', 'controller', 'applicant')): ?>
<div class="card mb-3 border-primary"><div class="card-body"><form method="post" action="<?= url('schedules/' . $s['id'] . '/submit') ?>" class="row g-2 align-items-end"><?= Csrf::field() ?>
  <?php if ($otpEnabled): ?><div class="col-md-3"><label class="form-label">کد تایید پیامکی</label><input name="otp" class="form-control form-control-sm"></div>
  <div class="col-md-9 d-flex gap-2"><button class="btn btn-success btn-sm">امضا و ارسال برای تأیید</button><button class="btn btn-outline-secondary btn-sm" formaction="<?= url('schedules/' . $s['id'] . '/otp') ?>" formnovalidate>ارسال کد</button></div>
  <?php else: ?><div class="col-12"><button class="btn btn-success btn-sm">ارسال برای تأیید مشاور</button></div><?php endif; ?>
</form></div></div>
<?php endif; ?>
<?php if ($s['status'] === 'submitted' && Auth::is('admin', 'controller')): ?>
<div class="card mb-3 border-warning"><div class="card-body"><form method="post" action="<?= url('schedules/' . $s['id'] . '/review') ?>"><?= Csrf::field() ?>
  <textarea name="note" rows="2" class="form-control form-control-sm mb-2" placeholder="نظر مشاور"></textarea>
  <button name="decision" value="approve" class="btn btn-success btn-sm">تأیید برنامه</button> <button name="decision" value="reject" class="btn btn-outline-danger btn-sm">رد</button>
</form></div></div>
<?php endif; ?>
<div class="card"><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
<thead class="table-light"><tr><th>کد</th><th>شرح</th><th class="text-end">وزن</th><th>شروع</th><th>پایان</th><th style="width:40%">گانت</th></tr></thead><tbody>
<?php foreach ($items as $it): $l = (strtotime($it['planned_start']) - $min) / $span * 100; $w = max(.8, (strtotime($it['planned_finish']) - strtotime($it['planned_start'])) / $span * 100); ?>
<tr><td dir="ltr" class="text-end"><?= e($it['wbs_code']) ?></td><td><?= e($it['title']) ?></td><td class="text-end"><?= num($it['weight'], 2) ?></td><td><?= jdate($it['planned_start']) ?></td><td><?= jdate($it['planned_finish']) ?></td>
<td><div class="position-relative bg-light rounded" style="height:12px"><div class="position-absolute bg-primary rounded" style="height:12px;right:<?= round($l, 2) ?>%;width:<?= round($w, 2) ?>%"></div></div></td></tr><?php endforeach; ?>
</tbody></table></div></div>
