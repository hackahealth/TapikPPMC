<?php
use App\Core\Csrf;
use App\Core\Jalali;
use App\Services\ProjectService as PS;
$isEdit = !empty($p['id']);
$v = function (string $k) use ($p) {
    $x = (string)($p[$k] ?? '');
    if (in_array($k, ['capacity_mw', 'operating_mw', 'voltage_kv'], true) && preg_match('/^-?\d+\.\d+$/', $x)) {
        $x = rtrim(rtrim($x, '0'), '.');
    }
    return e($x);
};
$dateVal = function (string $k) use ($p) {
    $x = $p[$k] ?? '';
    return e(preg_match('/^\d{4}-\d{2}-\d{2}/', (string)$x) ? Jalali::format($x) : $x);
};
$err = fn(string $k) => isset($errors[$k]) ? '<div class="invalid-feedback d-block">' . e($errors[$k]) . '</div>' : '';
$cls = fn(string $k) => isset($errors[$k]) ? ' is-invalid' : '';
$input = function (string $k, string $label, string $col = 'col-md-4', string $extra = '') use ($v, $err, $cls) {
    echo "<div class=\"$col\"><label class=\"form-label\">" . e($label) . "</label><input name=\"$k\" class=\"form-control form-control-sm{$cls($k)}\" value=\"{$v($k)}\" $extra>{$err($k)}</div>";
};
?>
<h1 class="h4 mb-3"><?= e($title) ?></h1>
<?php if ($errors): ?><div class="alert alert-danger">لطفاً خطاهای فرم را برطرف کنید.</div><?php endif; ?>
<form method="post" enctype="multipart/form-data" action="<?= url($isEdit ? 'projects/' . $p['id'] : 'projects') ?>">
<?= Csrf::field() ?>
<div class="row g-3">
  <div class="col-xl-6">
    <div class="card mb-3"><div class="card-header">مشخصات اصلی</div><div class="card-body"><div class="row g-2">
      <?php
      $input('name', 'نام نیروگاه (خالی = خودکار)', 'col-md-8');
      $input('code', 'کد پروژه (خالی = خودکار)', 'col-md-4', 'dir="ltr" placeholder="YZ-PV-001"');
      $input('investor', 'سرمایه‌گذار (متقاضی) *', 'col-md-8', 'required');
      $input('row_no', 'ردیف فهرست قرارداد', 'col-md-4', 'inputmode="numeric"');
      $input('permit_no', 'شماره پروانه احداث', 'col-md-6', 'dir="ltr"');
      $input('contract_type', 'نوع قرارداد', 'col-md-6', 'list="ctypes"');
      ?>
      <datalist id="ctypes"><option>تابلوی سبز بورس انرژی</option><option>ماده 12 قانون رفع موانع تولید</option><option>ماده 12 ویژه</option><option>تامین برق پایدار صنایع</option></datalist>
      <?php
      $input('capacity_mw', 'ظرفیت قراردادی (MW) *', 'col-md-4', 'required inputmode="decimal"');
      $input('operating_mw', 'در بهره‌برداری (MW)', 'col-md-4', 'inputmode="decimal"');
      ?>
      <label class="col-12"><input type="checkbox" class="form-check-input" name="monitoring_paused" value="1" <?= !empty($p['monitoring_paused'])?'checked':'' ?>> توقف به دلیل عدم اقدام و خروج از پایش (لغو برنامه‌های آینده)</label>
      <?php if ($isEdit && PS::locationLocked($p)): ?><div class="col-12 text-warning-emphasis">موقعیت تأیید شده یا گزارش ثبت شده است. تغییرات نقشه و مختصات ذخیره نخواهد شد.</div>
      <?php elseif ($isEdit && \App\Core\Auth::is('admin')): ?><label class="col-12"><input type="checkbox" name="approve_location" value="1"> تأیید نهایی و قفل موقعیت پس از ذخیره</label><?php endif; ?>
      <div class="col-md-4"><label class="form-label">وضعیت</label><select name="status" class="form-select form-select-sm">
        <?php foreach (PS::STATUSES as $k => $s): ?><option value="<?= $k ?>" <?= ($p['status'] ?? '') === $k ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
      <?php
      $input('county', 'شهرستان', 'col-md-4', 'list="counties"');
      $input('substation', 'پست محل اتصال', 'col-md-4');
      $input('voltage_kv', 'ولتاژ (kV)', 'col-md-4', 'inputmode="decimal"');
      $input('connection_permit_validity', 'اعتبار مجوز اتصال', 'col-md-6', 'placeholder="۱۴۰۵/۰۹/۳۰ یا مجوز صادر نشده"');
      $input('epc_contractor', 'پیمانکار EPC متقاضی', 'col-md-6');
      $input('location_desc', 'آدرس / محل', 'col-12');
      ?>
      <datalist id="counties"><?php foreach (['یزد','اردکان','میبد','مهریز','اشکذر','ابرکوه','بافق','تفت','خاتم','بهاباد','زارچ'] as $c): ?><option><?= $c ?></option><?php endforeach; ?></datalist>
    </div></div></div>

    <div class="card mb-3"><div class="card-header">نمایندگان و زمان‌بندی</div><div class="card-body"><div class="row g-2">
      <?php
      $input('applicant_rep_name', 'رابط / نماینده متقاضی', 'col-md-6');
      $input('applicant_rep_mobile', 'تلفن رابط', 'col-md-6', 'dir="ltr"');
      $input('employer_rep_name', 'نماینده کارفرما (برق منطقه‌ای یزد)', 'col-md-6');
      $input('employer_rep_mobile', 'موبایل نماینده کارفرما', 'col-md-6', 'dir="ltr"');
      ?>
      <div class="col-md-6"><label class="form-label">تاریخ شروع</label><input name="start_date" class="form-control form-control-sm<?= $cls('start_date') ?>" value="<?= $dateVal('start_date') ?>" placeholder="۱۴۰۵/۰۱/۱۵"><?= $err('start_date') ?></div>
      <div class="col-md-6"><label class="form-label">تاریخ بهره‌برداری برنامه‌ای</label><input name="cod_planned" class="form-control form-control-sm<?= $cls('cod_planned') ?>" value="<?= $dateVal('cod_planned') ?>" placeholder="۱۴۰۶/۰۶/۳۱"><?= $err('cod_planned') ?></div>
      <div class="col-md-6"><label class="form-label">پیش‌بینی مدیریتی بهره‌برداری (اختیاری)</label><input name="forecast_override_date" class="form-control form-control-sm<?= $cls('forecast_override_date') ?>" value="<?= $dateVal('forecast_override_date') ?>" placeholder="۱۴۰۵/۱۰/۲۰"><?= $err('forecast_override_date') ?></div>
      <div class="col-md-6"><label class="form-label">لوگو (PNG/JPG تا ۱ مگابایت)</label><input type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="form-control form-control-sm"></div>
      <?php $input('geofence_margin_m', 'حاشیه مجاز حضور بازرس (متر)', 'col-md-6', 'inputmode="numeric"'); ?>
      <div class="col-12"><label class="form-label">توضیحات</label><textarea name="notes" rows="3" class="form-control form-control-sm"><?= $v('notes') ?></textarea></div>
    </div></div></div>
  </div>

  <div class="col-xl-6">
    <div class="card mb-3"><div class="card-header">موقعیت دقیق و محدوده نیروگاه</div>
      <div class="card-body pb-2">
        <div class="row g-2 mb-2">
          <?php $input('lat', 'عرض جغرافیایی (Lat)', 'col-4', 'dir="ltr" id="lat"'); $input('lng', 'طول جغرافیایی (Lng)', 'col-4', 'dir="ltr" id="lng"'); ?>
          <div class="col-4"><label class="form-label">UTM</label><div id="utm" class="form-control form-control-sm bg-light" dir="ltr">—</div></div>
        </div>
        <div class="small text-muted mb-2">برای ثبت نقطه روی نقشه کلیک کنید. با ابزار چندضلعی (بالای نقشه) محدوده دقیق نیروگاه را رسم کنید؛ این محدوده برای کنترل حضور بازرس استفاده می‌شود.</div>
        <?= $err('polygon_geojson') ?>
      </div>
      <div id="pickMap" style="height:480px"></div>
      <input type="hidden" name="polygon_geojson" id="polygon_geojson" value="<?= $v('polygon_geojson') ?>">
      <div class="card-footer small d-flex justify-content-between"><span id="areaInfo"></span><button type="button" class="btn btn-sm btn-link text-danger p-0" id="clearPoly">حذف محدوده</button></div>
    </div>
  </div>
</div>
<div class="d-flex gap-2 mb-4">
  <button class="btn btn-primary">ذخیره</button>
  <a class="btn btn-outline-secondary" href="<?= url($isEdit ? 'projects/' . $p['id'] : 'projects') ?>">انصراف</a>
</div>
</form>
<script>document.addEventListener('DOMContentLoaded', function () { App.mapPicker('pickMap'); });</script>
