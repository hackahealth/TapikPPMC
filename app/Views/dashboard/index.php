<?php use App\Services\ProjectService as PS; use App\Core\Auth; ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <h1 class="h4 mb-0">داشبورد پیشرفت نیروگاه‌ها</h1>
  <div class="text-muted small">به‌روز در <?= jdatetime(now_utc()) ?></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-6 col-lg-3"><div class="card stat h-100"><div class="card-body">
    <div class="text-muted small">تعداد نیروگاه‌ها</div><div class="fs-3 fw-bold"><?= num($total) ?></div></div></div></div>
  <div class="col-6 col-lg-3"><div class="card stat h-100"><div class="card-body">
    <div class="text-muted small">ظرفیت قراردادی</div><div class="fs-3 fw-bold"><?= num($cap, 1) ?> <small class="fs-6">مگاوات</small></div></div></div></div>
  <div class="col-6 col-lg-3"><div class="card stat h-100"><div class="card-body">
    <div class="text-muted small">در بهره‌برداری</div><div class="fs-3 fw-bold text-success"><?= num($op, 1) ?> <small class="fs-6">مگاوات</small></div>
    <div class="progress mt-2" style="height:6px"><div class="progress-bar bg-success" style="width:<?= $cap ? round($op / $cap * 100, 1) : 0 ?>%"></div></div></div></div></div>
  <div class="col-6 col-lg-3"><div class="card stat h-100"><div class="card-body">
    <div class="text-muted small">باقی‌مانده تا بهره‌برداری</div><div class="fs-3 fw-bold text-warning"><?= num($cap - $op, 1) ?> <small class="fs-6">مگاوات</small></div></div></div></div>
</div>

<?php if ($queue): ?>
<div class="row g-2 mb-3 small">
  <div class="col-6 col-md-3"><a href="<?= url('review') ?>" class="card card-body py-2 text-decoration-none">مدارک در انتظار بررسی: <b class="fs-5"><?= num($queue['docs']) ?></b></a></div>
  <div class="col-6 col-md-3"><a href="<?= url('visits?status=submitted') ?>" class="card card-body py-2 text-decoration-none">گزارش بازدید در انتظار تأیید: <b class="fs-5"><?= num($queue['visits']) ?></b></a></div>
  <div class="col-6 col-md-3"><a href="<?= url('quarantine') ?>" class="card card-body py-2 text-decoration-none">قرنطینه: <b class="fs-5 text-danger"><?= num($queue['quarantine']) ?></b></a></div>
  <div class="col-6 col-md-3"><a href="<?= url('schedules') ?>" class="card card-body py-2 text-decoration-none">برنامه زمان‌بندی در انتظار تأیید: <b class="fs-5"><?= num($queue['schedules']) ?></b></a></div>
</div>
<?php endif; ?>
<div class="row g-3 mb-3">
  <div class="col-lg-7"><div class="card h-100"><div class="card-header d-flex justify-content-between"><span>پیش‌بینی مگاوات بهره‌برداری ۶ ماه آتی</span><span class="text-success">قطعی + محتمل: <?= num($sixMw, 1) ?> MW</span></div>
    <div class="card-body"><canvas id="fcChart" height="130"></canvas><div class="small text-muted mt-1">دیرترین تاریخ از سه روش: نرخ پیشرفت اخیر، SPI و گلوگاه‌ها (مجوز، تامین مالی، خرید و ورود تجهیزات، نصب، اتصال). ماه جاری شامل پروژه‌های عقب‌افتاده هم هست.</div></div></div></div>
  <div class="col-lg-5"><div class="card h-100"><div class="card-header d-flex justify-content-between"><span>هشدارهای زودهنگام</span><span><span class="badge bg-danger"><?= num($warnCount['red'] ?? 0) ?> قرمز</span> <span class="badge bg-warning text-dark"><?= num($warnCount['yellow'] ?? 0) ?> زرد</span></span></div>
    <ul class="list-group list-group-flush small" style="max-height:330px;overflow:auto">
    <?php foreach ($warnings as $w): ?><li class="list-group-item"><span class="badge bg-<?= $w['level'] === 'red' ? 'danger' : 'warning text-dark' ?>">&nbsp;</span>
      <a href="<?= url('projects/' . $w['pid'] . '/schedule') ?>"><?= e($w['investor']) ?></a>: <?= e($w['message']) ?></li><?php endforeach; ?>
    <?php if (!$warnings): ?><li class="list-group-item text-muted">هشدار فعالی وجود ندارد (هر شب توسط کرون محاسبه می‌شود).</li><?php endif; ?>
    </ul><div class="card-footer small"><a href="<?= url('warnings') ?>">همه هشدارها</a></div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-4">
    <div class="card h-100"><div class="card-header">وضعیت پروژه‌ها <span class="fw-normal small text-muted">· میانگین پیشرفت تأییدشده <?= num($avgProgress, 1) ?>٪</span></div>
      <ul class="list-group list-group-flush">
      <?php foreach ($byStatus as $k => $s): ?>
        <li class="list-group-item d-flex justify-content-between align-items-center">
          <a class="text-decoration-none" href="<?= url('projects?status=' . $k) ?>"><span class="badge bg-<?= PS::STATUS_COLORS[$k] ?> me-1">&nbsp;</span><?= e(PS::STATUSES[$k]) ?></a>
          <span><?= num($s['n']) ?> <small class="text-muted">/ <?= num($s['mw'], 1) ?> MW</small></span>
        </li>
      <?php endforeach; ?>
      </ul>
    </div>
  </div>
  <div class="col-lg-8">
    <div class="card h-100"><div class="card-header">ظرفیت به تفکیک شهرستان (مگاوات)</div>
      <div class="card-body"><canvas id="countyChart" height="140"></canvas></div></div>
  </div>
</div>

<div class="card mb-3">
  <div class="card-header d-flex justify-content-between">
    <span>نقشه نیروگاه‌ها</span>
    <?php if ($withoutLocation): ?><span class="small text-danger"><?= num($withoutLocation) ?> نیروگاه هنوز موقعیت ثبت‌شده ندارد</span><?php endif; ?>
  </div>
  <div id="dashMap" style="height:460px"></div>
</div>


<script>
document.addEventListener('DOMContentLoaded', function () {
  const counties = <?= json_encode(array_keys($byCounty), JSON_UNESCAPED_UNICODE) ?>;
  const cap = <?= json_encode(array_map(fn($c) => round($c['cap'], 2), array_values($byCounty))) ?>;
  const op = <?= json_encode(array_map(fn($c) => round($c['op'], 2), array_values($byCounty))) ?>;
  Chart.defaults.font.family = 'Vazirmatn, Tahoma, sans-serif';
  new Chart(document.getElementById('countyChart'), {
    type: 'bar',
    data: { labels: counties, datasets: [
      { label: 'ظرفیت قراردادی', data: cap, backgroundColor: '#1f6f8b' },
      { label: 'در بهره‌برداری', data: op, backgroundColor: '#2e9e5b' } ] },
    options: { responsive: true, plugins: { legend: { position: 'bottom', rtl: true } }, scales: { x: { ticks: { autoSkip: false } } } }
  });
  const fc = <?= json_encode($forecast6, JSON_UNESCAPED_UNICODE) ?>;
  new Chart(document.getElementById('fcChart'), { type: 'bar', data: { labels: fc.map(m => m.label), datasets: [
    { label: 'قطعی', data: fc.map(m => m.certain), backgroundColor: '#198754' },
    { label: 'محتمل', data: fc.map(m => m.likely), backgroundColor: '#f2a33a' },
    { label: 'کم‌احتمال', data: fc.map(m => m.unlikely), backgroundColor: '#adb5bd' } ] },
    options: { plugins: { legend: { position: 'bottom', rtl: true } }, scales: { x: { stacked: true }, y: { stacked: true, title: { display: true, text: 'MW' } } } } });
  const pts = <?= json_encode(array_map(fn($p) => [
      'id' => (int)$p['id'], 'lat' => (float)$p['lat'], 'lng' => (float)$p['lng'], 'name' => $p['name'],
      'cap' => (float)$p['capacity_mw'], 'status' => PS::STATUSES[$p['status']], 'color' => PS::STATUS_COLORS[$p['status']],
  ], $located), JSON_UNESCAPED_UNICODE) ?>;
  const map = App.map('dashMap');
  const group = [];
  pts.forEach(function (p) {
    const m = L.circleMarker([p.lat, p.lng], { radius: Math.max(5, Math.min(18, Math.sqrt(p.cap) * 1.6)), className: 'mk-' + p.color, weight: 1, fillOpacity: .75 })
      .bindPopup('<b>' + App.esc(p.name) + '</b><br>' + p.cap + ' MW · ' + App.esc(p.status) + '<br><a href="' + App.url('projects/' + p.id) + '">شناسنامه</a>');
    m.addTo(map); group.push([p.lat, p.lng]);
  });
  if (group.length) map.fitBounds(group, { padding: [30, 30], maxZoom: 11 });
});
</script>
