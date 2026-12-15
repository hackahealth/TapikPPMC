<?php use App\Core\Auth; use App\Core\Csrf; ?>
<div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4 mb-0">قالب صورتجلسه بازدید</h1>
<?php if (Auth::is('admin')): ?><a href="<?= url('minutes/templates/new') ?>" class="btn btn-sm btn-primary">قالب جدید</a><?php endif; ?></div>
<p class="small text-muted">بازرسان در هر بازدید صورتجلسه را بر اساس قالب «فعال» تکمیل می‌کنند. عنوان، فیلدهای بالای فرم، ردیف‌های مشاهدات، مستندات و امضاها از اینجا قابل تغییر است. هر بازدید نسخه قالب زمان خودش را نگه می‌دارد.</p>
<div class="card"><table class="table table-sm small mb-0 align-middle"><thead class="table-light"><tr><th>نام</th><th>ردیف‌ها</th><th>آخرین ویرایش</th><th>وضعیت</th><th></th></tr></thead><tbody>
<?php foreach ($list as $t): $d = json_decode($t['definition_json'], true) ?: []; ?>
<tr><td><?= e($t['name']) ?></td><td><?= num(count($d['rows'] ?? [])) ?></td><td><?= jdatetime($t['updated_at']) ?> <?= e($t['editor'] ?? '') ?></td>
<td><?= $t['is_active'] ? '<span class="badge bg-success">فعال</span>' : '' ?></td>
<td class="text-nowrap"><?php if (Auth::is('admin')): ?><a href="<?= url('minutes/templates/' . $t['id']) ?>" class="btn btn-sm btn-outline-primary">ویرایش</a>
<?php if (!$t['is_active']): ?><form method="post" action="<?= url('minutes/templates/' . $t['id'] . '/activate') ?>" class="d-inline"><?= Csrf::field() ?><button class="btn btn-sm btn-outline-success">فعال‌سازی</button></form><?php endif; ?><?php endif; ?>
<a href="<?= url('minutes/templates/' . $t['id'] . '/export') ?>" class="btn btn-sm btn-outline-secondary">خروجی JSON</a></td></tr>
<?php endforeach; ?>
</tbody></table></div>
