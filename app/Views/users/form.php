<?php use App\Core\Auth; use App\Core\Csrf;
$isEdit = !empty($u['id']);
$err = fn($k) => isset($errors[$k]) ? '<div class="invalid-feedback d-block">' . e($errors[$k]) . '</div>' : ''; ?>
<h1 class="h4 mb-3"><?= e($title) ?></h1>
<form method="post" action="<?= url($isEdit ? 'users/' . $u['id'] : 'users') ?>" autocomplete="off">
<?= Csrf::field() ?>
<div class="row g-3">
  <div class="col-lg-6"><div class="card"><div class="card-body"><div class="row g-2">
    <div class="col-md-6"><label class="form-label">نام و نام خانوادگی *</label><input name="full_name" class="form-control form-control-sm" value="<?= e($u['full_name'] ?? '') ?>" required><?= $err('full_name') ?></div>
    <div class="col-md-6"><label class="form-label">نام کاربری *</label><input name="username" class="form-control form-control-sm" dir="ltr" value="<?= e($u['username'] ?? '') ?>" required><?= $err('username') ?></div>
    <div class="col-md-6"><label class="form-label">موبایل (برای پیامک و امضای OTP)</label><input name="mobile" class="form-control form-control-sm" dir="ltr" value="<?= e($u['mobile'] ?? '') ?>" placeholder="09xxxxxxxxx"><?= $err('mobile') ?></div>
    <div class="col-md-6"><label class="form-label">ایمیل</label><input name="email" type="email" class="form-control form-control-sm" dir="ltr" value="<?= e($u['email'] ?? '') ?>"><?= $err('email') ?></div>
    <div class="col-md-6"><label class="form-label">سازمان / شرکت</label><input name="organization" class="form-control form-control-sm" value="<?= e($u['organization'] ?? '') ?>"></div>
    <div class="col-md-6"><label class="form-label">نقش *</label><select name="role" class="form-select form-select-sm" id="roleSel">
      <?php foreach (Auth::ROLES as $k => $r): ?><option value="<?= $k ?>" <?= ($u['role'] ?? '') === $k ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select><?= $err('role') ?></div>
    <div class="col-md-6"><label class="form-label">رمز عبور <?= $isEdit ? '(خالی = بدون تغییر)' : '*' ?></label><input name="password" type="password" class="form-control form-control-sm" dir="ltr" autocomplete="new-password"><?= $err('password') ?></div>
    <div class="col-md-6 d-flex align-items-end"><div class="form-check"><input type="checkbox" class="form-check-input" name="is_active" value="1" id="act" <?= !empty($u['is_active']) ? 'checked' : '' ?>><label class="form-check-label" for="act">حساب فعال</label></div></div>
  </div></div></div></div>
  <div class="col-lg-6" id="projBox"><div class="card"><div class="card-header">پروژه‌های قابل دسترسی (برای متقاضی و بازرس)</div><div class="card-body">
    <input class="form-control form-control-sm mb-2" placeholder="جستجو..." oninput="App.filterList(this, '#projList .form-check')">
    <div id="projList" style="max-height:340px;overflow:auto" class="small">
    <?php foreach ($projects as $pr): ?>
      <div class="form-check"><input class="form-check-input" type="checkbox" name="project_ids[]" value="<?= $pr['id'] ?>" id="pr<?= $pr['id'] ?>" <?= in_array((int)$pr['id'], $memberOf, true) ? 'checked' : '' ?>>
      <label class="form-check-label" for="pr<?= $pr['id'] ?>"><span dir="ltr"><?= e($pr['code']) ?></span> — <?= e($pr['investor']) ?></label></div>
    <?php endforeach; ?>
    </div>
    <div class="form-text">مدیر، کارشناس کنترل پروژه و نماینده کارفرما به همه نیروگاه‌ها دسترسی دارند.</div>
  </div></div></div>
</div>
<div class="mt-3"><button class="btn btn-primary">ذخیره</button> <a href="<?= url('users') ?>" class="btn btn-outline-secondary">انصراف</a></div>
</form>
<script>
document.addEventListener('DOMContentLoaded', function () {
  const s = document.getElementById('roleSel'), b = document.getElementById('projBox');
  const f = () => b.style.opacity = ['admin','controller','employer'].includes(s.value) ? .4 : 1;
  s.addEventListener('change', f); f();
});
</script>
