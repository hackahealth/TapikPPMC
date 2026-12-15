<?php use App\Services\WarningService as WS; ?>
<div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4 mb-0">هشدارهای زودهنگام</h1>
  <a class="btn btn-sm btn-outline-secondary" href="?all=<?= $open ? '1' : '0' ?>"><?= $open ? 'نمایش سوابق برطرف‌شده' : 'فقط هشدارهای فعال' ?></a></div>
<div class="card"><div class="table-responsive"><table class="table table-sm small mb-0 align-middle">
<thead class="table-light"><tr><th>سطح</th><th>نیروگاه</th><th>قاعده</th><th>شرح</th><th>اولین مشاهده</th><th>وضعیت</th></tr></thead><tbody>
<?php foreach ($rows as $w): ?><tr><td><span class="badge bg-<?= $w['level'] === 'red' ? 'danger' : 'warning text-dark' ?>"><?= $w['level'] === 'red' ? 'قرمز' : 'زرد' ?></span></td>
  <td><a href="<?= url('projects/' . $w['project_id'] . '/schedule') ?>"><?= e($w['investor']) ?></a> <span dir="ltr" class="text-muted"><?= e($w['code']) ?></span></td>
  <td><?= e(WS::RULES[$w['rule']] ?? $w['rule']) ?></td><td><?= e($w['message']) ?></td><td><?= jdatetime($w['first_seen']) ?></td><td><?= $w['resolved_at'] ? 'برطرف ' . jdate($w['resolved_at']) : 'فعال' ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="6" class="text-center text-muted py-4">هشداری نیست.</td></tr><?php endif; ?>
</tbody></table></div></div>
<div class="small text-muted mt-2">قواعد: <?= e(implode('، ', WS::RULES)) ?>.</div>
