<?php ?>
<h1 class="h4 mb-3">گزارش‌های پیشرفت در انتظار بررسی</h1>
<div class="card"><table class="table table-sm small mb-0 align-middle"><thead class="table-light"><tr><th>نیروگاه</th><th>شماره</th><th>ارسال</th><th></th></tr></thead><tbody>
<?php foreach ($list as $r): ?><tr><td><?= e($r['name']) ?> <span class="text-muted" dir="ltr"><?= e($r['code']) ?></span></td><td><?= fa_digits($r['report_no']) ?></td>
<td><?= jdatetime($r['submitted_at']) ?> · <?= e($r['submitter']) ?></td><td><a href="<?= url('progress/' . $r['id']) ?>" class="btn btn-sm btn-primary">بررسی</a></td></tr><?php endforeach; ?>
<?php if (!$list): ?><tr><td colspan="4" class="text-muted text-center py-3">موردی در انتظار نیست.</td></tr><?php endif; ?>
</tbody></table></div>
