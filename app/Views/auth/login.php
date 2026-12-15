<?php use App\Core\Csrf; use App\Core\Settings; ?>
<div class="card shadow-lg border-0">
  <div class="card-body p-4">
    <div class="text-center mb-4">
      <div class="fs-1">☀</div>
      <h1 class="h5 fw-bold"><?= e(Settings::siteName()) ?></h1>
      <div class="text-muted small"><?= e(Settings::get('employer_name') ?: 'شرکت برق منطقه‌ای یزد') ?></div>
    </div>
    <form method="post" action="<?= url('login') ?>" autocomplete="on">
      <?= Csrf::field() ?>
      <div class="mb-3">
        <label class="form-label">نام کاربری یا موبایل</label>
        <input name="username" class="form-control" value="<?= e(old('username')) ?>" required autofocus dir="ltr">
      </div>
      <div class="mb-3">
        <label class="form-label">رمز عبور</label>
        <input name="password" type="password" class="form-control" required dir="ltr">
      </div>
      <button class="btn btn-primary w-100">ورود</button>
    </form>
  </div>
</div>
