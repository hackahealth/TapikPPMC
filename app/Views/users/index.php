<?php use App\Core\Auth; ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <h1 class="h4 mb-0">کاربران</h1>
  <div class="d-flex gap-2">
    <form method="get"><select name="role" class="form-select form-select-sm" onchange="this.form.submit()"><option value="">همه نقش‌ها</option>
      <?php foreach (Auth::ROLES as $k => $r): ?><option value="<?= $k ?>" <?= query('role') === $k ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></form>
    <a href="<?= url('users/create') ?>" class="btn btn-primary btn-sm text-nowrap">+ کاربر جدید</a>
  </div>
</div>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover mb-0 align-middle small">
  <thead class="table-light"><tr><th>نام</th><th>نام کاربری</th><th>موبایل</th><th>سازمان</th><th>نقش</th><th>پروژه‌ها</th><th>آخرین ورود</th><th>وضعیت</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): ?>
    <tr class="<?= $u['is_active'] ? '' : 'text-muted' ?>">
      <td><?= e($u['full_name']) ?></td><td dir="ltr" class="text-end"><?= e($u['username']) ?></td><td dir="ltr" class="text-end"><?= e($u['mobile']) ?></td>
      <td><?= e($u['organization']) ?></td><td><?= e(Auth::ROLES[$u['role']]) ?></td>
      <td><?= in_array($u['role'], Auth::GLOBAL_ROLES, true) ? 'همه' : num($u['projects']) ?></td>
      <td><?= jdatetime($u['last_login_at']) ?></td>
      <td><?= $u['is_active'] ? '<span class="badge bg-success">فعال</span>' : '<span class="badge bg-secondary">غیرفعال</span>' ?></td>
      <td><a href="<?= url('users/' . $u['id'] . '/edit') ?>" class="btn btn-sm btn-outline-primary py-0">ویرایش</a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table></div></div>
