<?php use App\Core\Csrf; use App\Services\ProgressReportService as PR;
$p = ['id' => $r['project_id'], 'name' => $r['name'], 'code' => $r['code']];
$mode = $canEdit ? 'edit' : ($canReview ? 'review' : 'view');
$jd = fn($d) => $d ? jdate($d) : '';
$fileLink = function (array $f) use ($canEdit) {
  $h = '<div class="text-nowrap"><a href="' . url('progress-files/' . $f['id']) . '" target="_blank">' . e(mb_strimwidth($f['original_name'], 0, 34, '…')) . '</a> <span class="text-muted">(' . num(round($f['size'] / 1024)) . 'KB)</span>';
  if ($canEdit) $h .= ' <button form="del' . $f['id'] . '" class="btn btn-link btn-sm text-danger p-0" title="حذف">✕</button>';
  return $h . '</div>'; }; ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'progress']) ?>
<div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
  <div><h2 class="h5 mb-1">گزارش پیشرفت شماره <?= fa_digits($r['report_no']) ?></h2>
  <div class="small text-muted">منبع: <?= $r['source'] === 'msp' ? 'فایل MSP مبنا' : 'فرم آنلاین' ?>
    <?php if ($r['submitted_at']): ?> · تأیید و ارسال: <?= e($r['submitter']) ?> در <?= jdatetime($r['submitted_at']) ?><?= $r['otp_id'] ? ' (امضای پیامکی)' : '' ?> · شناسه امضا <code dir="ltr"><?= e(substr((string)$r['signature_hash'], 0, 16)) ?></code><?php endif; ?>
    <?php if ($r['reviewed_at']): ?> · بررسی: <?= e($r['reviewer']) ?> در <?= jdatetime($r['reviewed_at']) ?><?php endif; ?></div></div>
  <span class="badge fs-6 align-self-start bg-<?= PR::STATUS_COLORS[$r['status']] ?>"><?= e(PR::STATUSES[$r['status']]) ?></span>
</div>
<?php if ($r['review_note']): ?><div class="alert alert-<?= $r['status'] === 'returned' ? 'danger' : 'info' ?> small">نظر مشاور: <?= nl2br(e($r['review_note'])) ?></div><?php endif; ?>
<?php if ($r['status'] === 'returned'): ?><div class="alert alert-warning small">این گزارش قفل است. برای اصلاح از صفحه گزارش‌ها «گزارش پیشرفت جدید» بسازید؛ مقادیر و اسناد همین گزارش به آن منتقل می‌شود.</div><?php endif; ?>

<?php if ($canEdit): ?>
<div class="card mb-3"><div class="card-body small">
  <form method="post" action="<?= url('progress/' . $r['id'] . '/msp') ?>" enctype="multipart/form-data" class="row g-2 align-items-end"><?= Csrf::field() ?>
    <div class="col-md-6"><label class="form-label">پر کردن از فایل MS Project (XML ذخیره‌شده از <a href="<?= url('projects/' . $r['project_id'] . '/msp-template') ?>">MSP مبنا</a>)</label>
      <input type="file" name="msp" accept=".xml" class="form-control form-control-sm" required></div>
    <div class="col-md-2"><button class="btn btn-sm btn-outline-primary w-100">بارگذاری MSP</button></div>
    <div class="col-md-4 text-muted">ساختار، وزن‌ها (Number1) و اسناد مثبته (Text1) نباید تغییر کند؛ ستون «% Complete» و تاریخ‌های واقعی خوانده می‌شود.</div>
  </form>
</div></div>
<?php foreach ($files as $list) foreach ($list as $f): ?><form id="del<?= $f['id'] ?>" method="post" action="<?= url('progress/' . $r['id'] . '/files/' . $f['id'] . '/delete') ?>" onsubmit="return confirm('فایل حذف شود؟')"><?= Csrf::field() ?></form><?php endforeach; ?>
<?php endif; ?>

<?php if ($mode !== 'view'): ?><form method="post" action="<?= url('progress/' . $r['id'] . ($mode === 'edit' ? '/save' : '/review')) ?>" enctype="multipart/form-data" id="<?= $mode ?>"><?= Csrf::field() ?><?php endif; ?>
<?php if ($mode === 'edit'): ?><div class="row g-2 mb-2 small"><div class="col-md-3"><label class="form-label">تاریخ گزارش</label><input name="report_date" class="form-control form-control-sm" value="<?= e($jd($r['report_date'])) ?>" placeholder="۱۴۰۵/۰۹/۲۴"></div></div><?php endif; ?>
<div class="card mb-3"><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
<thead class="table-light"><tr><th>کد</th><th>شرح / اسناد مثبته لازم</th><th class="text-end">وزن٪</th><th class="text-end">تأییدشده قبلی</th><th style="width:90px">پیشرفت ادعا٪</th>
<th style="width:110px">شروع واقعی</th><th style="width:110px">پایان واقعی</th><th>توضیح</th><th style="min-width:200px">اسناد مثبته</th>
<?php if ($mode === 'review' || $r['status'] === 'reviewed'): ?><th style="width:90px">تأیید مشاور٪</th><th>نظر</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($items as $it): $c = $it['wbs_code']; $fl = $files[$c] ?? []; ?>
<tr><td dir="ltr" class="text-end"><?= e($c) ?></td>
<td><?= e($it['title']) ?><?php if ($it['evidence_hint']): ?><div class="text-muted" style="font-size:.75rem">📎 <?= e($it['evidence_hint']) ?></div><?php endif; ?></td>
<td class="text-end"><?= num($it['weight'], 2) ?></td><td class="text-end"><?= num($it['prev_progress'], 1) ?></td>
<?php if ($mode === 'edit'): ?>
<td><input name="p[<?= e($c) ?>]" value="<?= e($it['claimed_progress'] === null ? '' : rtrim(rtrim((string)$it['claimed_progress'], '0'), '.')) ?>" class="form-control form-control-sm" inputmode="decimal"></td>
<td><input name="s[<?= e($c) ?>]" value="<?= e($jd($it['actual_start'])) ?>" class="form-control form-control-sm" placeholder="۱۴۰۵/۰۱/۰۱"></td>
<td><input name="f[<?= e($c) ?>]" value="<?= e($jd($it['actual_finish'])) ?>" class="form-control form-control-sm"></td>
<td><input name="n[<?= e($c) ?>]" value="<?= e($it['note']) ?>" class="form-control form-control-sm"></td>
<td><?php foreach ($fl as $f) echo $fileLink($f); ?><input type="file" name="ev[<?= e($c) ?>][]" multiple class="form-control form-control-sm mt-1" accept="image/*,video/*,.pdf,.doc,.docx,.xls,.xlsx,.zip,.rar,.dwg,.dxf,.mpp,.xml,.jpg,.jpeg,.png,.tif"></td>
<?php else: ?>
<td class="text-end fw-bold"><?= $it['claimed_progress'] === null ? '—' : num($it['claimed_progress'], 1) ?></td><td><?= $jd($it['actual_start']) ?></td><td><?= $jd($it['actual_finish']) ?></td><td><?= e($it['note']) ?></td>
<td><?php foreach ($fl as $f) echo $fileLink($f); ?></td>
<?php if ($mode === 'review'): ?>
<td><input name="a[<?= e($c) ?>]" value="<?= e($it['claimed_progress'] === null ? '' : rtrim(rtrim((string)$it['claimed_progress'], '0'), '.')) ?>" class="form-control form-control-sm" inputmode="decimal"></td>
<td><input name="rn[<?= e($c) ?>]" class="form-control form-control-sm"></td>
<?php elseif ($r['status'] === 'reviewed'): ?><td class="text-end fw-bold text-success"><?= $it['approved_progress'] === null ? '—' : num($it['approved_progress'], 1) ?></td><td><?= e($it['review_note']) ?></td><?php endif; ?>
<?php endif; ?></tr>
<?php endforeach; ?>
</tbody></table></div></div>
<div class="card mb-3"><div class="card-body small">
  <div class="mb-2"><b>اسناد عمومی گزارش:</b> <?php foreach ($files[''] ?? [] as $f) echo $fileLink($f); ?><?= empty($files['']) ? '<span class="text-muted">—</span>' : '' ?></div>
  <?php if ($mode === 'edit'): ?>
    <input type="file" name="ev_general[]" multiple class="form-control form-control-sm mb-2">
    <textarea name="note" rows="2" class="form-control form-control-sm mb-2" placeholder="توضیحات کلی گزارش"><?= e($r['note']) ?></textarea>
    <button class="btn btn-primary btn-sm">ذخیره پیش‌نویس و بارگذاری فایل‌ها</button>
  <?php elseif ($r['note']): ?><div style="white-space:pre-line"><?= e($r['note']) ?></div><?php endif; ?>
  <?php if ($mode === 'review'): ?>
    <textarea name="review_note" rows="2" class="form-control form-control-sm mb-2" placeholder="نظر کلی مشاور (برای برگشت الزامی)"></textarea>
    <div class="d-flex gap-2"><button name="decision" value="accept" class="btn btn-success btn-sm">ثبت بررسی و تأیید درصدها</button>
    <button name="decision" value="return" class="btn btn-outline-danger btn-sm">برگشت برای اصلاح</button></div>
  <?php endif; ?>
</div></div>
<?php if ($mode !== 'view'): ?></form><?php endif; ?>

<?php if ($canEdit): ?>
<div class="card mb-3 border-success" id="submit"><div class="card-header">تأیید نهایی و ارسال برای مشاور</div><div class="card-body small">
  <?php if ($problems): ?><div class="alert alert-warning py-2"><strong>ارسال گزارش به دلیل موارد زیر فعال نیست:</strong><br><?= implode('<br>', array_map('e', $problems)) ?></div><?php endif; ?>
  <?php if (\App\Core\Auth::is('admin')): ?><div class="alert alert-info py-2">برای تصمیم مدیریتی مستقل و بدون پیوست، از <a href="<?= url('projects/'.$r['project_id'].'#admin-progress') ?>">ثبت مستقیم پیشرفت در شناسنامه پروژه</a> استفاده کنید. این فرم مخصوص گردش گزارش و مستندات است.</div><?php endif; ?>
  <p class="text-muted">ابتدا تغییرات را ذخیره کنید. پس از ارسال، گزارش و اسناد قفل می‌شود و دیگر قابل ویرایش یا حذف نیست.</p>
  <?php if ($otpEnabled): ?><form method="post" action="<?= url('progress/' . $r['id'] . '/otp') ?>" class="mb-2"><?= Csrf::field() ?><button class="btn btn-sm btn-outline-secondary">ارسال کد تأیید پیامکی</button></form><?php endif; ?>
  <form method="post" action="<?= url('progress/' . $r['id'] . '/submit') ?>" onsubmit="return confirm('پس از ارسال، گزارش قابل ویرایش نیست. ادامه می‌دهید؟')"><?= Csrf::field() ?>
    <label class="form-check mb-2"><input type="checkbox" name="confirm" value="1" class="form-check-input" required> صحت درصدهای پیشرفت و اسناد بارگذاری‌شده را تأیید می‌کنم.</label>
    <?php if ($otpEnabled): ?><input name="otp" class="form-control form-control-sm mb-2" style="max-width:200px" placeholder="کد پیامکی" inputmode="numeric" required><?php endif; ?>
    <button class="btn btn-success" <?= $problems ? 'disabled' : '' ?>>تأیید و ارسال</button>
  </form>
</div></div>
<?php endif; ?>
