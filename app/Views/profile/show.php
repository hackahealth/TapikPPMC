<?php use App\Core\Auth; use App\Core\Csrf; ?>
<h1 class="h4 mb-3">حساب کاربری</h1>
<div class="row g-3">
  <div class="col-lg-5"><div class="card"><div class="card-body">
    <dl class="row mb-0">
      <dt class="col-5">نام</dt><dd class="col-7"><?= e($u['full_name']) ?></dd>
      <dt class="col-5">نام کاربری</dt><dd class="col-7" dir="ltr" style="text-align:right"><?= e($u['username']) ?></dd>
      <dt class="col-5">نقش</dt><dd class="col-7"><?= e(Auth::ROLES[$u['role']]) ?></dd>
      <dt class="col-5">موبایل</dt><dd class="col-7" dir="ltr" style="text-align:right"><?= e($u['mobile'] ?: '—') ?></dd>
      <dt class="col-5">آخرین ورود</dt><dd class="col-7"><?= jdatetime($u['last_login_at']) ?></dd>
    </dl>
  </div></div></div>
  <div class="col-lg-5"><div class="card"><div class="card-header">تغییر رمز عبور</div><div class="card-body">
    <form method="post" action="<?= url('profile/password') ?>"><?= Csrf::field() ?>
      <input type="password" name="current" class="form-control form-control-sm mb-2" placeholder="رمز فعلی" required dir="ltr">
      <input type="password" name="new" class="form-control form-control-sm mb-2" placeholder="رمز جدید (حداقل ۸ کاراکتر)" required dir="ltr" autocomplete="new-password">
      <input type="password" name="confirm" class="form-control form-control-sm mb-2" placeholder="تکرار رمز جدید" required dir="ltr" autocomplete="new-password">
      <button class="btn btn-primary btn-sm">تغییر رمز</button>
    </form>
  </div></div>
  <div class="card mt-3"><div class="card-header">عکس‌ها</div><div class="card-body small">
    <form method="post" action="<?= url('profile/prefs') ?>"><?= Csrf::field() ?>
      <label class="form-check mb-2"><input type="checkbox" class="form-check-input" name="photos_prestamped" value="1" <?= !empty($u['photos_prestamped']) ? 'checked' : '' ?>>
        عکس‌های من (ربات، سایت، API) خودشان واترمارک تاریخ و UTM دارند؛ واترمارک دوباره زده نشود</label>
      <button class="btn btn-sm btn-outline-primary">ذخیره</button></form>
  </div></div></div>
</div>
<?php use App\Core\Settings; $appUrl = rtrim((string)App\Core\Config::get('app.url'), '/'); ?>
<div class="row g-3 mt-1">
  <div class="col-lg-5" id="bot"><div class="card"><div class="card-header">اتصال به ربات بله / تلگرام</div><div class="card-body small">
    <?php foreach (['bale'=>'بله','telegram'=>'تلگرام'] as $pf=>$title): ?>
      <span class="badge bg-secondary"><?= $title ?> · <?= $u[$pf.'_blocked']?'مسدود':(\App\Services\Bot\BotAccess::allowed($u,$pf)?'متصل':'نیازمند ورود') ?></span>
    <?php endforeach; ?>
    <p>در گفت‌وگوی خصوصی ربات، /start را بفرستید، شماره خود را به اشتراک بگذارید و کد پیامک را در همان ربات وارد کنید.</p>
    <div class="d-flex gap-2 flex-wrap">
      <?php foreach (['bale'=>'https://ble.ir/','telegram'=>'https://t.me/'] as $pf=>$base): if ($name=\App\Core\Settings::get($pf.'_bot_username')): ?>
        <a target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm" href="<?= e($base.ltrim($name,'@')) ?>"><?= $pf==='bale'?'بله':'تلگرام' ?></a>
      <?php endif; endforeach; ?>
      <?php foreach (['bale' => 'بله', 'telegram' => 'تلگرام'] as $k => $l): if ($u[$k . '_chat_id']): ?>
        <form method="post" action="<?= url('profile/bot-unlink') ?>"><?= Csrf::field() ?><input type="hidden" name="platform" value="<?= $k ?>"><button class="btn btn-sm btn-outline-danger">قطع <?= $l ?></button></form>
      <?php endif; endforeach; ?>
    </div>
  </div></div></div>
  <?php if (Auth::is('admin', 'controller', 'employer')): ?>
  <div class="col-lg-7" id="api"><div class="card"><div class="card-header">توکن‌های API و MCP</div><div class="card-body small">
    <?php if ($newToken): ?><div class="alert alert-warning">توکن جدید (فقط همین یک بار نمایش داده می‌شود):<br><code dir="ltr" class="user-select-all fs-6"><?= e($newToken) ?></code></div><?php endif; ?>
    <form method="post" action="<?= url('profile/tokens') ?>" class="d-flex gap-2 mb-3"><?= Csrf::field() ?>
      <input name="name" class="form-control form-control-sm" placeholder="نام (مثلاً MCP کلاینت)" required>
      <?php if (Auth::is('admin', 'controller')): ?><label class="form-check text-nowrap"><input type="checkbox" class="form-check-input" name="write" value="1"> اجازه نوشتن</label><?php endif; ?>
      <button class="btn btn-sm btn-primary text-nowrap">ساخت توکن</button></form>
    <table class="table table-sm"><thead><tr><th>نام</th><th>دسترسی</th><th>آخرین استفاده</th><th></th></tr></thead><tbody>
    <?php foreach ($tokens as $t): ?><tr><td><?= e($t['name']) ?></td><td dir="ltr"><?= e($t['scopes']) ?></td><td><?= jdatetime($t['last_used_at']) ?></td>
      <td><form method="post" action="<?= url('profile/tokens/' . $t['id'] . '/revoke') ?>"><?= Csrf::field() ?><button class="btn btn-sm btn-outline-danger">ابطال</button></form></td></tr><?php endforeach; ?>
    <?php if (!$tokens): ?><tr><td colspan="4" class="text-muted">توکنی ندارید.</td></tr><?php endif; ?></tbody></table>
    <div class="text-muted">مستندات API: <a href="<?= url('api/openapi.json') ?>" dir="ltr"><?= e($appUrl) ?>/api/openapi.json</a>
    <br>MCP مستقیم (Streamable HTTP): <code dir="ltr" class="user-select-all"><?= e(rtrim($appUrl, '/')) ?>/mcp.php</code> — توکن را تنها در هدر Authorization: Bearer وارد کنید.
    <br>MCP Lite (مدل محلی): <code dir="ltr" class="user-select-all"><?= e(rtrim($appUrl, '/')) ?>/mcp-lite.php</code> — ابتدا whoami و get_tool_guide را اجرا کنید.
    <?php if ($w = Settings::get('worker_url')): ?><br>MCP از طریق Worker: <code dir="ltr"><?= e(rtrim($w, '/')) ?>/mcp</code> — در کلاینت هوش مصنوعی، توکن را به‌عنوان Bearer وارد کنید.<?php endif; ?></div>
  </div></div></div>
  <?php endif; ?>
</div>
