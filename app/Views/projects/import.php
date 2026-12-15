<?php use App\Core\Csrf; use App\Services\ProjectService as PS; ?>
<h1 class="h4 mb-3"><?= e($title) ?></h1>
<?php if ($preview === null): ?>
<div class="row g-3">
  <div class="col-lg-6">
    <div class="card"><div class="card-body">
      <form method="post" enctype="multipart/form-data" action="<?= url('projects/import') ?>">
        <?= Csrf::field() ?>
        <label class="form-label">فایل اکسل (xlsx) یا CSV</label>
        <input type="file" name="file" accept=".xlsx,.csv" class="form-control mb-3" required>
        <button class="btn btn-primary">بارگذاری و پیش‌نمایش</button>
        <a class="btn btn-outline-success" href="<?= url('projects/template') ?>">دریافت قالب خالی</a>
      </form>
    </div></div>
  </div>
  <div class="col-lg-6">
    <div class="card"><div class="card-body small">
      <p class="fw-semibold">راهنما</p>
      <ul class="mb-2">
        <li>سطر اول جدول باید عنوان ستون‌ها باشد (سطرهای عنوان بالای جدول نادیده گرفته می‌شوند).</li>
        <li>ستون‌های الزامی: «سرمایه‌گذار (متقاضی)» و «ظرفیت قراردادی MW».</li>
        <li>اگر کد پروژه یا شماره پروانه احداث قبلاً ثبت شده باشد، همان نیروگاه به‌روزرسانی می‌شود؛ در غیر این صورت نیروگاه جدید ساخته می‌شود.</li>
        <li>تاریخ‌ها شمسی (مثل ۱۴۰۵/۰۸/۲۳) و اعداد با ارقام فارسی یا لاتین پذیرفته می‌شود.</li>
        <li>خروجی اکسل همین سامانه دقیقاً با همین ستون‌ها است؛ می‌توانید آن را ویرایش و دوباره وارد کنید.</li>
      </ul>
      <div class="text-muted">ستون‌های شناخته‌شده: <?= e(implode('، ', PS::headers())) ?></div>
    </div></div>
  </div>
</div>
<?php else:
  $counts = array_count_values(array_column($preview, 'action'));
  $labels = array_map(fn($f) => PS::COLUMNS[$f][0], $mapped);
?>
<div class="alert alert-info">
  فایل <b><?= e($fileName) ?></b>: <?= num(count($preview)) ?> ردیف —
  <span class="text-success"><?= num($counts['create'] ?? 0) ?> جدید</span>،
  <span class="text-primary"><?= num($counts['update'] ?? 0) ?> به‌روزرسانی</span>،
  <span class="text-danger"><?= num($counts['error'] ?? 0) ?> خطا (وارد نمی‌شود)</span>.
  <div class="small mt-1">ستون‌های شناسایی‌شده: <?= e(implode('، ', $labels)) ?></div>
</div>
<form method="post" action="<?= url('projects/import/confirm') ?>" class="mb-3 d-flex flex-wrap gap-3 align-items-center">
  <?= Csrf::field() ?><input type="hidden" name="token" value="<?= e($token) ?>">
  <div class="form-check"><input class="form-check-input" type="checkbox" name="overwrite_empty" value="1" id="ow"><label class="form-check-label small" for="ow">خانه‌های خالی فایل، مقدار فعلی را پاک کنند</label></div>
  <button class="btn btn-success" <?= (($counts['create'] ?? 0) + ($counts['update'] ?? 0)) ? '' : 'disabled' ?>>تأیید و ثبت نهایی</button>
  <a href="<?= url('projects/import') ?>" class="btn btn-outline-secondary">انصراف</a>
</form>
<div class="card"><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
  <thead class="table-light"><tr><th>سطر</th><th>عملیات</th><?php foreach ($labels as $l): ?><th><?= e($l) ?></th><?php endforeach; ?></tr></thead>
  <tbody>
  <?php foreach ($preview as $it): ?>
    <tr class="<?= $it['action'] === 'error' ? 'table-danger' : '' ?>">
      <td><?= num($it['line']) ?></td>
      <td class="text-nowrap"><?= match ($it['action']) {
          'create' => '<span class="badge bg-success">جدید</span>',
          'update' => '<span class="badge bg-primary">به‌روزرسانی</span> <small dir="ltr">' . e($it['existing_code']) . '</small>',
          default => '<span class="badge bg-danger">خطا</span><div class="text-danger">' . e(implode(' ', $it['errors'])) . '</div>',
      } ?></td>
      <?php foreach ($mapped as $f): $val = $it['data'][$f] ?? null; ?>
        <td><?= e(is_string($val) && PS::COLUMNS[$f][1] === 'date' ? App\Core\Jalali::format($val) : ($f === 'status' && $val ? PS::STATUSES[$val] : $val)) ?></td>
      <?php endforeach; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>
<?php endif; ?>
