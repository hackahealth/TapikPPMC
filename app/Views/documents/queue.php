<?php use App\Services\DocumentService as DS; ?>
<h1 class="h4 mb-3">صف بررسی مدارک <small class="text-muted fs-6">(<?= num(count($docs)) ?> مورد — به ترتیب زمان ارسال)</small></h1>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover small mb-0 align-middle">
<thead class="table-light"><tr><th>زمان ارسال</th><th>نیروگاه</th><th>بند</th><th>کد مدرک</th><th>عنوان</th><th>نوع</th><th>بازنگری</th><th>ارسال‌کننده</th></tr></thead><tbody>
<?php foreach ($docs as $d): ?><tr role="button" onclick="location.href='<?= url('documents/' . $d['id']) ?>'">
  <td class="text-nowrap"><?= jdatetime($d['submitted_at']) ?></td><td><span dir="ltr"><?= e($d['project_code']) ?></span> <?= e($d['investor']) ?></td>
  <td dir="ltr" class="text-end"><?= e($d['wbs_code']) ?></td><td dir="ltr" class="text-end"><?= e($d['mdl_code']) ?></td><td><?= e($d['title']) ?></td>
  <td><?= e(DS::CATEGORIES[$d['category']]) ?></td><td><?= num($d['current_rev']) ?></td><td><?= e($d['submitter']) ?></td></tr><?php endforeach; ?>
<?php if (!$docs): ?><tr><td colspan="8" class="text-center text-muted py-4">مدرکی در انتظار بررسی نیست.</td></tr><?php endif; ?>
</tbody></table></div></div>
