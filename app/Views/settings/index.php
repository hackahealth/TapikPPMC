<?php use App\Core\Csrf; use App\Core\Settings; use App\Sms\SmsManager; ?>
<h1 class="h4 mb-3">تنظیمات سامانه</h1>
<form method="post" action="<?= url('settings') ?>" autocomplete="off">
<?= Csrf::field() ?>
<div class="row g-3">
  <div class="col-lg-6">
    <div class="card mb-3"><div class="card-header">عمومی</div><div class="card-body"><div class="row g-2">
      <div class="col-12"><label class="form-label">نام سامانه</label><input name="site_name" class="form-control form-control-sm" value="<?= e(Settings::get('site_name')) ?>"></div>
      <div class="col-md-6"><label class="form-label">نام مشاور (ما)</label><input name="org_name" class="form-control form-control-sm" value="<?= e(Settings::get('org_name')) ?>"></div>
      <div class="col-md-6"><label class="form-label">نام کارفرما</label><input name="employer_name" class="form-control form-control-sm" value="<?= e(Settings::get('employer_name')) ?>"></div>
      <div class="col-md-8"><label class="form-label">آدرس کاشی نقشه (Tile URL)</label><input name="map_tile_url" dir="ltr" class="form-control form-control-sm" value="<?= e(Settings::get('map_tile_url')) ?>" placeholder="https://tile.openstreetmap.org/{z}/{x}/{y}.png">
        <div class="form-text">اگر نقشه OSM روی هاست/شبکه ایران کند است، آدرس سرویس نقشه دیگری را وارد کنید.</div></div>
      <div class="col-md-4"><label class="form-label">مرکز پیش‌فرض نقشه</label><input name="map_center" dir="ltr" class="form-control form-control-sm" value="<?= e(Settings::get('map_center')) ?>" placeholder="31.9,54.35"></div>
    </div></div></div>
  </div>
  <div class="col-lg-6" id="sms">
    <div class="card mb-3"><div class="card-header">پنل پیامک</div><div class="card-body">
      <?php if (in_array('smsir', [Settings::get('sms_driver'), Settings::get('sms_backup_driver')], true)): ?>
      <div class="d-flex align-items-center flex-wrap gap-2 bg-light rounded p-2 mb-3">
        <span>اعتبار باقی‌مانده SMS.ir</span>
        <strong id="smsCredit" role="status" aria-live="polite">در حال استعلام…</strong>
        <button type="button" class="btn btn-sm btn-outline-primary ms-auto" id="refreshSmsCredit"
                data-url="<?= e(url('settings/sms-credit')) ?>">به‌روزرسانی</button>
      </div>
      <script>
      (() => {
        const button = document.getElementById('refreshSmsCredit');
        const output = document.getElementById('smsCredit');
        async function refresh() {
          button.disabled = true;
          output.textContent = 'در حال استعلام…';
          try {
            const response = await fetch(button.dataset.url, {cache: 'no-store', redirect: 'error'});
            const data = await response.json();
            if (!response.ok || !data.ok || !Number.isFinite(data.credit)) throw new Error();
            output.textContent = data.credit.toLocaleString('fa-IR', {maximumFractionDigits: 10}) + ' واحد';
          } catch {
            output.textContent = 'استعلام ناموفق بود. دوباره تلاش کنید.';
          } finally {
            button.disabled = false;
          }
        }
        button.addEventListener('click', refresh);
        refresh();
      })();
      </script>
      <?php endif; ?>
      <div class="row g-2 mb-3">
        <div class="col-md-6"><label class="form-label">پنل فعال</label><select name="sms_driver" class="form-select form-select-sm"><option value="">— غیرفعال —</option>
          <?php foreach (SmsManager::DRIVERS as $k => $c): ?><option value="<?= $k ?>" <?= Settings::get('sms_driver') === $k ? 'selected' : '' ?>><?= e($c::label()) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-6"><label class="form-label">پنل پشتیبان (در صورت خطا)</label><select name="sms_backup_driver" class="form-select form-select-sm"><option value="">— ندارد —</option>
          <?php foreach (SmsManager::DRIVERS as $k => $c): ?><option value="<?= $k ?>" <?= Settings::get('sms_backup_driver') === $k ? 'selected' : '' ?>><?= e($c::label()) ?></option><?php endforeach; ?></select></div>
        <div class="col-12"><label class="form-label">امضای انتهای پیامک</label><input name="sms_signature" class="form-control form-control-sm" value="<?= e(Settings::get('sms_signature')) ?>" placeholder="مثلاً: لغو11"></div>
      </div>
      <div class="accordion" id="smsAcc">
      <?php foreach (SmsManager::DRIVERS as $k => $c): $cfg = SmsManager::config($k); ?>
        <div class="accordion-item">
          <h2 class="accordion-header"><button class="accordion-button collapsed py-2" type="button" data-bs-toggle="collapse" data-bs-target="#sms-<?= $k ?>"><?= e($c::label()) ?><?= Settings::get('sms_driver') === $k ? ' <span class="badge bg-primary ms-2">اصلی</span>' :
              (Settings::get('sms_backup_driver') === $k ? ' <span class="badge bg-secondary ms-2">پشتیبان</span>' : ' <span class="badge bg-light text-dark ms-2">غیرفعال</span>') ?></button></h2>
          <div id="sms-<?= $k ?>" class="accordion-collapse collapse" data-bs-parent="#smsAcc"><div class="accordion-body"><div class="row g-2">
            <?php foreach ($c::fields() as $f => [$label, $type]): ?>
              <div class="col-md-6"><label class="form-label small"><?= e($label) ?></label>
                <input name="sms[<?= $k ?>][<?= $f ?>]" type="<?= $type === 'password' ? 'password' : 'text' ?>" dir="ltr" class="form-control form-control-sm"
                  value="<?= $type === 'password' ? '' : e($cfg[$f] ?? '') ?>" placeholder="<?= $type === 'password' && !empty($cfg[$f]) ? '•••••• (بدون تغییر)' : '' ?>" autocomplete="new-password"></div>
            <?php endforeach; ?>
          <?php if ($k === 'smsir'): ?>
            <div class="col-12 form-text">برای ارسال سریع، قالبی با یک متغیر مثل #CODE# در SMS.ir تأیید کنید. پس از ذخیره، ارسال عادی و کد را جداگانه آزمایش کنید.</div>
          <?php endif; ?>
          </div></div></div>
        </div>
      <?php endforeach; ?>
      </div>
    </div></div>
  </div>
</div>

<?php $sec = fn($k) => '<input type="password" name="' . $k . '" class="form-control form-control-sm" dir="ltr" autocomplete="new-password" placeholder="' . (Settings::get($k) ? '•••• ثبت شده (برای حذف: -)' : '') . '">';
$txt = fn($k, $ph = '') => '<input name="' . $k . '" class="form-control form-control-sm" dir="ltr" value="' . e(Settings::get($k)) . '" placeholder="' . e($ph) . '">';
$flag = fn($k, $l, $def = '0') => '<label class="form-check"><input type="checkbox" class="form-check-input" name="' . $k . '" value="1" ' . (Settings::get($k, $def) === '1' ? 'checked' : '') . '> ' . $l . '</label>';
$appUrl = rtrim((string)App\Core\Config::get('app.url'), '/'); ?>
<input type="hidden" name="_flags" value="1">
<div class="row g-3 mb-3">
  <div class="col-lg-6">
    <div class="card mb-3" id="otp"><div class="card-header">امضای پیامکی (OTP)</div><div class="card-body small">
      <?= $flag('otp_required', 'ارسال مدارک، برنامه زمانی و تأیید بازدید با کد پیامکی امضا شود', '1') ?>
      <div class="form-text"><?php if (Settings::get('sms_driver') === 'smsir'): $panel = SmsManager::driver('smsir'); ?>
        پیامک عادی‌ — <?= e($panel->problem(false) ?? 'اطلاعات وارد شده است.') ?><br>
        OTP — <?= e($panel->problem(true) ?? 'اطلاعات وارد شده است.') ?><br>
      <?php endif; ?>تا پنل پیامک فعال نشود، ارسال بدون کد و با ثبت IP و هش انجام می‌شود.</div></div></div>
    <div class="card mb-3" id="bot"><div class="card-header">ربات بله و تلگرام</div><div class="card-body small"><div class="row g-2">
      <div class="col-md-7"><label class="form-label">توکن ربات بله</label><?= $sec('bale_token') ?></div><div class="col-md-5"><label class="form-label">نام کاربری ربات بله</label><?= $txt('bale_bot_username', '@tapik_bot') ?></div>
      <div class="col-md-7"><label class="form-label">توکن ربات تلگرام</label><?= $sec('telegram_token') ?></div><div class="col-md-5"><label class="form-label">نام کاربری ربات تلگرام</label><?= $txt('telegram_bot_username', '@tapik_bot') ?></div>
      <div class="col-12"><?= $flag('telegram_via_worker', 'ارتباط با تلگرام از طریق Worker (هاست ایرانی به تلگرام دسترسی ندارد)') ?></div>
      <div class="col-md-6"><label class="form-label">آدرس API بله (اختیاری)</label><?= $txt('bale_api_base', 'https://tapi.bale.ai') ?></div><div class="col-md-6"><label class="form-label">آدرس API تلگرام (اختیاری)</label><?= $txt('telegram_api_base', 'خالی = خودکار') ?></div>
      <div class="col-12"><label class="form-label">رله وب‌هوک تلگرام (اختیاری، جایگزین Worker)</label><?= $txt('telegram_webhook_relay') ?></div>
    </div>
    <div class="d-flex gap-2 mt-2"><?php foreach (['bale' => 'بله', 'telegram' => 'تلگرام'] as $k => $l): ?><button class="btn btn-sm btn-outline-primary" form="wh_<?= $k ?>">ثبت وب‌هوک <?= $l ?></button><?php endforeach; ?></div>
    <div class="form-text">پس از ذخیره توکن، «ثبت وب‌هوک» را بزنید. بازرسان از صفحه حساب کاربری کد اتصال می‌گیرند.</div></div></div>
    <div class="card mb-3" id="worker"><div class="card-header">Worker کلادفلر (MCP و رله)</div><div class="card-body small"><div class="row g-2">
      <div class="col-md-7"><label class="form-label">آدرس Worker</label><?= $txt('worker_url', 'https://tapikppmc-relay.xxx.workers.dev') ?></div><div class="col-md-5"><label class="form-label">رمز Worker (RELAY_SECRET)</label><?= $sec('worker_secret') ?></div></div>
      <div class="form-text">راهنمای نصب در پوشه <code>worker/</code> بسته نصب است. آدرس MCP: <code dir="ltr"><?= e(rtrim((string)Settings::get('worker_url', 'https://<worker>'), '/')) ?>/mcp</code></div></div></div>
  </div>
  <div class="col-lg-6">
    <div class="card mb-3" id="ai"><div class="card-header">هوش مصنوعی (پیش‌نویس گزارش)</div><div class="card-body small"><div class="row g-2">
      <div class="col-md-5"><label class="form-label">سرویس</label><select name="ai_provider" class="form-select form-select-sm"><?php foreach (App\Services\AiClient::PROVIDERS as $k => $l): ?><option value="<?= $k ?>" <?= Settings::get('ai_provider', 'anthropic') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
      <div class="col-md-7"><label class="form-label">کلید API</label><?= $sec('ai_key') ?></div>
      <div class="col-md-7"><label class="form-label">مدل</label><?= $txt('ai_model', 'خالی = انتخاب خودکار جدیدترین مدل') ?></div>
      <div class="col-md-5 d-flex align-items-end"><?= $flag('ai_via_worker', 'از طریق Worker') ?></div></div>
      <button class="btn btn-sm btn-outline-primary mt-2" form="aiTest">آزمون اتصال و فهرست مدل‌ها</button>
      <div class="form-text">متن تولیدشده فقط پیش‌نویس است و تا تأیید مدیر منتشر نمی‌شود.</div>
      <hr class="my-2"><div class="fw-bold mb-1">گزارش صوتی ← گزارش نوشتاری (Gemini)</div><div class="row g-2">
      <div class="col-md-7"><label class="form-label">کلید Gemini برای تحلیل صدا</label><?= $sec('audio_ai_key') ?></div>
      <div class="col-md-5"><label class="form-label">مدل</label><?= $txt('audio_ai_model', 'خالی = خودکار (flash)') ?></div>
      <div class="col-12"><?= $flag('audio_auto_report', 'صدای بازرس (سایت، ربات، اپ) خودکار به گزارش تبدیل شود', '1') ?></div></div>
      <div class="form-text">API کلاود صدا نمی‌پذیرد؛ برای صدا کلید Gemini لازم است (اگر سرویس بالا Gemini باشد همان کلید کافی است). متن و گزارش به‌صورت پیش‌نویس در بازدید ثبت می‌شود و تا تأیید شما موقت است.</div></div></div>
    <div class="card mb-3" id="reports"><div class="card-header">گزارش</div><div class="card-body small"><div class="row g-2">
      <div class="col-md-6"><label class="form-label">نام تهیه‌کننده در امضا</label><input name="report_preparer" class="form-control form-control-sm" value="<?= e(Settings::get('report_preparer')) ?>" placeholder="خالی = کاربر سازنده"></div>
      <div class="col-md-6"><label class="form-label">تأییدکننده گزارش ماهانه</label><select name="report_approver_user_id" class="form-select form-select-sm"><option value="">هر مدیر سامانه (پیش‌فرض)</option><?php foreach ($reportApprovers as $a): ?><option value="<?= (int)$a['id'] ?>" <?= (int)Settings::get('report_approver_user_id','0') === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['full_name']) ?> (<?= $a['role']==='admin' ? 'مدیر' : 'کنترلر' ?>)</option><?php endforeach; ?></select><div class="form-text">در زمان ارسال گزارش برای تأیید، مسئول تعیین می‌شود. برای گزارش‌های قبلی، انتخاب جدید پس از بازگشت به پیش‌نویس اعمال می‌شود.</div></div>
      <div class="col-md-6"><label class="form-label">قلم فارسی فایل Word</label><input name="report_font" class="form-control form-control-sm" value="<?= e(Settings::get('report_font')) ?>" placeholder="B Nazanin"></div></div></div></div>
    <div class="card mb-3" id="satellite"><div class="card-header">تصاویر ماهواره‌ای (Copernicus)</div><div class="card-body small"><div class="row g-2">
      <div class="col-md-6"><label class="form-label">Client ID</label><?= $txt('cdse_client_id') ?></div><div class="col-md-6"><label class="form-label">Client Secret</label><?= $sec('cdse_client_secret') ?></div>
      <div class="col-md-6"><?= $flag('cdse_via_worker', 'از طریق Worker') ?></div><div class="col-md-6"><?= $txt('cdse_proxy', 'پراکسی دیگر (اختیاری)') ?></div></div>
      <div class="form-text">ثبت‌نام رایگان در dataspace.copernicus.eu ← User settings ← OAuth clients.</div></div></div>
    <div class="card mb-3" id="visits"><div class="card-header">برنامه‌ریزی بازدید</div><div class="card-body small"><div class="row g-2">
      <div class="col-md-6"><?= $flag('visit_auto', 'ساخت خودکار پیش‌نویس ماه بعد در روز ۲۰', '1') ?></div>
      <div class="col-md-6"><label class="form-label">ظرفیت بازدید روزانه هر بازرس</label><?= $txt('visit_daily_capacity', '3') ?></div>
      <div class="col-12"><label class="form-label">تعطیلات رسمی (تاریخ شمسی، با فاصله یا ویرگول)</label><textarea name="holidays" class="form-control form-control-sm" rows="2" dir="ltr" placeholder="1405/01/01 1405/01/02 ..."><?= e(Settings::get('holidays')) ?></textarea></div></div></div></div>
  </div>
</div>
<button class="btn btn-primary mb-4">ذخیره تنظیمات</button>
</form>
<?php foreach (['bale', 'telegram'] as $k): ?><form id="wh_<?= $k ?>" method="post" action="<?= url('settings/bot-webhook') ?>"><?= Csrf::field() ?><input type="hidden" name="platform" value="<?= $k ?>"></form><?php endforeach; ?>
<form id="aiTest" method="post" action="<?= url('settings/ai-test') ?>"><?= Csrf::field() ?></form>

<div class="row g-3">
  <div class="col-lg-4">
    <div class="card"><div class="card-header">ارسال پیامک آزمایشی</div><div class="card-body">
      <form method="post" action="<?= url('settings/sms-test') ?>"><?= Csrf::field() ?>
        <input name="mobile" class="form-control form-control-sm mb-2" dir="ltr" placeholder="09xxxxxxxxx (خالی = موبایل خودتان)">
        <button class="btn btn-outline-primary btn-sm">ارسال عادی</button>
        <button class="btn btn-outline-primary btn-sm" name="test_mode" value="otp">آزمایش OTP</button>
      </form>
    </div></div>
  </div>
  <div class="col-lg-8">
    <div class="card"><div class="card-header">آخرین پیامک‌ها</div><div class="table-responsive"><table class="table table-sm small mb-0">
      <thead class="table-light"><tr><th>زمان</th><th>پنل</th><th>گیرنده</th><th>کاربرد</th><th>نتیجه</th></tr></thead><tbody>
      <?php foreach ($smsLog as $s): ?><tr><td><?= jdatetime($s['created_at']) ?></td><td><?= e($s['driver']) ?></td><td dir="ltr" class="text-end"><?= e($s['recipients']) ?></td><td><?= e($s['purpose']) ?></td>
        <td class="<?= $s['ok'] ? 'text-success' : 'text-danger' ?>"><?= e($s['response']) ?></td></tr><?php endforeach; ?>
      <?php if (!$smsLog): ?><tr><td colspan="5" class="text-muted text-center">—</td></tr><?php endif; ?>
      </tbody></table></div></div>
  </div>
</div>
