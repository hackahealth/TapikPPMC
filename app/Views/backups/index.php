<?php use App\Core\Csrf; use App\Core\Settings as S; use App\Services\BackupService as BS;
$dest = array_filter(explode(',', (string)S::get('backup_destinations')));
$in = fn($k, $ph = '', $type = 'text') => '<input type="' . $type . '" name="' . $k . '" value="' . ($type === 'password' ? '' : e(S::get($k))) . '" class="form-control form-control-sm" dir="ltr" placeholder="' . e($type === 'password' && S::get($k) ? '•••• (بدون تغییر)' : $ph) . '">';
$chk = fn($k, $l) => '<label class="form-check"><input type="checkbox" class="form-check-input" name="' . $k . '" value="1" ' . (S::get($k) === '1' ? 'checked' : '') . '> ' . $l . '</label>'; ?>
<div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4 mb-0">پشتیبان‌گیری روزانه بیرون از سایت</h1>
<form method="post" action="<?= url('backups/run') ?>"><?= Csrf::field() ?><button class="btn btn-sm btn-primary">تهیه پشتیبان همین حالا</button></form></div>
<div class="row g-3">
<div class="col-xl-5">
<form method="post" action="<?= url('backups') ?>" class="small"><?= Csrf::field() ?>
<div class="card mb-3"><div class="card-header">عمومی</div><div class="card-body">
  <?= $chk('backup_enabled', 'پشتیبان‌گیری خودکار روزانه فعال باشد') ?>
  <div class="row g-2 my-1"><div class="col-6"><label class="form-label">ساعت اجرا (۰ تا ۲۳)</label><?= $in('backup_hour', '2') ?></div>
  <div class="col-6"><label class="form-label">رمز فایل پشتیبان (AES-256)</label><?= $in('backup_password', 'حداقل ۱۲ کاراکتر', 'password') ?></div></div>
  <?php if (!$zipAes): ?><div class="text-danger">نسخه PHP/libzip هاست از رمزگذاری AES پشتیبانی نمی‌کند؛ فایل بدون رمز ساخته می‌شود.</div><?php endif; ?>
  <div class="row g-2 my-1"><div class="col-4"><label class="form-label">نگهداری روزانه</label><?= $in('backup_keep_daily', '30') ?></div><div class="col-4"><label class="form-label">نگهداری ماهانه</label><?= $in('backup_keep_monthly', '12') ?></div><div class="col-4"><label class="form-label">نسخه محلی</label><?= $in('backup_local_keep', '7') ?></div></div>
  <?= $chk('backup_files_full', 'هر روز همه فایل‌ها (در حالت عادی: پایگاه داده کامل + فایل‌های جدید؛ ماهانه همه فایل‌ها)') ?>
  <div class="mt-2">مقصدها: <?php foreach (BS::DESTS as $k => $l): ?><label class="form-check form-check-inline"><input type="checkbox" class="form-check-input" name="dest[]" value="<?= $k ?>" <?= in_array($k, $dest, true) ? 'checked' : '' ?>> <?= $l ?></label><?php endforeach; ?></div>
</div></div>
<div class="card mb-3"><div class="card-header">FTP / FTPS <?= $ftp ? '' : '<span class="text-danger">(افزونه ftp فعال نیست)</span>' ?></div><div class="card-body"><div class="row g-2">
  <div class="col-8"><?= $in('backup_ftp_host', 'ftp.example.com') ?></div><div class="col-4"><?= $in('backup_ftp_port', '21') ?></div>
  <div class="col-6"><?= $in('backup_ftp_user', 'username') ?></div><div class="col-6"><?= $in('backup_ftp_pass', 'password', 'password') ?></div>
  <div class="col-8"><?= $in('backup_ftp_dir', '/tapikppmc-backups') ?></div><div class="col-4"><?= $chk('backup_ftp_ssl', 'FTPS') ?></div></div></div></div>
<div class="card mb-3"><div class="card-header">SFTP <?= $ssh2 ? '' : '<span class="text-muted">(نیازمند افزونه ssh2 — روی این هاست نیست)</span>' ?></div><div class="card-body"><div class="row g-2">
  <div class="col-8"><?= $in('backup_sftp_host', 'backup.example.com') ?></div><div class="col-4"><?= $in('backup_sftp_port', '22') ?></div>
  <div class="col-6"><?= $in('backup_sftp_user', 'username') ?></div><div class="col-6"><?= $in('backup_sftp_pass', 'password', 'password') ?></div>
  <div class="col-12"><?= $in('backup_sftp_dir', '/home/user/tapikppmc-backups') ?></div></div></div></div>
<div class="card mb-3"><div class="card-header">Google Drive</div><div class="card-body">
  <div class="row g-2"><div class="col-12"><?= $in('backup_gdrive_client_id', 'OAuth Client ID') ?></div><div class="col-12"><?= $in('backup_gdrive_client_secret', 'Client Secret', 'password') ?></div>
  <div class="col-12"><?= $in('backup_gdrive_folder_id', 'شناسه پوشه (خالی = ساخت خودکار پوشه TapikPPMC Backups)') ?></div></div>
  <?= $chk('gdrive_via_worker', 'ارتباط با گوگل از طریق Worker (هاست ایرانی به گوگل دسترسی ندارد)') ?>
  <div class="form-text">در Google Cloud Console یک OAuth Client از نوع Web بسازید، Drive API را فعال کنید و آدرس بازگشت را <code dir="ltr"><?= e(BS::googleRedirectUri()) ?></code> بگذارید. سپس ذخیره و «اتصال» را بزنید.</div>
  <div class="mt-2">وضعیت: <?= S::get('backup_gdrive_refresh_token') ? '<span class="text-success">متصل</span>' : '<span class="text-muted">متصل نیست</span>' ?> · <a href="<?= url('backups/google') ?>">اتصال / اتصال مجدد حساب گوگل</a></div>
</div></div>
<button class="btn btn-primary">ذخیره تنظیمات</button>
</form></div>
<div class="col-xl-7"><div class="card"><div class="card-header">سوابق پشتیبان</div><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
<thead class="table-light"><tr><th>زمان</th><th>نوع</th><th>حجم</th><th>فایل‌ها</th><th>مقصد</th><th>وضعیت</th><th></th></tr></thead><tbody>
<?php foreach ($backups as $b): ?><tr><td class="text-nowrap"><?= jdatetime($b['created_at']) ?></td><td><?= ['daily' => 'روزانه', 'monthly' => 'ماهانه', 'manual' => 'دستی'][$b['kind']] ?></td>
<td class="text-nowrap"><?= num(round($b['size'] / 1048576, 1), 1) ?> MB</td><td><?= num($b['files_count']) ?></td><td dir="ltr"><?= e($b['destinations'] ?: 'local') ?></td>
<td><span class="badge bg-<?= ['ok' => 'success', 'partial' => 'warning text-dark', 'failed' => 'danger'][$b['status']] ?>"><?= ['ok' => 'موفق', 'partial' => 'ناقص', 'failed' => 'ناموفق'][$b['status']] ?></span>
<?php if ($b['message']): ?><div class="text-muted" style="white-space:pre-wrap"><?= e($b['message']) ?></div><?php endif; ?></td>
<td><?php if ($b['status'] !== 'failed' && is_file(BS::dir() . '/' . basename($b['file_name']))): ?><a href="<?= url('backups/' . $b['id'] . '/download') ?>">دریافت</a><?php endif; ?></td></tr><?php endforeach; ?>
<?php if (!$backups): ?><tr><td colspan="7" class="text-center text-muted py-4">هنوز پشتیبانی تهیه نشده است.</td></tr><?php endif; ?>
</tbody></table></div><div class="card-footer small text-muted">بازیابی: فایل zip را با رمز باز کنید، <code>database.sql</code> را در phpMyAdmin وارد کنید و پوشه <code>uploads</code> را در <code>storage/uploads</code> کپی کنید (ابتدا نسخه ماهانه، سپس نسخه‌های روزانه بعد از آن به ترتیب).</div></div></div>
</div>
