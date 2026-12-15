<?php use App\Core\Csrf; use App\Services\MinutesService as MS; $d = $t['def'];
$srcSel = function (string $name, string $cur) { $h = '<select name="' . $name . '" class="form-select form-select-sm">'; foreach (MS::SOURCES as $k => $l) $h .= '<option value="' . e($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . e($l) . '</option>'; return $h . '</select>'; };
$wbsSel = function (string $cur) use ($wbs) { $h = '<select name="rows_wbs[]" class="form-select form-select-sm"><option value="">— بدون بند —</option>'; foreach ($wbs as $w) $h .= '<option value="' . e($w['code']) . '"' . ($w['code'] === $cur ? ' selected' : '') . '>' . e($w['code'] . ' ' . $w['title']) . '</option>'; return $h . '</select>'; };
$fieldRows = function (string $sec, array $list) use ($srcSel) { $h = ''; foreach (array_merge($list, [['label' => '', 'source' => '']]) as $i => $f) {
  $h .= '<tr><td style="width:70px"><input name="' . $sec . '_order[]" value="' . ($i + 1) . '" class="form-control form-control-sm" dir="ltr"></td><td><input name="' . $sec . '_label[]" value="' . e($f['label']) . '" class="form-control form-control-sm" placeholder="عنوان (خالی = حذف)"></td><td style="width:220px">' . $srcSel($sec . '_source[]', $f['source']) . '</td></tr>'; } return $h; }; ?>
<nav class="small mb-2"><a href="<?= url('minutes/templates') ?>">قالب‌های صورتجلسه</a></nav>
<h1 class="h5 mb-3">ویرایش قالب صورتجلسه</h1>
<form method="post" action="<?= url('minutes/templates/' . $t['id']) ?>" enctype="multipart/form-data" class="small"><?= Csrf::field() ?>
<div class="card mb-3"><div class="card-body row g-2">
  <div class="col-md-4"><label class="form-label">نام قالب</label><input name="name" class="form-control form-control-sm" value="<?= e($t['name']) ?>"></div>
  <div class="col-md-5"><label class="form-label">عنوان صورتجلسه</label><input name="title" class="form-control form-control-sm" value="<?= e($d['title'] ?? '') ?>"></div>
  <div class="col-md-3"><label class="form-label">متن جای آرم (خالی = بدون آرم)</label><input name="logo_label" class="form-control form-control-sm" value="<?= e($d['logo_label'] ?? '') ?>"></div>
</div></div>
<div class="card mb-3"><div class="card-header">فیلدهای بالای فرم <span class="text-muted">(«منبع» مقدار را خودکار از اطلاعات نیروگاه/بازدید پر می‌کند؛ بازرس می‌تواند تغییر دهد)</span></div>
<table class="table table-sm mb-0"><thead><tr><th>ترتیب</th><th>عنوان</th><th>منبع مقدار</th></tr></thead><tbody class="dyn"><?= $fieldRows('header', $d['header'] ?? []) ?></tbody></table>
<div class="card-footer"><button type="button" class="btn btn-sm btn-outline-secondary add-row">+ ردیف</button></div></div>
<div class="card mb-3"><div class="card-header d-flex gap-2 align-items-center">ردیف‌های مشاهدات — عنوان بخش: <input name="rows_title" class="form-control form-control-sm w-auto flex-grow-1" value="<?= e($d['rows_title'] ?? '') ?>"></div>
<table class="table table-sm mb-0"><thead><tr><th>ترتیب</th><th>شرح کار</th><th>بند WBS مرتبط (اختیاری)</th></tr></thead><tbody class="dyn">
<?php foreach (array_merge($d['rows'] ?? [], [['label' => '', 'wbs' => '']]) as $i => $r): ?>
<tr><td style="width:70px"><input name="rows_order[]" value="<?= $i + 1 ?>" class="form-control form-control-sm" dir="ltr"></td><td><input name="rows_label[]" value="<?= e($r['label']) ?>" class="form-control form-control-sm" placeholder="شرح (خالی = حذف)"></td><td style="width:320px"><?= $wbsSel($r['wbs'] ?? '') ?></td></tr>
<?php endforeach; ?></tbody></table>
<div class="card-footer"><button type="button" class="btn btn-sm btn-outline-secondary add-row">+ ردیف</button></div></div>
<div class="card mb-3"><div class="card-header d-flex gap-2 align-items-center">مستندات پایین فرم — عنوان بخش: <input name="footer_title" class="form-control form-control-sm w-auto flex-grow-1" value="<?= e($d['footer_title'] ?? '') ?>"></div>
<table class="table table-sm mb-0"><tbody class="dyn"><?= $fieldRows('footer', $d['footer'] ?? []) ?></tbody></table>
<div class="card-footer"><button type="button" class="btn btn-sm btn-outline-secondary add-row">+ ردیف</button></div></div>
<div class="card mb-3"><div class="card-body row g-2">
  <div class="col-md-6"><label class="form-label">امضاکنندگان (هر خط یک نفر)</label><textarea name="signatures" rows="3" class="form-control form-control-sm"><?= e(implode("\n", $d['signatures'] ?? [])) ?></textarea></div>
  <div class="col-md-6"><label class="form-label">یا ورود قالب از فایل JSON (جایگزین همه موارد بالا)</label><input type="file" name="import" accept=".json" class="form-control form-control-sm">
    <label class="form-check mt-3"><input type="checkbox" name="activate" value="1" class="form-check-input" <?= $t['is_active'] ? 'checked' : '' ?>> پس از ذخیره، این قالب فعال شود</label></div>
</div></div>
<button class="btn btn-primary">ذخیره قالب</button>
</form>
<script>document.querySelectorAll('.add-row').forEach(function (b) { b.addEventListener('click', function () {
  var tb = b.closest('.card').querySelector('tbody.dyn'), last = tb.lastElementChild, n = last.cloneNode(true);
  n.querySelectorAll('input').forEach(function (i) { i.value = i.name.indexOf('_order') > 0 ? tb.children.length + 1 : ''; });
  n.querySelectorAll('select').forEach(function (s) { s.selectedIndex = 0; }); tb.appendChild(n); }); });</script>
