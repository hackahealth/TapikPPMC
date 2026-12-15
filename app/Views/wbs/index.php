<?php use App\Controllers\WbsController; use App\Core\Auth; use App\Core\Csrf; ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0">ساختار شکست کار (WBS) قرارداد</h1>
  <span class="badge <?= abs($leafSum - 100) < 0.001 ? 'bg-success' : 'bg-danger' ?> fs-6">جمع وزن بندهای پایه: <?= num($leafSum, 2) ?>٪</span>
</div>
<div class="card mb-3"><div class="card-body small d-flex flex-wrap gap-3 align-items-center">
  <a href="<?= url('wbs/msp-base') ?>" class="btn btn-sm btn-outline-primary">دریافت فایل MSP مبنا (XML)</a>
  <span class="text-muted">متقاضیان برنامه و پیشرفت را فقط بر اساس همین فایل (بدون تغییر ساختار، وزن Number1 و اسناد مثبته Text1) بارگذاری می‌کنند.<?= App\Services\MspBase::isCustom() ? ' (فایل مبنای اختصاصی این سامانه)' : '' ?></span>
  <?php if (Auth::is('admin')): ?><form method="post" action="<?= url('wbs/msp-base') ?>" enctype="multipart/form-data" class="d-flex gap-1 ms-auto"><?= Csrf::field() ?>
    <input type="file" name="base" accept=".xml" class="form-control form-control-sm" required><button class="btn btn-sm btn-outline-danger text-nowrap" onclick="return confirm('فایل MSP مبنا جایگزین شود؟')">جایگزینی مبنا</button></form><?php endif; ?>
</div></div>
<div class="card"><div class="table-responsive"><table class="table table-sm mb-0 align-middle">
  <thead class="table-light"><tr><th style="width:90px">کد</th><th>شرح فعالیت</th><th>نوع مستند اثبات پیشرفت</th><th>اسناد مثبته (Text1)</th><th class="text-end" style="width:110px">وزن ٪</th></tr></thead>
  <tbody>
  <?php foreach ($items as $w): ?>
    <tr class="<?= $w['level'] == 1 ? 'table-primary fw-bold' : ($w['is_leaf'] ? '' : 'table-group fw-semibold') ?>">
      <td dir="ltr" class="text-end"><?= e($w['code']) ?></td>
      <td style="padding-right:<?= ($w['level'] - 1) * 1.4 + .5 ?>rem"><?= e($w['title']) ?></td>
      <td class="small"><?= $w['evidence_type'] ? e(WbsController::EVIDENCE[$w['evidence_type']]) : '' ?></td>
      <td class="small text-muted"><?= e($w['evidence_hint'] ?? '') ?></td>
      <td class="text-end"><?= num($w['weight'], 2) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>
<p class="small text-muted mt-2">برنامه زمان‌بندی پایه هر نیروگاه توسط متقاضی بر اساس همین WBS تهیه و پس از تأیید مشاور مبنای محاسبه انحراف قرار می‌گیرد.</p>
