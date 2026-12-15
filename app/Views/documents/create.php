<?php use App\Core\Csrf; use App\Services\DocumentService as DS; use App\Controllers\WbsController; ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'documents']) ?>
<div class="card" style="max-width:760px"><div class="card-header">ثبت مدرک جدید</div><div class="card-body">
<form method="post" action="<?= url('projects/' . $p['id'] . '/documents') ?>">
  <?= Csrf::field() ?>
  <div class="mb-2"><label class="form-label">بند WBS</label><select name="wbs_code" id="wbs" class="form-select" required>
    <option value="">انتخاب کنید</option>
    <?php foreach ($leaves as $l): ?><option value="<?= e($l['code']) ?>" data-ev="<?= e($l['evidence_type']) ?>" <?= query('wbs') === $l['code'] ? 'selected' : '' ?>><?= e($l['code'] . ' — ' . $l['title']) ?> (<?= e(WbsController::EVIDENCE[$l['evidence_type']] ?? '') ?>)</option><?php endforeach; ?>
  </select></div>
  <div class="mb-2"><label class="form-label">نوع مستند</label><select name="category" id="cat" class="form-select" required>
    <?php foreach (DS::CATEGORIES as $k => $v): ?><option value="<?= $k ?>"><?= e($v) ?></option><?php endforeach; ?></select></div>
  <div class="row g-2 mb-2" id="designBox">
    <div class="col-md-6"><label class="form-label">رشته</label><select name="discipline" class="form-select"><?php foreach (DS::DISCIPLINES as $k => $v): ?><option value="<?= $k ?>"><?= $k ?> — <?= e($v) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-6"><label class="form-label">نوع مدرک</label><select name="doc_type" class="form-select"><?php foreach (DS::DOC_TYPES as $k => $v): ?><option value="<?= $k ?>"><?= $k ?> — <?= e($v) ?></option><?php endforeach; ?></select></div>
    <div class="col-12 form-text">کد مدرک به شکل <span dir="ltr"><?= e($p['code']) ?>-EL-DWG-001</span> خودکار ساخته می‌شود. برای مدارک مهندسی، فایل Native و PDF هر دو الزامی است.</div>
  </div>
  <div class="mb-3"><label class="form-label">عنوان مدرک</label><input name="title" class="form-control" required maxlength="250" placeholder="مثلاً: پروانه احداث، قرارداد خرید پنل، صورت‌وضعیت نصب سازه"></div>
  <button class="btn btn-primary">ثبت و رفتن به بارگذاری فایل</button>
</form>
</div></div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const w = document.getElementById('wbs'), c = document.getElementById('cat'), b = document.getElementById('designBox');
  const sync = () => b.style.display = c.value === 'design' ? '' : 'none';
  w.addEventListener('change', () => { const ev = w.selectedOptions[0]?.dataset.ev; if (ev) c.value = ev; sync(); });
  c.addEventListener('change', sync); sync();
});
</script>
