<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\SatelliteService as SS; ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'satellite']) ?>
<div class="row g-3">
<div class="col-xl-8">
  <div class="card mb-3"><div class="card-header d-flex flex-wrap justify-content-between gap-2"><span>مقایسه تصاویر</span>
    <span class="d-flex gap-1"><select id="imgA" class="form-select form-select-sm"></select><select id="imgB" class="form-select form-select-sm"></select></span></div>
    <?php if (count($images) >= 1): ?>
    <div class="position-relative bg-dark" id="cmp" style="user-select:none">
      <img id="cmpB" class="w-100 d-block" alt=""><div id="cmpAWrap" class="position-absolute top-0 start-0 h-100 overflow-hidden" style="width:50%"><img id="cmpA" class="h-100" alt="" style="max-width:none"></div>
      <input type="range" id="cmpR" min="0" max="100" value="50" class="form-range position-absolute bottom-0 start-0 w-100 px-3">
    </div>
    <div class="card-footer small text-muted">کشیدن نوار: مقایسه دو تاریخ (راست: تصویر اول، چپ: تصویر دوم).</div>
    <?php else: ?><div class="card-body text-muted">هنوز تصویری ثبت نشده است.</div><?php endif; ?>
  </div>
  <div class="card mb-3"><div class="card-header">روی نقشه</div><div id="satMap" style="height:420px"></div></div>
</div>
<div class="col-xl-4">
  <?php if (Auth::is('admin', 'controller')): ?>
  <div class="card mb-3"><div class="card-header">دریافت Sentinel-2</div><div class="card-body small">
    <?php if ($configured): ?><form method="post" action="<?= url('projects/' . $p['id'] . '/satellite/fetch') ?>" class="d-flex gap-2"><?= Csrf::field() ?>
      <select name="days" class="form-select form-select-sm"><option value="15">۱۵ روز اخیر</option><option value="30" selected>۳۰ روز اخیر</option><option value="60">۶۰ روز اخیر</option></select>
      <button class="btn btn-sm btn-primary text-nowrap">دریافت کم‌ابرترین تصویر</button></form>
    <div class="form-text">به‌طور خودکار هر ماه برای نیروگاه‌های دارای موقعیت دریافت می‌شود.</div>
    <?php else: ?>کلید Copernicus Data Space در <a href="<?= url('settings#satellite') ?>">تنظیمات</a> ثبت نشده است (رایگان: dataspace.copernicus.eu).<?php endif; ?>
  </div></div>
  <div class="card mb-3"><div class="card-header">بارگذاری تصویر با کیفیت بالاتر</div><div class="card-body">
    <form method="post" enctype="multipart/form-data" action="<?= url('projects/' . $p['id'] . '/satellite/upload') ?>" class="small"><?= Csrf::field() ?>
      <select name="source" class="form-select form-select-sm mb-2"><?php foreach (SS::SOURCES as $k => $v): ?><option value="<?= $k ?>"><?= e($v) ?></option><?php endforeach; ?></select>
      <div class="row g-2 mb-2"><div class="col-6"><input name="captured_at" class="form-control form-control-sm" placeholder="تاریخ تصویر ۱۴۰۵/۰۸/۲۰" required></div><div class="col-6"><input name="resolution_m" class="form-control form-control-sm" placeholder="قدرت تفکیک (متر)"></div></div>
      <input name="bbox" class="form-control form-control-sm mb-2" dir="ltr" placeholder="bbox: minLng,minLat,maxLng,maxLat (خالی = محدوده نیروگاه)">
      <input type="file" name="file" accept="image/png,image/jpeg" class="form-control form-control-sm mb-2" required>
      <input name="note" class="form-control form-control-sm mb-2" placeholder="توضیح / شماره سفارش">
      <button class="btn btn-sm btn-outline-primary">ثبت</button>
      <div class="form-text">تصاویر تجاری (PlanetScope ۳ متر، Pléiades ۰٫۵ متر از SkyFi و …) را با فرمت PNG/JPG بریده‌شده به محدوده نیروگاه بارگذاری کنید.</div>
    </form></div></div>
  <?php endif; ?>
  <div class="card mb-3"><div class="card-header">فهرست تصاویر</div><ul class="list-group list-group-flush small">
    <?php foreach ($images as $i): ?><li class="list-group-item d-flex justify-content-between"><a target="_blank" href="<?= url('satellite/' . $i['id']) ?>"><?= jdate($i['captured_at']) ?> — <?= e(SS::SOURCES[$i['source']] ?? $i['source']) ?></a>
      <div class="text-end"><span class="text-muted"><?= $i['cloud_pct'] !== null ? 'ابر ' . num($i['cloud_pct'], 0) . '٪' : '' ?></span>
      <span class="badge bg-<?= $i['report_status']==='approved'?'success':($i['report_status']==='rejected'?'danger':'secondary') ?>"><?= ['approved'=>'تأیید گزارش','rejected'=>'رد گزارش','pending'=>'در انتظار تأیید'][$i['report_status']] ?? 'در انتظار تأیید' ?></span>
      <?php if (Auth::is('admin','controller')): ?><form method="post" class="mt-1 d-flex gap-1" action="<?= url('satellite/'.$i['id'].'/report-review') ?>"><?= Csrf::field() ?><?php if ($i['report_status']!=='approved'): ?><button class="btn btn-sm btn-outline-success" name="decision" value="approved">تأیید برای گزارش</button><?php endif; ?><?php if ($i['report_status']!=='rejected'): ?><button class="btn btn-sm btn-outline-danger" name="decision" value="rejected">رد</button><?php endif; ?></form><?php endif; ?></div></li><?php endforeach; ?>
  </ul>
  <?php if ($p['lat']): ?><div class="card-footer small"><a target="_blank" rel="noopener" href="https://livingatlas.arcgis.com/wayback/#mapCenter=<?= (float)$p['lng'] ?>%2C<?= (float)$p['lat'] ?>%2C16">آرشیو تاریخی Esri Wayback (فقط مشاهده)</a></div><?php endif; ?>
  </div>
</div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const imgs = <?= json_encode(array_map(fn($i) => ['id' => (int)$i['id'], 'url' => url('satellite/' . $i['id']), 'label' => App\Core\Jalali::format($i['captured_at']) . ' ' . $i['source'], 'bbox' => array_map('floatval', explode(',', $i['bbox']))], $images), JSON_UNESCAPED_UNICODE) ?>;
  const map = App.map('satMap');
  const bb = <?= json_encode($bbox) ?>;
  const poly = <?= $p['polygon_geojson'] ?: 'null' ?>;
  let overlay = null;
  if (bb) map.fitBounds([[bb[1], bb[0]], [bb[3], bb[2]]]);
  if (poly) L.geoJSON(poly, { style: { color: '#ffb000', weight: 2, fill: false } }).addTo(map);
  const A = document.getElementById('imgA'), B = document.getElementById('imgB');
  imgs.forEach((im, i) => { A.add(new Option(im.label, i)); B.add(new Option(im.label, i)); });
  if (imgs.length > 1) { A.value = imgs.length - 1; B.value = 0; }
  function show() {
    if (!imgs.length) return;
    const a = imgs[A.value], b = imgs[B.value];
    document.getElementById('cmpA').src = a.url; document.getElementById('cmpB').src = b.url;
    const w = document.getElementById('cmp').clientWidth; document.getElementById('cmpA').style.width = w + 'px';
    if (overlay) map.removeLayer(overlay);
    overlay = L.imageOverlay(b.url, [[b.bbox[1], b.bbox[0]], [b.bbox[3], b.bbox[2]]], { opacity: .9 }).addTo(map);
  }
  A.addEventListener('change', show); B.addEventListener('change', show);
  const r = document.getElementById('cmpR'); if (r) r.addEventListener('input', () => document.getElementById('cmpAWrap').style.width = r.value + '%');
  window.addEventListener('resize', show); show();
});
</script>
