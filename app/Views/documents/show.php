<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\DocumentService as DS; use App\Services\ProgressService as PRS;
$canEdit = DS::canEdit($d) && !in_array($d['status'], ['submitted', 'approved', 'rejected', 'void'], true);
$kindLbl = ['native' => 'Native', 'pdf' => 'PDF', 'attachment' => 'پیوست'];
$fsize = fn($b) => $b > 1048576 ? num($b / 1048576, 1) . ' MB' : num(max(1, $b / 1024)) . ' KB'; ?>
<nav class="small mb-2"><a href="<?= url('projects/' . $d['project_id'] . '/documents') ?>">مدارک <?= e($d['project_code']) ?></a> / <?= e($d['title']) ?></nav>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div>
    <h1 class="h5 mb-1"><?= e($d['title']) ?></h1>
    <div class="small text-muted"><?php if ($d['mdl_code']): ?><span dir="ltr" class="fw-semibold"><?= e($d['mdl_code']) ?></span> · <?php endif; ?>
      <?= e($d['investor']) ?> · بند <span dir="ltr"><?= e($d['wbs_code']) ?></span> <?= e($wbs['title']) ?> · <?= e(DS::CATEGORIES[$d['category']]) ?></div>
  </div>
  <div class="text-end"><span class="badge fs-6 bg-<?= DS::STATUS_COLORS[$d['status']] ?>"><?= e(DS::STATUSES[$d['status']]) ?></span>
    <div class="small text-muted mt-1">پیشرفت تأییدشده: <?= $d['mdl_code'] ? num(PRS::designStep($d)) : num($d['approved_progress']) ?>٪<?= $d['mdl_code'] ? ' (قاعده MDL: ارسال ۳۰، کد B ۷۰، کد A ۱۰۰)' : '' ?></div></div>
</div>

<div class="row g-3">
<div class="col-xl-8">
<?php if ($canEdit): $rv = $draft; ?>
  <div class="card mb-3 border-primary"><div class="card-header bg-primary text-white">بارگذاری بازنگری <?= num($rv['rev_no'] ?? ($d['current_rev'] + ($d['status'] === 'draft' ? 0 : 1))) ?></div><div class="card-body">
    <?php if ($rv && $rv['files']): ?>
      <table class="table table-sm small"><thead><tr><th>نوع</th><th>فایل</th><th>حجم</th><th>SHA-256</th></tr></thead><tbody>
      <?php foreach ($rv['files'] as $f): ?><tr><td><?= $kindLbl[$f['kind']] ?></td><td><a href="<?= url('files/' . $f['id']) ?>"><?= e($f['original_name']) ?></a></td><td><?= $fsize($f['size']) ?></td><td><code dir="ltr" title="<?= e($f['sha256']) ?>"><?= substr($f['sha256'], 0, 16) ?>…</code></td></tr><?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" action="<?= url('documents/' . $d['id'] . '/upload') ?>" class="row g-2 align-items-end">
      <?= Csrf::field() ?>
      <div class="col-md-3"><label class="form-label">نوع فایل</label><select name="kind" class="form-select form-select-sm">
        <?php if ($d['category'] === 'design'): ?><option value="native">Native (dwg/docx/xlsx/…)</option><option value="pdf">PDF</option><?php else: ?><option value="pdf">PDF</option><?php endif; ?>
        <option value="attachment">پیوست</option></select></div>
      <div class="col-md-5"><label class="form-label">فایل‌ها</label><input type="file" name="files[]" multiple class="form-control form-control-sm"></div>
      <?php if (!$d['mdl_code']): ?><div class="col-md-2"><label class="form-label">پیشرفت ادعایی ٪</label><input name="claimed_progress" class="form-control form-control-sm" value="<?= e($rv['claimed_progress'] ?? '') ?>" inputmode="decimal"></div><?php endif; ?>
      <div class="col-md-2"><button class="btn btn-outline-primary btn-sm w-100">بارگذاری / ذخیره</button></div>
      <div class="col-12"><label class="form-label">توضیح متقاضی</label><textarea name="note" rows="2" class="form-control form-control-sm"><?= e($rv['note'] ?? '') ?></textarea></div>
    </form>
    <hr>
    <div id="submit">
      <form method="post" action="<?= url('documents/' . $d['id'] . '/submit') ?>" class="row g-2 align-items-end">
        <?= Csrf::field() ?>
        <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="cf" required>
          <label class="form-check-label small" for="cf">صحت و اصالت مدارک بارگذاری‌شده را تأیید می‌کنم و مسئولیت آن را می‌پذیرم. این ارسال با امضای الکترونیکی (کد پیامکی) و هش فایل‌ها ثبت و غیرقابل تغییر است.</label></div></div>
        <?php if ($otpEnabled): ?>
          <div class="col-md-4"><label class="form-label">کد تایید پیامکی</label><input name="otp" class="form-control form-control-sm" inputmode="numeric" autocomplete="one-time-code" <?= $otpSent ? 'autofocus' : '' ?>></div>
          <div class="col-md-8 d-flex gap-2"><button class="btn btn-success btn-sm">امضا و ارسال برای بررسی</button>
            <button class="btn btn-outline-secondary btn-sm" formaction="<?= url('documents/' . $d['id'] . '/otp') ?>" formnovalidate>ارسال کد به موبایل من</button></div>
        <?php else: ?>
          <div class="col-12"><button class="btn btn-success btn-sm">ارسال برای بررسی</button> <span class="small text-muted">(پنل پیامک فعال نیست؛ امضای پیامکی پس از فعال‌سازی اجباری می‌شود)</span></div>
        <?php endif; ?>
      </form>
    </div>
  </div></div>
<?php endif; ?>

<?php if ($pending && DS::canReview()): $items = DS::CHECKLISTS[$d['category']]; ?>
  <div class="card mb-3 border-warning" id="review"><div class="card-header bg-warning-subtle">بررسی بازنگری <?= num($pending['rev_no']) ?> — تک‌به‌تک</div><div class="card-body">
    <?php if ((int)$pending['submitted_by'] === Auth::id()): ?><div class="alert alert-warning small">این بازنگری را خودتان ارسال کرده‌اید؛ بررسی باید توسط کارشناس دیگری انجام شود.</div><?php else: ?>
    <p class="small text-muted">قبل از تعیین کد، همه فایل‌ها را باز کنید. هش هر فایل هنگام دانلود دوباره کنترل می‌شود.</p>
    <form method="post" action="<?= url('documents/' . $d['id'] . '/review') ?>">
      <?= Csrf::field() ?>
      <table class="table table-sm small align-middle"><thead><tr><th>بند بررسی</th><th class="text-center">بله</th><th class="text-center">خیر</th><th class="text-center">موضوعیت ندارد</th></tr></thead><tbody>
      <?php foreach ($items as $i => $t): ?><tr><td><?= e($t) ?></td>
        <?php foreach (['yes', 'no', 'na'] as $v): ?><td class="text-center"><input class="form-check-input" type="radio" name="check[<?= $i ?>]" value="<?= $v ?>" required></td><?php endforeach; ?></tr><?php endforeach; ?>
      </tbody></table>
      <div class="row g-2">
        <div class="col-md-6"><label class="form-label">کد بررسی</label><select name="code" class="form-select form-select-sm" required><option value="">انتخاب</option><?php foreach (DS::CODES as $k => $v): ?><option value="<?= $k ?>"><?= e($v) ?></option><?php endforeach; ?></select></div>
        <?php if (!$d['mdl_code']): ?><div class="col-md-3"><label class="form-label">پیشرفت تأییدشده بند ٪</label><input name="approved_progress" class="form-control form-control-sm" value="<?= e($pending['claimed_progress']) ?>" inputmode="decimal"><div class="form-text">ادعای متقاضی: <?= num($pending['claimed_progress']) ?>٪</div></div><?php endif; ?>
        <div class="col-12"><label class="form-label">توضیحات بررسی (برای کد B، C و D الزامی)</label><textarea name="note" rows="3" class="form-control form-control-sm"></textarea></div>
        <div class="col-12 d-flex flex-wrap gap-3 align-items-center">
          <div class="form-check"><input class="form-check-input" type="checkbox" name="override" value="1" id="ov"><label class="form-check-label small" for="ov">تأیید با وجود موارد «خیر» (دلیل در توضیحات)</label></div>
          <div class="form-check"><input class="form-check-input" type="checkbox" name="next" value="1" id="nx" checked><label class="form-check-label small" for="nx">پس از ثبت، مدرک بعدی صف</label></div>
          <button class="btn btn-warning btn-sm">ثبت نتیجه بررسی</button>
        </div>
      </div>
    </form>
    <?php endif; ?>
  </div></div>
<?php endif; ?>

<div class="card mb-3"><div class="card-header">بازنگری‌ها و سوابق</div>
<?php foreach ($revs as $r): if ($r['status'] === 'draft') continue; $checks = $r['checklist_json'] ? json_decode($r['checklist_json'], true) : []; ?>
  <div class="card-body border-bottom small">
    <div class="d-flex flex-wrap justify-content-between gap-2">
      <b>بازنگری <?= num($r['rev_no']) ?></b>
      <span>ارسال: <?= e($r['submitter']) ?> · <?= jdatetime($r['submitted_at']) ?> <?= $r['otp_id'] ? '<span class="badge bg-success">امضای پیامکی</span>' : '<span class="badge bg-secondary">بدون امضای پیامکی</span>' ?></span>
    </div>
    <?php if ($r['note']): ?><div class="text-muted mt-1">توضیح متقاضی: <?= e($r['note']) ?></div><?php endif; ?>
    <?php if (!$d['mdl_code'] && $r['claimed_progress'] !== null): ?><div>پیشرفت ادعایی: <?= num($r['claimed_progress']) ?>٪</div><?php endif; ?>
    <table class="table table-sm mt-2 mb-2"><tbody>
    <?php foreach ($r['files'] as $f): ?><tr><td style="width:70px"><?= $kindLbl[$f['kind']] ?></td><td><a href="<?= url('files/' . $f['id']) ?>"><?= e($f['original_name']) ?></a> <?php if (str_ends_with(strtolower($f['original_name']), '.pdf')): ?><a class="ms-1" target="_blank" href="<?= url('files/' . $f['id'] . '?inline=1') ?>">نمایش</a><?php endif; ?></td><td><?= $fsize($f['size']) ?></td><td><code dir="ltr"><?= e($f['sha256']) ?></code></td></tr><?php endforeach; ?>
    </tbody></table>
    <div class="text-muted">امضای ارسال: <code dir="ltr"><?= e($r['signature_hash']) ?></code></div>
    <?php if ($r['status'] === 'reviewed'): ?>
      <div class="mt-2 p-2 rounded bg-light"><b>نتیجه بررسی: <?= e(DS::CODES[$r['review_code']]) ?></b> — <?= e($r['reviewer']) ?> · <?= jdatetime($r['reviewed_at']) ?>
        <?php if ($r['approved_progress'] !== null): ?> · پیشرفت تأییدشده: <?= num($r['approved_progress']) ?>٪<?php endif; ?>
        <?php if ($r['review_note']): ?><div style="white-space:pre-line"><?= e($r['review_note']) ?></div><?php endif; ?>
        <?php if ($checks): ?><ul class="mb-0 mt-1"><?php foreach ($checks as $c): ?><li><?= e($c['item']) ?>: <?= ['yes' => '✅ بله', 'no' => '❌ خیر', 'na' => '— موضوعیت ندارد'][$c['result']] ?></li><?php endforeach; ?></ul><?php endif; ?>
      </div>
    <?php else: ?><div class="mt-1"><span class="badge bg-warning text-dark">در انتظار بررسی</span></div><?php endif; ?>
  </div>
<?php endforeach; ?>
<?php if (!array_filter($revs, fn($r) => $r['status'] !== 'draft')): ?><div class="card-body text-muted small">هنوز بازنگری ارسال نشده است.</div><?php endif; ?>
</div>
</div>

<div class="col-xl-4">
  <div class="card mb-3" id="comments"><div class="card-header">گفتگو و نظرات</div>
    <div class="card-body small" style="max-height:480px;overflow:auto">
      <?php foreach ($comments as $c): ?><div class="mb-2 p-2 rounded <?= in_array($c['role'], ['admin', 'controller'], true) ? 'bg-primary-subtle' : 'bg-light' ?>"><b><?= e($c['full_name']) ?></b> <span class="text-muted"><?= jdatetime($c['created_at']) ?></span><div style="white-space:pre-line"><?= e($c['body']) ?></div></div><?php endforeach; ?>
      <?php if (!$comments): ?><div class="text-muted">—</div><?php endif; ?>
    </div>
    <div class="card-footer"><form method="post" action="<?= url('documents/' . $d['id'] . '/comment') ?>"><?= Csrf::field() ?>
      <textarea name="body" rows="2" class="form-control form-control-sm mb-2" required></textarea><button class="btn btn-sm btn-outline-primary">ارسال نظر</button></form></div>
  </div>
  <?php if (Auth::is('admin', 'controller') && $d['status'] !== 'void'): ?>
  <div class="card"><div class="card-body"><form method="post" action="<?= url('documents/' . $d['id'] . '/void') ?>" class="d-flex gap-2"><?= Csrf::field() ?>
    <input name="reason" class="form-control form-control-sm" placeholder="دلیل ابطال مدرک"><button class="btn btn-sm btn-outline-danger text-nowrap">ابطال</button></form></div></div>
  <?php endif; ?>
</div>
</div>
