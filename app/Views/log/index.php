<?php use App\Core\AuditLog; use App\Core\Csrf; $pages = max(1, (int)ceil($total / $per)); ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <h1 class="h4 mb-0">گزارش فعالیت‌ها <small class="text-muted fs-6">(<?= num($total) ?> رویداد)</small></h1>
  <form method="post" action="<?= url('log/verify') ?>"><?= Csrf::field() ?><button class="btn btn-sm btn-outline-dark">بررسی صحت زنجیره هش</button></form>
</div>
<?php if ($verify): ?>
  <div class="alert <?= $verify['ok'] ? 'alert-success' : 'alert-danger' ?>">
    <?php if ($verify['ok']): ?>زنجیره سالم است: <?= num($verify['count']) ?> رویداد بدون دستکاری.
      <?php if ($verify['last_hash']): ?><div class="small mt-1">هش آخرین رویداد: <code dir="ltr"><?= e($verify['last_hash']) ?></code></div><?php endif; ?>
    <?php else: ?>هشدار: زنجیره از رویداد شماره <?= num($verify['broken_at']) ?> شکسته است؛ یعنی سوابق پس از ثبت تغییر کرده یا حذف شده‌اند.<?php endif; ?>
  </div>
<?php endif; ?>
<form class="card card-body py-2 mb-3" method="get"><div class="row g-2">
  <div class="col-md-4"><select name="action" class="form-select form-select-sm"><option value="">همه رویدادها</option>
    <?php foreach ($actions as $a): ?><option value="<?= e($a) ?>" <?= query('action') === $a ? 'selected' : '' ?>><?= e(AuditLog::LABELS[$a] ?? $a) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-4"><select name="user" class="form-select form-select-sm"><option value="">همه کاربران</option>
    <?php foreach ($users as $u): ?><option value="<?= $u['id'] ?>" <?= (int)query('user') === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['full_name']) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-2"><button class="btn btn-sm btn-secondary w-100">فیلتر</button></div>
</div></form>
<div class="card"><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
  <thead class="table-light"><tr><th>#</th><th>زمان</th><th>کاربر</th><th>رویداد</th><th>موضوع</th><th>جزئیات</th><th>IP</th><th>هش</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
    <tr><td><?= num($r['id']) ?></td><td class="text-nowrap"><?= jdatetime($r['created_at']) ?></td><td><?= e($r['full_name'] ?? 'سیستم') ?></td>
      <td><?= e(AuditLog::LABELS[$r['action']] ?? $r['action']) ?></td>
      <td><?php if ($r['entity'] === 'project' && $r['entity_id']): ?><a href="<?= url('projects/' . $r['entity_id']) ?>">پروژه <?= num($r['entity_id']) ?></a><?php else: ?><?= e($r['entity']) ?> <?= e($r['entity_id']) ?><?php endif; ?></td>
      <td class="text-break" style="max-width:340px"><small dir="ltr" class="d-block text-start text-muted"><?= e(mb_strimwidth((string)$r['details'], 0, 220, '…')) ?></small></td>
      <td dir="ltr"><?= e($r['ip']) ?></td><td><code dir="ltr" title="<?= e($r['hash']) ?>"><?= e(substr($r['hash'], 0, 10)) ?>…</code></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></div>
<?php if ($pages > 1): ?>
<nav class="mt-3"><ul class="pagination pagination-sm flex-wrap">
  <?php for ($i = 1; $i <= $pages; $i++): $q = $_GET; $q['page'] = $i; ?>
    <li class="page-item <?= $i === $page ? 'active' : '' ?>"><a class="page-link" href="?<?= e(http_build_query($q)) ?>"><?= num($i) ?></a></li>
  <?php endfor; ?>
</ul></nav>
<?php endif; ?>
