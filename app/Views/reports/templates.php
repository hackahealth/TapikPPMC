<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\ReportService as RS; ?>
<div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4 mb-0">قالب‌های گزارش</h1><a class="btn btn-sm btn-outline-secondary" href="<?= url('reports') ?>">بازگشت به گزارش‌ها</a></div>
<div class="row g-3">
<div class="col-lg-3"><div class="list-group small">
  <?php foreach ($templates as $t): ?><a class="list-group-item list-group-item-action <?= $edit && (string)$edit['id'] === (string)$t['id'] ? 'active' : '' ?>" href="<?= url('reports/templates/' . $t['id']) ?>"><?= e($t['name']) ?><br><span class="opacity-75"><?= $t['scope'] === 'overall' ? 'کلی' : 'هر نیروگاه' ?> · <?= $t['is_approved'] ? 'مصوب' : 'پیشنهادی' ?></span></a><?php endforeach; ?>
  <a class="list-group-item list-group-item-action text-primary" href="<?= url('reports/templates/new') ?>">+ قالب جدید</a>
</div></div>
<div class="col-lg-9"><?php if (!$edit): ?><div class="text-muted">یک قالب را برای ویرایش انتخاب کنید. وقتی قالب مصوب کارفرما رسید، بخش‌ها را مطابق آن تنظیم و تیک «مصوب» را بزنید.</div><?php else:
$secs = json_decode((string)$edit['sections_json'], true) ?: []; for ($i = 0; $i < 4; $i++) $secs[] = ['key' => '', 'title' => '', 'type' => 'text']; ?>
<form method="post" action="<?= url('reports/templates/' . $edit['id']) ?>"><?= Csrf::field() ?>
<div class="row g-2 mb-3"><div class="col-md-6"><input name="name" value="<?= e($edit['name']) ?>" class="form-control" placeholder="نام قالب" required></div>
<div class="col-md-3"><select name="scope" class="form-select"><option value="project" <?= $edit['scope'] === 'project' ? 'selected' : '' ?>>گزارش هر نیروگاه</option><option value="overall" <?= $edit['scope'] === 'overall' ? 'selected' : '' ?>>گزارش کلی</option></select></div>
<div class="col-md-3 d-flex align-items-center"><?php if (Auth::is('admin')): ?><label class="form-check"><input type="checkbox" class="form-check-input" name="is_approved" value="1" <?= $edit['is_approved'] ? 'checked' : '' ?>> قالب مصوب کارفرما</label><?php endif; ?></div></div>
<div class="table-responsive"><table class="table table-sm small align-middle"><thead class="table-light"><tr><th style="width:28%">عنوان بخش</th><th style="width:12%">نوع</th><th>منبع داده (جدول) / راهنمای نگارش (متن)</th><th style="width:10%">کلید</th></tr></thead><tbody>
<?php foreach ($secs as $s): ?><tr><td><input name="s_title[]" value="<?= e($s['title']) ?>" class="form-control form-control-sm"></td>
<td><select name="s_type[]" class="form-select form-select-sm"><option value="text" <?= $s['type'] === 'text' ? 'selected' : '' ?>>متن</option><option value="auto" <?= $s['type'] === 'auto' ? 'selected' : '' ?>>جدول خودکار</option></select></td>
<td><select name="s_source[]" class="form-select form-select-sm mb-1"><option value="">— منبع داده —</option><?php foreach (RS::SOURCES as $k => $l): ?><option value="<?= $k ?>" <?= ($s['source'] ?? '') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
<input name="s_hint[]" value="<?= e($s['hint'] ?? '') ?>" class="form-control form-control-sm" placeholder="راهنمای نگارش بخش متنی"></td>
<td><input name="s_key[]" value="<?= e($s['key']) ?>" class="form-control form-control-sm" dir="ltr"></td></tr><?php endforeach; ?>
</tbody></table></div>
<div class="form-text mb-2">برای حذف یک بخش، عنوان آن را خالی کنید. ترتیب سطرها ترتیب بخش‌ها در گزارش است.</div>
<button class="btn btn-primary">ذخیره قالب</button></form>
<?php endif; ?></div></div>
