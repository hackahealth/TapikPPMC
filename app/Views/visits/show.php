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
  <?php $vis = array_values(array_filter($media, fn($m) => in_array($m['type'], ['photo', 'video'], true) && $m['stored_path']));
        $other = array_values(array_filter($media, fn($m) => !in_array($m['type'], ['photo', 'video'], true) || !$m['stored_path'])); ?>
  <div class="card mb-3" id="gallery"><div class="card-header d-flex justify-content-between align-items-center">
    <span>گالری عکس و فیلم (<?= num(count($vis)) ?>)</span><a class="small" href="<?= url('projects/' . $v['project_id'] . '/gallery') ?>">گالری همه بازدیدهای نیروگاه</a></div>
    <div class="card-body p-2">
    <?php if ($vis): ?><?= App\Core\View::partial('visits/_media_grid', ['items' => $vis, 'gid' => 'visit' . $v['id'], 'showDecide' => true]) ?>
    <?php else: ?><div class="small text-muted p-2">عکس یا فیلمی ثبت نشده است.</div><?php endif; ?>
    <?php if (VS::canAddMedia($v)): ?>
      <form method="post" action="<?= url('visits/' . $v['id'] . '/upload') ?>" enctype="multipart/form-data" class="border-top mt-2 pt-2 row g-2 align-items-end"><?= Csrf::field() ?>
        <div class="col-md-5"><label class="form-label small mb-0">افزودن عکس، فیلم یا گزارش صوتی (چند فایل)</label><input type="file" name="files[]" multiple accept="image/*,video/*,audio/*,.ogg,.opus,.m4a,.amr" class="form-control form-control-sm" required></div>
        <div class="col-md-4"><label class="form-label small mb-0">شرح</label><input name="caption" maxlength="2000" class="form-control form-control-sm"></div>
        <div class="col-md-2"><label class="form-label small mb-0">بند WBS</label><input name="wbs_code" maxlength="20" dir="ltr" class="form-control form-control-sm"></div>
        <div class="col-md-1"><button class="btn btn-sm btn-primary w-100">ثبت</button></div>
        <div class="col-12 d-flex flex-wrap gap-3 small">
          <label class="form-check"><input type="checkbox" class="form-check-input" name="prestamped" value="1" <?= !empty(Auth::user()['photos_prestamped']) ? 'checked' : '' ?>> عکس‌ها خودشان واترمارک تاریخ و UTM دارند (واترمارک دوباره زده نشود)</label>
          <?php if (App\Services\AudioReport::configured()): ?><label class="form-check"><input type="checkbox" class="form-check-input" name="audio_report" value="1" checked> صدا با هوش مصنوعی به گزارش بازدید تبدیل شود</label><?php endif; ?></div>
        <div class="col-12 form-text mt-0">برای عکس بدون واترمارک، تاریخ و UTM درج می‌شود؛ هش همه فایل‌ها ثبت می‌شود. همه موارد تا بازبینی شما موقت‌اند.</div>
      </form>
    <?php endif; ?>
    </div></div>
  <?php if ($other): ?>
  <div class="card mb-3"><div class="card-header">گزارش صوتی و یادداشت‌ها (<?= num(count($other)) ?>)</div><div class="card-body"><div class="row g-2">
  <?php foreach ($other as $m): ?>
    <div class="col-md-6"><div class="border rounded p-2 small h-100 <?= $m['quarantine'] === 'pending' ? 'border-danger' : '' ?>">
      <?php if ($m['type'] === 'file' && $m['stored_path']): ?>
        <a href="<?= url('media/' . $m['id']) ?>" download><?= e($m['original_name']) ?></a>
        <div><?= e($m['body']) ?></div>
      <?php elseif ($m['type'] === 'audio' && $m['stored_path']): ?><audio src="<?= url('media/' . $m['id']) ?>" controls class="w-100 mb-1"></audio>
        <?php if ($m['body']): ?><div class="text-muted mb-1"><?= e($m['body']) ?></div><?php endif; ?>
        <?php if ($m['transcript']): ?><details class="mb-1"><summary>متن صدا (هوش مصنوعی)</summary><div class="p-2 bg-light rounded" style="white-space:pre-line"><?= e($m['transcript']) ?></div></details><?php endif; ?>
        <?php if ($m['ai_status'] === 'error'): ?><div class="text-danger">خطای تبدیل: <?= e($m['ai_error']) ?></div><?php elseif ($m['ai_status'] === 'running'): ?><div class="text-info">در حال تبدیل…</div><?php endif; ?>
        <?php if (VS::canAddMedia($v) && App\Services\AudioReport::configured()): ?><form method="post" action="<?= url('media/' . $m['id'] . '/transcribe') ?>" class="mb-1"><?= Csrf::field() ?>
          <button class="btn btn-sm btn-outline-primary py-0"><?= $m['transcript'] ? 'تبدیل دوباره به گزارش' : 'تبدیل به گزارش با هوش مصنوعی' ?></button></form><?php endif; ?>
      <?php else: ?><div class="p-2 bg-light rounded mb-1" style="white-space:pre-line"><?= e($m['body']) ?></div><?php endif; ?>
      <div><?= VS::MEDIA_LABELS[$m['type']] ?> · <?= jdatetime($m['taken_at']) ?> · <span dir="ltr"><?= e($m['utm'] ?? 'بدون موقعیت') ?></span><?= $m['wbs_code'] ? ' · بند ' . e($m['wbs_code']) : '' ?></div>
      <div class="text-muted">SHA-256: <code dir="ltr"><?= e(substr((string)$m['sha256'], 0, 20)) ?>…</code></div>
      <?php if ($m['quarantine'] === 'pending'): ?><div class="text-danger">قرنطینه: <?= e($m['quarantine_reason']) ?></div>
        <?php if (Auth::is('admin')): ?><form method="post" action="<?= url('media/' . $m['id'] . '/decide') ?>" class="d-flex gap-1 mt-1"><?= Csrf::field() ?><input type="hidden" name="back" value="visit">
          <button name="decision" value="approve" class="btn btn-sm btn-success py-0">تأیید</button><button name="decision" value="reject" class="btn btn-sm btn-outline-danger py-0">رد</button></form><?php endif; ?>
      <?php elseif ($m['quarantine'] === 'rejected'): ?><div class="text-danger">ردشده</div><?php endif; ?>
    </div></div>
  <?php endforeach; ?>
  </div></div></div>
  <?php endif; ?>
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
