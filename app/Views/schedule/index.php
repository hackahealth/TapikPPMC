<?php use App\Core\Auth; use App\Controllers\ScheduleController as SC; use App\Services\ForecastService as FS;
$dev = array_filter($sum['leaves'], fn($l) => $l['deviation'] !== null); usort($dev, fn($a, $b) => $a['deviation'] <=> $b['deviation']); ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'schedule']) ?>
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="card stat"><div class="card-body py-2"><div class="text-muted small">پیشرفت واقعی (تأییدشده)</div><div class="fs-4 fw-bold text-primary"><?= num($sum['actual'], 2) ?>٪</div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat"><div class="card-body py-2"><div class="text-muted small">پیشرفت برنامه‌ای امروز</div><div class="fs-4 fw-bold"><?= $sum['planned'] === null ? '—' : num($sum['planned'], 2) . '٪' ?></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat"><div class="card-body py-2"><div class="text-muted small">انحراف / SPI</div><div class="fs-4 fw-bold <?= $sum['planned'] !== null && $sum['actual'] < $sum['planned'] ? 'text-danger' : 'text-success' ?>"><?= $sum['planned'] === null ? '—' : num($sum['actual'] - $sum['planned'], 2) . '٪' ?> <small class="fs-6">/ <?= $sum['spi'] === null ? '—' : num($sum['spi'], 2) ?></small></div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat"><div class="card-body py-2"><div class="text-muted small">پیش‌بینی بهره‌برداری</div><div class="fs-5 fw-bold"><?= $forecast ? jdate($forecast['forecast_cod']) : '—' ?></div><?php if ($forecast): ?><span class="badge bg-<?= FS::CAT_COLORS[$forecast['category']] ?>"><?= e(FS::CATEGORIES[$forecast['category']]) ?></span><?php endif; ?></div></div></div>
</div>
<?php foreach ($warnings as $w): ?><div class="alert alert-<?= $w['level'] === 'red' ? 'danger' : 'warning' ?> py-2 small mb-2">⚠ <?= e($w['message']) ?></div><?php endforeach; ?>
<div class="row g-3 mb-3">
  <div class="col-lg-8"><div class="card h-100"><div class="card-header">منحنی S: برنامه در برابر واقعی</div><div class="card-body"><canvas id="sCurve" height="150"></canvas>
    <?php if (!$curve): ?><div class="text-muted small">برنامه تأییدشده‌ای ثبت نشده است.</div><?php endif; ?></div></div></div>
  <div class="col-lg-4"><div class="card h-100"><div class="card-header d-flex justify-content-between"><span>نسخه‌های برنامه</span>
    <?php if (Auth::is('admin', 'controller', 'applicant')): ?><span><a class="btn btn-sm btn-primary py-0" href="<?= url('projects/' . $p['id'] . '/schedule/new') ?>">+ پایه</a> <?php if ($baseline): ?><a class="btn btn-sm btn-outline-danger py-0" href="<?= url('projects/' . $p['id'] . '/schedule/new?kind=recovery') ?>">+ جبرانی</a><?php endif; ?></span><?php endif; ?></div>
    <ul class="list-group list-group-flush small">
    <?php foreach ($versions as $v): ?><li class="list-group-item d-flex justify-content-between"><a href="<?= url('schedules/' . $v['id']) ?>"><?= e(SC::KINDS[$v['kind']]) ?> نسخه <?= num($v['version']) ?></a>
      <span><?= jdate($v['cod_date']) ?> <span class="badge bg-<?= SC::STATUS_COLORS[$v['status']] ?>"><?= e(SC::STATUSES[$v['status']]) ?></span></span></li><?php endforeach; ?>
    <?php if (!$versions): ?><li class="list-group-item text-muted">متقاضی باید برنامه پایه را بر اساس WBS قرارداد تهیه و ارسال کند.</li><?php endif; ?>
    </ul>
    <div class="card-footer small"><a href="<?= url('projects/' . $p['id'] . '/schedule/template') ?>">قالب اکسل برنامه</a> · ورود از MSP (XML) و Primavera (XER/XML) در صفحه ثبت برنامه</div>
  </div></div>
</div>
<div class="card"><div class="card-header">انحراف به تفکیک بند (مرتب از بیشترین تاخیر)</div><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
<thead class="table-light"><tr><th>کد</th><th>شرح</th><th class="text-end">وزن</th><th>شروع</th><th>پایان</th><th class="text-end">برنامه ٪</th><th class="text-end">ادعایی ٪</th><th class="text-end">تأییدشده ٪</th><th class="text-end">انحراف وزنی</th><th></th></tr></thead><tbody>
<?php foreach ($dev ?: $sum['leaves'] as $l): ?><tr class="<?= ($l['deviation'] ?? 0) < -0.5 ? 'table-danger' : (($l['deviation'] ?? 0) < 0 ? 'table-warning' : '') ?>">
  <td dir="ltr" class="text-end"><?= e($l['code']) ?></td><td><?= e($l['title']) ?></td><td class="text-end"><?= num($l['weight'], 2) ?></td>
  <td><?= jdate($l['planned_start']) ?></td><td><?= jdate($l['planned_finish']) ?></td>
  <td class="text-end"><?= $l['planned_progress'] === null ? '—' : num($l['planned_progress'], 0) ?></td><td class="text-end"><?= num($l['claimed_progress'], 0) ?></td><td class="text-end"><?= num($l['approved_progress'], 0) ?></td>
  <td class="text-end fw-semibold" dir="ltr"><?= $l['deviation'] === null ? '—' : sprintf('%+.2f', $l['deviation']) ?></td>
  <td><a href="<?= url('projects/' . $p['id'] . '/evidence/' . rawurlencode($l['code'])) ?>" class="small">مستندات</a></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const plan = <?= json_encode(array_map(fn($x) => ['x' => $x[0], 'y' => $x[1]], $curve)) ?>;
  const act = <?= json_encode(array_map(fn($s) => ['x' => $s['snap_date'], 'y' => (float)$s['actual']], $snaps)) ?>;
  const clm = <?= json_encode(array_map(fn($s) => ['x' => $s['snap_date'], 'y' => (float)$s['claimed']], $snaps)) ?>;
  const toJ = d => new Intl.DateTimeFormat('fa-IR-u-ca-persian', { year: '2-digit', month: 'short' }).format(new Date(d));
  const labels = [...new Set([...plan, ...act].map(p => p.x))].sort();
  const pick = (arr) => labels.map(l => { const f = arr.find(p => p.x === l); return f ? f.y : null; });
  Chart.defaults.font.family = 'Vazirmatn, Tahoma';
  new Chart(document.getElementById('sCurve'), { type: 'line', data: { labels: labels.map(toJ), datasets: [
    { label: 'برنامه', data: pick(plan), borderColor: '#1f6f8b', spanGaps: true, tension: .3, pointRadius: 0 },
    { label: 'واقعی (تأییدشده)', data: pick(act), borderColor: '#198754', spanGaps: true, tension: .2 },
    { label: 'ادعای متقاضی', data: pick(clm), borderColor: '#f2a33a', borderDash: [5, 4], spanGaps: true, tension: .2, pointRadius: 0 } ] },
    options: { scales: { y: { min: 0, max: 100 } }, plugins: { legend: { position: 'bottom', rtl: true } } } });
});
</script>
