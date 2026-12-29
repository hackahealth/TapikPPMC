<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Utm;
use App\Core\AuditLog;
use App\Services\ProjectService as PS;
use App\Controllers\WbsController;
$utm = ($p['lat'] !== null && $p['lng'] !== null) ? Utm::fromLatLng((float)$p['lat'], (float)$p['lng']) : null;
$field = function (string $label, $value, bool $ltr = false) {
    echo '<div class="col-sm-6 col-xl-4"><div class="text-muted small">' . e($label) . '</div><div class="fw-semibold"' . ($ltr ? ' dir="ltr" style="text-align:right"' : '') . '>' . ($value === null || $value === '' ? '—' : $value) . '</div></div>';
};
?>
<div class="d-flex flex-wrap align-items-center gap-3 mb-3">
  <?php if ($p['logo_path']): ?><img src="<?= url('projects/' . $p['id'] . '/logo') ?>" alt="لوگو" class="rounded border bg-white" style="width:64px;height:64px;object-fit:contain"><?php else: ?>
  <div class="rounded border bg-white d-flex align-items-center justify-content-center fs-2" style="width:64px;height:64px">☀</div><?php endif; ?>
  <div class="flex-grow-1">
    <h1 class="h4 mb-1"><?= e($p['name']) ?></h1>
    <div class="text-muted small"><span dir="ltr"><?= e($p['code']) ?></span> · متقاضی: <?= e($p['investor']) ?> · <span class="badge bg-<?= PS::STATUS_COLORS[$p['status']] ?>"><?= e(PS::STATUSES[$p['status']]) ?></span></div>
  </div>
  <?php if (Auth::canManageProjects()): ?><a class="btn btn-outline-primary btn-sm" href="<?= url('projects/' . $p['id'] . '/edit') ?>">ویرایش شناسنامه</a><?php endif; ?>
</div>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => '', 'noTitle' => true]) ?>

<div class="row g-3 mb-3">
  <div class="col-6 col-md-3"><div class="card stat"><div class="card-body py-2"><div class="text-muted small">ظرفیت قراردادی</div><div class="fs-4 fw-bold"><?= num($p['capacity_mw'], 2) ?> MW</div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat"><div class="card-body py-2"><div class="text-muted small">در بهره‌برداری</div><div class="fs-4 fw-bold text-success"><?= num($p['operating_mw'], 2) ?> MW</div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat"><div class="card-body py-2"><div class="text-muted small">پیشرفت وزنی تأییدشده</div><div class="fs-4 fw-bold text-primary"><?= num($progress, 2) ?>٪</div></div></div></div>
  <div class="col-6 col-md-3"><div class="card stat"><div class="card-body py-2"><div class="text-muted small">مساحت محدوده</div><div class="fs-4 fw-bold"><?= $p['area_ha'] ? num($p['area_ha'], 1) . ' هکتار' : '—' ?></div></div></div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-xl-7">
    <div class="card h-100"><div class="card-header">شناسنامه نیروگاه</div><div class="card-body"><div class="row g-3">
      <?php
      $field('ردیف فهرست قرارداد', num($p['row_no']));
      $field('شماره پروانه احداث', e($p['permit_no']), true);
      $field('نوع قرارداد', e($p['contract_type']));
      $field('شهرستان', e($p['county']));
      $field('پست محل اتصال', e($p['substation']));
      $field('ولتاژ اتصال', $p['voltage_kv'] !== null ? num($p['voltage_kv']) . ' کیلوولت' : null);
      $field('اعتبار مجوز اتصال', e(fa_digits($p['connection_permit_validity'] ?? '')));
      $field('آدرس / محل', e($p['location_desc']));
      $field('پیمانکار EPC', e($p['epc_contractor']));
      $field('رابط متقاضی', e($p['applicant_rep_name']));
      $field('تلفن رابط', e($p['applicant_rep_mobile']), true);
      $field('نماینده کارفرما', e($p['employer_rep_name']) . ($p['employer_rep_mobile'] ? ' <span dir="ltr" class="text-muted">' . e($p['employer_rep_mobile']) . '</span>' : ''));
      $field('تاریخ شروع', jdate($p['start_date']));
      $field('تاریخ بهره‌برداری برنامه‌ای', jdate($p['cod_planned']));
      $field('پیش‌بینی مدیریتی بهره‌برداری', jdate($p['forecast_override_date'] ?? null));
      $field('حاشیه مجاز حضور بازرس', num($p['geofence_margin_m']) . ' متر');
      ?>
      <?php if ($p['notes']): ?><div class="col-12"><div class="text-muted small">توضیحات</div><div style="white-space:pre-line"><?= e($p['notes']) ?></div></div><?php endif; ?>
    </div></div></div>
  </div>
  <div class="col-xl-5">
    <div class="card h-100"><div class="card-header d-flex justify-content-between"><span>موقعیت و محدوده <?= \App\Services\ProjectService::locationLocked($p)?' · قفل شده':'' ?></span>
      <?php if ($utm): ?><span class="small text-muted" dir="ltr">UTM <?= $utm['zone'] . $utm['hemi'] ?> · E <?= number_format($utm['easting'], 0, '.', '') ?> · N <?= number_format($utm['northing'], 0, '.', '') ?></span><?php endif; ?></div>
      <?php if ($p['lat'] !== null): ?>
        <div id="projMap" style="height:340px"></div>
        <div class="card-footer small text-muted" dir="ltr" style="text-align:right"><?= number_format((float)$p['lat'], 6) ?>, <?= number_format((float)$p['lng'], 6) ?></div>
      <?php else: ?>
        <div class="card-body text-center text-muted py-5">موقعیت نیروگاه هنوز ثبت نشده است.<?php if (Auth::canManageProjects()): ?><br><a href="<?= url('projects/' . $p['id'] . '/edit') ?>">ثبت موقعیت و محدوده روی نقشه</a><?php endif; ?></div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if (Auth::is('admin')): ?>
<div class="card mb-3 border-primary" id="admin-progress">
  <div class="card-header">ثبت مستقیم پیشرفت توسط مدیر</div>
  <div class="card-body">
    <p class="small text-muted">فقط درصد بندهایی را که قصد تغییر دارید وارد کنید. ثبت با دلیل مکتوب، مستقل از مدارک و ادعای متقاضی است؛ صفر و اصلاح کاهشی نیز ثبت می‌شود.</p>
    <form method="post" action="<?= url('projects/'.$p['id'].'/admin-progress') ?>">
      <?= Csrf::field() ?>
      <input type="hidden" name="request_id" value="<?= e(bin2hex(random_bytes(16))) ?>">
      <div class="row g-2 mb-3">
        <div class="col-md-4"><label class="form-label">تاریخ مبنا (میلادی)</label><input type="date" name="date" class="form-control" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required></div>
        <div class="col-md-4"><label class="form-label">شناسه بازدید تأییدشده (اختیاری)</label><input type="number" min="1" step="1" name="visit_id" class="form-control"></div>
        <div class="col-md-12"><label class="form-label">دلیل / گزارش مبنا</label><textarea name="reason" class="form-control" minlength="5" maxlength="1000" required></textarea></div>
      </div>
      <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>کد</th><th>شرح</th><th>تأیید فعلی ٪</th><th>درصد جدید ٪</th></tr></thead><tbody>
        <?php foreach ($wbs as $w): if (!$w['is_leaf'] || $w['pweight'] === null) continue; ?>
          <tr><td><?= e($w['code']) ?></td><td><?= e($w['title']) ?></td><td><?= num($w['approved_progress'] ?? 0,2) ?></td><td><input class="form-control form-control-sm" style="max-width:120px" name="progress[<?= e($w['code']) ?>]" type="number" min="0" max="100" step="0.01" placeholder="بدون تغییر"></td></tr>
        <?php endforeach; ?>
      </tbody></table></div>
      <label class="form-check mb-3"><input type="checkbox" class="form-check-input" name="confirm" value="1" required> ثبت این درصدها به عنوان تصمیم مدیریتی را تأیید می‌کنم.</label>
      <button class="btn btn-primary">ثبت و محاسبه پیشرفت</button>
    </form>
  </div>
</div>
<?php endif; ?>
<div class="card mb-3">
  <div class="card-header">ساختار شکست کار و پیشرفت</div>
  <div class="table-responsive"><table class="table table-sm mb-0 small align-middle">
    <thead class="table-light"><tr><th>کد</th><th>شرح</th><th>نوع مستند</th><th class="text-end">وزن ٪</th><th class="text-end">ادعای متقاضی ٪</th><th class="text-end">تأییدشده ٪</th><th class="text-end">سهم وزنی</th></tr></thead>
    <tbody>
    <?php foreach ($wbs as $w): $wt = (float)($w['pweight'] ?? $w['weight']); ?>
      <tr class="<?= $w['is_leaf'] ? '' : 'table-group fw-semibold' ?>">
        <td dir="ltr" class="text-end"><?= e($w['code']) ?></td>
        <td style="padding-right:<?= ($w['level'] - 1) * 1.2 ?>rem"><?= e($w['title']) ?></td>
        <td><?= $w['evidence_type'] ? e(WbsController::EVIDENCE[$w['evidence_type']]) : '' ?></td>
        <td class="text-end"><?= num($wt, 2) ?></td>
        <td class="text-end"><?= $w['is_leaf'] ? num($w['claimed_progress'] ?? 0) : '' ?></td>
        <td class="text-end"><?= $w['is_leaf'] ? num($w['approved_progress'] ?? 0) : '' ?></td>
        <td class="text-end"><?= $w['is_leaf'] ? num($wt * (float)($w['approved_progress'] ?? 0) / 100, 3) : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-footer small text-muted">پیشرفت از مدارک، بازدیدها و تصمیمات تأییدشده محاسبه می‌شود.</div>
</div>

<div class="row g-3">
  <div class="col-lg-6" id="members">
    <div class="card h-100"><div class="card-header">اعضای پروژه (متقاضی و بازرس)</div>
      <ul class="list-group list-group-flush">
        <?php foreach ($members as $m): ?>
          <li class="list-group-item d-flex justify-content-between"><span><?= e($m['full_name']) ?> <small class="text-muted"><?= e($m['organization']) ?></small></span><span class="badge bg-light text-dark border"><?= e(Auth::ROLES[$m['role']]) ?></span></li>
        <?php endforeach; ?>
        <?php if ($liaison && Auth::canManageProjects()): ?>
          <li class="list-group-item">رابط ربات · <?= e($liaison['full_name']) ?> <bdi><?= e($liaison['mobile']) ?></bdi></li>
        <?php endif; ?>
        <?php if (!$members): ?><li class="list-group-item text-muted">هنوز عضوی تعیین نشده است.</li><?php endif; ?>
      </ul>
      <?php if (Auth::canManageProjects() && $allUsers): ?>
      <div class="card-body border-top">
        <form method="post" action="<?= url('projects/' . $p['id'] . '/members') ?>">
          <?= Csrf::field() ?>
          <select name="user_ids[]" multiple class="form-select form-select-sm" size="6">
            <?php $mids = array_column($members, 'id'); foreach ($allUsers as $au): ?>
              <option value="<?= $au['id'] ?>" <?= in_array($au['id'], $mids) ? 'selected' : '' ?>><?= e($au['full_name']) ?> — <?= e(Auth::ROLES[$au['role']]) ?><?= $au['organization'] ? ' (' . e($au['organization']) . ')' : '' ?></option>
            <?php endforeach; ?>
          </select>
          <div class="form-text">با نگه داشتن Ctrl چند نفر را انتخاب کنید.</div>
          <button class="btn btn-sm btn-primary mt-2">ذخیره اعضا</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
  </div>
  <div class="col-lg-6">
    <div class="card h-100"><div class="card-header">سوابق تغییرات</div>
      <ul class="list-group list-group-flush small">
        <?php foreach ($log as $l): ?>
          <li class="list-group-item"><span class="text-muted"><?= jdatetime($l['created_at']) ?></span> · <?= e(AuditLog::LABELS[$l['action']] ?? $l['action']) ?> · <?= e($l['full_name'] ?? 'سیستم') ?>
          <?php if ($l['action'] === 'project.update' && ($d = json_decode((string)$l['details'], true)) && !empty($d['changes'])): ?>
            <div class="text-muted"><?= e(implode('، ', array_keys($d['changes']))) ?></div>
          <?php endif; ?></li>
        <?php endforeach; ?>
        <?php if (!$log): ?><li class="list-group-item text-muted">—</li><?php endif; ?>
      </ul>
    </div>
  </div>
</div>

<?php if ($p['lat'] !== null): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const map = App.map('projMap');
  const ll = [<?= (float)$p['lat'] ?>, <?= (float)$p['lng'] ?>];
  L.marker(ll).addTo(map);
  const poly = <?= $p['polygon_geojson'] ?: 'null' ?>;
  if (poly) {
    const layer = L.geoJSON(poly, { style: { color: '#e07a00', weight: 2, fillOpacity: .15 } }).addTo(map);
    map.fitBounds(layer.getBounds(), { padding: [20, 20] });
  } else { map.setView(ll, 14); }
});
</script>
<?php endif; ?>
