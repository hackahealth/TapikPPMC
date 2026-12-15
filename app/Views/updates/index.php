<?php use App\Core\Csrf; use App\Core\Settings as S; ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <h1 class="h4 mb-0">بروزرسانی سامانه <small class="text-muted fs-6">نسخه فعلی <?= fa_digits(APP_VERSION) ?></small></h1>
  <form method="post" action="<?= url('updates/check') ?>"><?= Csrf::field() ?><button class="btn btn-sm btn-outline-primary">بررسی نسخه جدید</button></form>
</div>
<p class="small text-muted">آخرین بررسی: <?= S::get('update_checked_at') ? jdatetime(S::get('update_checked_at')) : '—' ?>
  <?php if (S::get('update_check_error')): ?><span class="text-danger">· خطا: <?= e(S::get('update_check_error')) ?></span><?php endif; ?></p>

<?php if ($latest): ?>
<div class="card border-warning mb-3"><div class="card-header bg-warning-subtle fw-bold">نسخه <?= fa_digits($latest['version']) ?> منتشر شده — <?= e($latest['name']) ?>
  <span class="small fw-normal text-muted"><?= $latest['published_at'] ? jdatetime(gmdate('Y-m-d H:i:s', strtotime($latest['published_at']))) : '' ?></span></div>
  <div class="card-body">
    <h2 class="h6">یادداشت انتشار</h2>
    <pre class="bg-light p-2 small" style="white-space:pre-wrap;max-height:22rem;overflow:auto"><?= e($latest['notes'] ?: '—') ?></pre>
    <?php if ($latest['html_url']): ?><a href="<?= e($latest['html_url']) ?>" target="_blank" rel="noopener" class="small">مشاهده در گیت‌هاب</a><?php endif; ?>
    <?php if (empty($latest['sha_url'])): ?><div class="alert alert-warning small mt-2">برای این انتشار فایل هش SHA-256 منتشر نشده؛ صحت بسته فقط از روی ساختار آن کنترل می‌شود.</div><?php endif; ?>
    <hr>
    <form method="post" action="<?= url('updates/apply') ?>" class="small" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='در حال نصب… صفحه را نبندید'"><?= Csrf::field() ?>
      <input type="hidden" name="version" value="<?= e($latest['version']) ?>">
      <p>مراحل: دریافت بسته از گیت‌هاب ← کنترل هش ← پشتیبان کامل پایگاه داده و فایل‌ها ← پشتیبان کد فعلی ← جایگزینی فایل‌های برنامه
        (config، storage و فایل‌های بارگذاری‌شده دست نمی‌خورند) ← مهاجرت پایگاه داده در اولین بارگذاری بعدی.</p>
      <label class="form-check mb-2"><input type="checkbox" class="form-check-input" name="confirm_backup" value="1" required> یادداشت انتشار را خواندم و نصب این نسخه را تأیید می‌کنم.</label>
      <div class="row g-2 align-items-end"><div class="col-auto"><label class="form-label">برای تأیید، شماره نسخه را تایپ کنید</label>
        <input name="confirm_version" class="form-control form-control-sm" dir="ltr" placeholder="<?= e($latest['version']) ?>" required></div>
        <div class="col-auto"><button class="btn btn-warning">نصب نسخه <?= fa_digits($latest['version']) ?></button></div></div>
    </form>
  </div></div>
<?php else: ?>
<div class="alert alert-success">نسخه جدیدتری یافت نشد.</div>
<?php endif; ?>

<div class="row g-3">
<div class="col-lg-6"><div class="card"><div class="card-header">تنظیمات</div><div class="card-body small">
<form method="post" action="<?= url('updates/settings') ?>"><?= Csrf::field() ?>
  <label class="form-label">مخزن گیت‌هاب (owner/repo)</label>
  <input name="update_repo" class="form-control form-control-sm mb-2" dir="ltr" value="<?= e($repo) ?>">
  <label class="form-check"><input type="checkbox" class="form-check-input" name="update_auto_check" value="1" <?= S::get('update_auto_check', '1') === '1' ? 'checked' : '' ?>> بررسی خودکار روزانه (فقط اطلاع‌رسانی؛ نصب همیشه با تأیید مدیر)</label>
  <label class="form-check"><input type="checkbox" class="form-check-input" name="update_via_worker" value="1" <?= S::get('update_via_worker') === '1' ? 'checked' : '' ?>> ارتباط با گیت‌هاب از طریق Cloudflare Worker</label>
  <button class="btn btn-sm btn-primary mt-2">ذخیره</button>
</form></div></div></div>
<div class="col-lg-6"><div class="card"><div class="card-header">آخرین بروزرسانی و بازگردانی</div><div class="card-body small">
  <?php if ($last): ?><p>از <?= fa_digits($last['from']) ?> به <?= fa_digits($last['to']) ?> در <?= jdatetime($last['at']) ?> · پشتیبان: <span dir="ltr"><?= e($last['backup']) ?></span></p><?php endif; ?>
  <?php if ($backups): ?>
  <form method="post" action="<?= url('updates/rollback') ?>" onsubmit="return confirm('کد برنامه به این نسخه بازگردانده شود؟')"><?= Csrf::field() ?>
    <div class="input-group input-group-sm"><select name="file" class="form-select" dir="ltr">
      <?php foreach ($backups as $b): ?><option value="<?= e($b['name']) ?>"><?= e($b['name']) ?> (<?= num(round($b['size'] / 1048576, 1), 1) ?> MB)</option><?php endforeach; ?>
    </select><button class="btn btn-outline-danger">بازگردانی کد</button></div>
    <div class="form-text">فقط فایل‌های برنامه برمی‌گردند. برای بازگشت پایگاه داده از صفحه پشتیبان‌گیری استفاده کنید.</div>
  </form>
  <?php else: ?><p class="text-muted mb-0">پشتیبان کدی وجود ندارد.</p><?php endif; ?>
</div></div></div>
</div>
