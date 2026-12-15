<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\VisitPlanService as VPS; $edit = Auth::is('admin', 'controller'); ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <h1 class="h4 mb-0">برنامه بازدید <?= e(VPS::label($period)) ?></h1>
  <div class="d-flex flex-wrap gap-2">
    <?php foreach ($periods as $pr): ?><a class="btn btn-sm <?= $pr === $period ? 'btn-primary' : 'btn-outline-primary' ?>" href="?period=<?= $pr ?>"><?= e(VPS::label($pr)) ?></a><?php endforeach; ?>
    <a class="btn btn-sm btn-outline-success" href="<?= url('visit-plans/export?period=' . $period) ?>">خروجی اکسل</a>
  </div>
</div>
<div class="row g-3 mb-3">
  <div class="col-md-8"><div class="card h-100"><div class="card-body small">
    <div class="mb-2"><?php foreach (VPS::STATUSES as $k => $l): ?><span class="badge bg-<?= VPS::STATUS_COLORS[$k] ?> me-1"><?= $l ?>: <?= num($counts[$k] ?? 0) ?></span><?php endforeach; ?>
      <span class="text-muted ms-2">روزهای کاری: <?= num(count($workDays)) ?></span></div>
    <div class="text-muted">قاعده: هر نیروگاه فعال ماهی یک بازدید، نیروگاه دارای هشدار قرمز دو بازدید، نیروگاه در حال توسعه هر سه ماه یک بازدید؛ گروه‌بندی بر اساس شهرستان و نزدیک‌ترین مسیر؛ روزهای شنبه تا چهارشنبه. پیش‌نویس ماه بعد روز ۲۰ هر ماه خودکار ساخته می‌شود.</div>
    <?php if ($edit): ?><div class="d-flex flex-wrap gap-2 mt-2">
      <form method="post" action="<?= url('visit-plans/generate') ?>" onsubmit="return confirm('پیش‌نویس فعلی این ماه بازنویسی شود؟')"><?= Csrf::field() ?><input type="hidden" name="period" value="<?= e($period) ?>"><button class="btn btn-sm btn-outline-primary">ساخت خودکار پیش‌نویس</button></form>
      <?php if (!empty($counts['draft'])): ?><form method="post" action="<?= url('visit-plans/approve') ?>"><?= Csrf::field() ?><input type="hidden" name="period" value="<?= e($period) ?>"><button class="btn btn-sm btn-success">تأیید و اطلاع به بازرسان</button></form><?php endif; ?>
    </div><?php endif; ?>
  </div></div></div>
  <?php if ($edit): ?><div class="col-md-4"><div class="card h-100"><div class="card-header">افزودن بازدید دستی</div><div class="card-body">
    <form method="post" action="<?= url('visit-plans') ?>" class="small"><?= Csrf::field() ?>
      <select name="project_id" class="form-select form-select-sm mb-2" required><option value="">نیروگاه…</option><?php foreach ($projects as $pj): ?><option value="<?= $pj['id'] ?>"><?= e($pj['code'] . ' — ' . $pj['investor']) ?></option><?php endforeach; ?></select>
      <div class="d-flex gap-2 mb-2"><input name="planned_date" class="form-control form-control-sm" placeholder="تاریخ ۱۴۰۵/۰۹/۱۲" required>
        <select name="inspector_id" class="form-select form-select-sm"><option value="">بازرس…</option><?php foreach ($inspectors as $i): ?><option value="<?= $i['id'] ?>"><?= e($i['full_name']) ?></option><?php endforeach; ?></select></div>
      <div class="d-flex gap-2"><input name="note" class="form-control form-control-sm" placeholder="توضیح"><button class="btn btn-sm btn-primary">افزودن</button></div>
    </form></div></div></div><?php endif; ?>
</div>
<div class="row g-3">
<div class="col-xl-8"><div class="card"><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
<thead class="table-light"><tr><th>تاریخ</th><th>بازرس</th><th>نیروگاه</th><th>شهرستان</th><th>دلیل</th><th>وضعیت</th><?php if ($edit): ?><th></th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr class="<?= $r['priority'] >= 2 ? 'table-warning' : '' ?>">
  <td class="text-nowrap"><?= jweekday($r['planned_date']) ?> <?= jdate($r['planned_date']) ?></td>
  <td><?= e($r['inspector'] ?? '—') ?></td>
  <td><a href="<?= url('projects/' . $r['project_id']) ?>"><?= e($r['investor']) ?></a> <span class="text-muted" dir="ltr"><?= e($r['code']) ?></span></td>
  <td><?= e($r['county']) ?></td><td class="text-muted"><?= e($r['note']) ?><?= $r['auto'] ? '' : ' ✎' ?></td>
  <td><span class="badge bg-<?= VPS::STATUS_COLORS[$r['status']] ?>"><?= VPS::STATUSES[$r['status']] ?></span></td>
  <?php if ($edit): ?><td class="text-nowrap"><?php if (in_array($r['status'], ['draft', 'approved'], true)): ?>
    <form method="post" action="<?= url('visit-plans/' . $r['id']) ?>" class="d-inline-flex gap-1"><?= Csrf::field() ?>
      <input name="planned_date" value="<?= e(App\Core\Jalali::format($r['planned_date'])) ?>" class="form-control form-control-sm" style="width:7.5em">
      <select name="inspector_id" class="form-select form-select-sm" style="width:9em"><option value="">—</option><?php foreach ($inspectors as $i): ?><option value="<?= $i['id'] ?>" <?= (int)$r['inspector_id'] === (int)$i['id'] ? 'selected' : '' ?>><?= e($i['full_name']) ?></option><?php endforeach; ?></select>
      <button class="btn btn-sm btn-outline-primary" title="ذخیره">✔</button><button class="btn btn-sm btn-outline-danger" name="action" value="cancel" title="لغو">✕</button></form>
  <?php endif; ?></td><?php endif; ?>
</tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">برنامه‌ای برای این ماه ثبت نشده است.</td></tr><?php endif; ?>
</tbody></table></div></div></div>
<div class="col-xl-4"><div class="card"><div class="card-header">مسیر بازدیدها</div><div id="planMap" style="height:520px"></div></div></div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const rows = <?= json_encode(array_values(array_map(fn($r) => ['lat' => (float)$r['lat'], 'lng' => (float)$r['lng'], 'd' => $r['planned_date'], 'i' => $r['inspector'] ?? '-', 'n' => $r['investor'], 's' => $r['status']], array_filter($rows, fn($r) => $r['lat'] && $r['status'] !== 'cancelled'))), JSON_UNESCAPED_UNICODE) ?>;
  const map = App.map('planMap');
  const colors = ['#0d6efd', '#d63384', '#198754', '#fd7e14', '#6f42c1', '#20c997', '#dc3545'];
  const byI = {};
  rows.forEach(r => (byI[r.i] = byI[r.i] || []).push(r));
  const all = [];
  Object.keys(byI).forEach((k, n) => {
    const pts = byI[k].sort((a, b) => a.d.localeCompare(b.d)).map(r => [r.lat, r.lng]);
    const c = colors[n % colors.length];
    L.polyline(pts, { color: c, weight: 2, opacity: .6 }).addTo(map);
    byI[k].forEach(r => L.circleMarker([r.lat, r.lng], { radius: 6, color: c, fillOpacity: .8 }).bindTooltip(App.esc(r.i + ' — ' + r.n)).addTo(map));
    all.push(...pts);
  });
  if (all.length) map.fitBounds(all, { padding: [20, 20] });
});
</script>
