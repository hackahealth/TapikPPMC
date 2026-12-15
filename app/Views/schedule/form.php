<?php use App\Core\Csrf; use App\Core\Jalali; use App\Controllers\ScheduleController as SC;
$jv = fn($d) => $d ? Jalali::format($d) : ''; ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'schedule']) ?>
<h2 class="h5 mb-3">ثبت <?= e(SC::KINDS[$kind]) ?></h2>
<div class="card mb-3"><div class="card-body">
  <form method="post" enctype="multipart/form-data" action="<?= url('projects/' . $p['id'] . '/schedule/import') ?>" class="row g-2 align-items-end">
    <?= Csrf::field() ?><input type="hidden" name="kind" value="<?= $kind ?>">
    <div class="col-md-6"><label class="form-label">ورود از فایل: MS Project (XML)، Primavera (XER یا XML) یا اکسل</label><input type="file" name="file" accept=".xml,.xer,.xlsx,.csv,.mpp" class="form-control form-control-sm" required></div>
    <div class="col-md-3"><button class="btn btn-outline-primary btn-sm w-100">خواندن و تطبیق با WBS</button></div>
    <div class="col-md-3 small"><a href="<?= url('projects/' . $p['id'] . '/msp-template') ?>">دریافت MSP مبنا (XML)</a> · <a href="<?= url('projects/' . $p['id'] . '/schedule/template') ?>">قالب اکسل</a></div>
    <div class="col-12 form-text">فایل mpp: در MS Project از File → Save As گزینه XML را انتخاب کنید. در Primavera: Export → XER. فعالیت‌ها با کد بند WBS (مثلاً 3.2.3) در نام، کد فعالیت یا ستون WBS تطبیق داده می‌شوند.</div>
  </form>
  <?php if ($importInfo): ?><div class="alert alert-info small mt-2 mb-0">از فایل واردشده <?= num($importInfo['matched']) ?> فعالیت از <?= num($importInfo['total']) ?> تطبیق داده شد. فایل اصلی با هش <code dir="ltr"><?= e(substr($importInfo['file']['sha256'], 0, 16)) ?></code> پیوست برنامه می‌شود.</div><?php endif; ?>
</div></div>
<form method="post" action="<?= url('projects/' . $p['id'] . '/schedule') ?>">
<?= Csrf::field() ?><input type="hidden" name="kind" value="<?= $kind ?>">
<div class="card mb-3"><div class="card-header">تاریخ شروع و پایان هر بند (شمسی)</div><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
<thead class="table-light"><tr><th>کد</th><th>شرح</th><th class="text-end">وزن ٪</th><th style="width:150px">شروع</th><th style="width:150px">پایان</th></tr></thead><tbody>
<?php foreach ($items as $w): ?>
  <?php if (!$w['is_leaf']): ?><tr class="table-group fw-semibold"><td dir="ltr" class="text-end"><?= e($w['code']) ?></td><td colspan="4"><?= e($w['title']) ?></td></tr><?php continue; endif; ?>
  <tr class="<?= isset($errors[$w['code']]) ? 'table-danger' : '' ?>"><td dir="ltr" class="text-end"><?= e($w['code']) ?></td><td><?= e($w['title']) ?><?= isset($errors[$w['code']]) ? '<div class="text-danger">' . e($errors[$w['code']]) . '</div>' : '' ?></td>
    <td class="text-end"><?= num($w['pweight'] ?? $w['weight'], 2) ?></td>
    <td><input name="s[<?= e($w['code']) ?>]" class="form-control form-control-sm" value="<?= e($jv($prefill[$w['code']][0] ?? null)) ?>" placeholder="۱۴۰۵/۰۱/۰۱"></td>
    <td><input name="f[<?= e($w['code']) ?>]" class="form-control form-control-sm" value="<?= e($jv($prefill[$w['code']][1] ?? null)) ?>" placeholder="۱۴۰۵/۰۳/۳۱"></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>
<div class="mb-3"><label class="form-label">توضیحات <?= $kind === 'recovery' ? '(علت تاخیر و اقدامات جبرانی)' : '' ?></label><textarea name="note" rows="3" class="form-control"></textarea></div>
<button class="btn btn-primary mb-4">ذخیره پیش‌نویس</button>
</form>
