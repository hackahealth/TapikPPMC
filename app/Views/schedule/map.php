<?php use App\Core\Csrf; ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'schedule']) ?>
<h2 class="h5">تطبیق فعالیت‌های فایل «<?= e($fileName) ?>» با WBS قرارداد</h2>
<p class="small text-muted">برای هر فعالیت، بند WBS را تعیین کنید. اگر فعالیتی به بند سطح بالاتر (مثلاً 3.2) وصل شود، تاریخ آن به بندهای زیرمجموعه‌ای که تاریخ ندارند داده می‌شود. چند فعالیت روی یک بند: کمترین شروع و بیشترین پایان.</p>
<form method="post" action="<?= url('projects/' . $p['id'] . '/schedule/import/apply') ?>">
<?= Csrf::field() ?>
<div class="card mb-3"><div class="table-responsive" style="max-height:600px"><table class="table table-sm small mb-0 align-middle">
<thead class="table-light sticky-top"><tr><th>کد فعالیت</th><th>نام فعالیت</th><th>شروع</th><th>پایان</th><th style="width:300px">بند WBS</th></tr></thead><tbody>
<?php foreach ($rows as $i => $r): ?><tr class="<?= $r['wbs'] ? '' : 'table-warning' ?>"><td dir="ltr"><?= e($r['ref']) ?></td><td><?= e($r['name']) ?></td><td><?= jdate($r['start']) ?></td><td><?= jdate($r['finish']) ?></td>
  <td><select name="map[<?= $i ?>]" class="form-select form-select-sm"><option value="">— نادیده —</option><?php foreach ($leaves as $l): ?><option value="<?= e($l['code']) ?>" <?= $r['wbs'] === $l['code'] ? 'selected' : '' ?>><?= str_repeat('  ', $l['level'] - 1) . e($l['code'] . ' ' . $l['title']) ?></option><?php endforeach; ?></select></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<button class="btn btn-primary mb-4">اعمال تطبیق و ادامه</button>
</form>
