<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\VisitService as VS; ?>
<nav class="small mb-2"><a href="<?= url('projects/' . $v['project_id'] . '/visits') ?>">بازدیدهای <?= e($v['code']) ?></a></nav>
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
  <div><h1 class="h5 mb-1">بازدید <?= e($v['name']) ?></h1>
    <div class="small text-muted">بازرس: <?= e($v['inspector']) ?> · ورود <?= jdatetime($v['checkin_at']) ?> · خروج <?= jdatetime($v['checkout_at']) ?> · منبع: <?= e($v['source']) ?></div></div>
  <div class="d-flex gap-1 align-self-start"><a class="btn btn-sm btn-outline-secondary" href="<?= url('visits/' . $v['id'] . '/minutes') ?>" target="_blank">صورتجلسه</a><a class="btn btn-sm btn-outline-secondary" href="<?= url('visits/' . $v['id'] . '/minutes.docx') ?>">Word</a>
  <span class="badge fs-6 bg-<?= VS::STATUS_COLORS[$v['status']] ?>"><?= e(VS::STATUSES[$v['status']]) ?></span></div>
</div>
<div class="row g-3">
<div class="col-lg-7">
  <div class="card mb-3"><div class="card-header">خلاصه مشاهدات</div><div class="card-body small" style="white-space:pre-line"><?= e($v['summary'] ?: '—') ?></div>
    <div class="card-footer small">حضور: <?= $v['inside'] ? '<span class="text-success">داخل محدوده</span>' : '<span class="text-danger">خارج از محدوده (' . num($v['distance_m']) . ' متر)</span>' ?>
      · دقت GPS: <?= num($v['checkin_accuracy']) ?> متر · UTM <span dir="ltr"><?= e(App\Core\Utm::label((float)$v['checkin_lat'], (float)$v['checkin_lng'])) ?></span>
      · تأیید نماینده متقاضی: <?= $v['rep_confirmed_at'] ? e($v['rep_confirm_name']) . ' (' . jdatetime($v['rep_confirmed_at']) . '، امضای پیامکی)' : '—' ?></div></div>
  <?php if ($checks): ?>
  <div class="card mb-3"><div class="card-header">چک‌لیست</div><div class="table-responsive"><table class="table table-sm small mb-0">
    <thead class="table-light"><tr><th>بند</th><th>مورد</th><th>نتیجه</th><th>پیشرفت مشاهده‌شده</th><th>یادداشت</th></tr></thead><tbody>
    <?php foreach ($checks as $c): ?><tr><td dir="ltr" class="text-end"><?= e($c['wbs_code']) ?></td><td><?= e($c['text']) ?></td><td><?= ['ok' => '✅ مطابق', 'nok' => '❌ نامطابق', 'na' => '—'][$c['result']] ?></td><td><?= $c['observed_progress'] !== null ? num($c['observed_progress']) . '٪' : '' ?></td><td><?= e($c['note']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div>
  <?php endif; ?>
  <div class="card mb-3"><div class="card-header">عکس، فیلم، صدا و متن (<?= num(count($media)) ?>)</div><div class="card-body"><div class="row g-2">
  <?php foreach ($media as $m): ?>
    <div class="col-md-6"><div class="border rounded p-2 small h-100 <?= $m['quarantine'] === 'pending' ? 'border-danger' : '' ?>">
      <?php if ($m['type'] === 'photo'): ?><a href="<?= url('media/' . $m['id']) ?>" target="_blank"><img src="<?= url('media/' . $m['id']) ?>" class="img-fluid rounded mb-1" loading="lazy"></a>
      <?php elseif ($m['type'] === 'video'): ?><video src="<?= url('media/' . $m['id']) ?>" controls preload="metadata" class="w-100 rounded mb-1"></video>
      <?php elseif ($m['type'] === 'audio'): ?><audio src="<?= url('media/' . $m['id']) ?>" controls class="w-100 mb-1"></audio>
      <?php else: ?><div class="p-2 bg-light rounded mb-1" style="white-space:pre-line"><?= e($m['body']) ?></div><?php endif; ?>
      <div><?= VS::MEDIA_LABELS[$m['type']] ?> · <?= jdatetime($m['taken_at']) ?> · <span dir="ltr"><?= e($m['utm'] ?? 'بدون موقعیت') ?></span><?= $m['wbs_code'] ? ' · بند ' . e($m['wbs_code']) : '' ?></div>
      <div class="text-muted">SHA-256: <code dir="ltr"><?= e(substr((string)$m['sha256'], 0, 20)) ?>…</code> <?= $m['stamped'] ? '· درج تاریخ/UTM ✔' : '' ?></div>
      <?php if ($m['quarantine'] === 'pending'): ?><div class="text-danger">قرنطینه: <?= e($m['quarantine_reason']) ?></div>
        <?php if (Auth::is('admin')): ?><form method="post" action="<?= url('media/' . $m['id'] . '/decide') ?>" class="d-flex gap-1 mt-1"><?= Csrf::field() ?><input type="hidden" name="back" value="visit">
          <button name="decision" value="approve" class="btn btn-sm btn-success py-0">تأیید</button><button name="decision" value="reject" class="btn btn-sm btn-outline-danger py-0">رد</button></form><?php endif; ?>
      <?php elseif ($m['quarantine'] === 'rejected'): ?><div class="text-danger">ردشده</div><?php endif; ?>
    </div></div>
  <?php endforeach; ?>
  </div></div></div>
</div>
<div class="col-lg-5">
  <div class="card mb-3"><div class="card-header">موقعیت ورود بازرس</div><div id="vMap" style="height:320px"></div></div>
  <?php if (Auth::is('admin', 'controller') && in_array($v['status'], ['submitted', 'quarantined', 'open'], true)): ?>
  <div class="card mb-3 border-warning"><div class="card-header">تأیید گزارش بازدید</div><div class="card-body">
    <?php if ($v['status'] === 'quarantined' && !Auth::is('admin')): ?><p class="small text-danger">این بازدید خارج از محدوده ثبت شده و فقط مدیر سامانه می‌تواند آن را تأیید کند.</p><?php else: ?>
    <form method="post" action="<?= url('visits/' . $v['id'] . '/review') ?>"><?= Csrf::field() ?>
      <textarea name="note" rows="2" class="form-control form-control-sm mb-2" placeholder="توضیح"></textarea>
      <button name="decision" value="approve" class="btn btn-success btn-sm">تأیید و افزودن به پروفایل پروژه</button>
      <button name="decision" value="reject" class="btn btn-outline-danger btn-sm">رد</button>
      <div class="form-text">با تأیید، پیشرفت مشاهده‌شده در چک‌لیست در محاسبه پیشرفت بندهای اجرایی لحاظ می‌شود.</div>
    </form><?php endif; ?>
  </div></div>
  <?php elseif ($v['reviewed_at']): ?><div class="alert alert-light border small">بررسی: <?= e($v['reviewer']) ?> · <?= jdatetime($v['reviewed_at']) ?><?= $v['review_note'] ? '<br>' . e($v['review_note']) : '' ?></div><?php endif; ?>
</div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const map = App.map('vMap'); const ll = [<?= (float)$v['checkin_lat'] ?>, <?= (float)$v['checkin_lng'] ?>];
  L.marker(ll).addTo(map).bindPopup('ورود بازرس');
  const poly = <?= $v['polygon_geojson'] ?: 'null' ?>;
  const g = [ll];
  if (poly) { const l = L.geoJSON(poly, { style: { color: '#e07a00', weight: 2, fillOpacity: .15 } }).addTo(map); map.fitBounds(l.getBounds().extend(ll), { padding: [30, 30] }); }
  else { <?php if ($v['plat']): ?>L.circleMarker([<?= (float)$v['plat'] ?>, <?= (float)$v['plng'] ?>], { radius: 8 }).addTo(map); map.fitBounds([ll, [<?= (float)$v['plat'] ?>, <?= (float)$v['plng'] ?>]], { padding: [40, 40], maxZoom: 15 });<?php else: ?>map.setView(ll, 14);<?php endif; ?> }
  <?php foreach ($media as $m): if ($m['lat'] === null) continue; ?>L.circleMarker([<?= (float)$m['lat'] ?>, <?= (float)$m['lng'] ?>], { radius: 4, color: '<?= $m['inside'] ? '#198754' : '#dc3545' ?>' }).addTo(map);<?php endforeach; ?>
});
</script>
