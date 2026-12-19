<?php use App\Services\VisitService as VS; ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'gallery']) ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
  <div class="btn-group btn-group-sm">
    <a class="btn btn-outline-secondary<?= !$type ? ' active' : '' ?>" href="<?= url('projects/' . $p['id'] . '/gallery') ?>">همه</a>
    <a class="btn btn-outline-secondary<?= $type === 'photo' ? ' active' : '' ?>" href="<?= url('projects/' . $p['id'] . '/gallery?type=photo') ?>">عکس</a>
    <a class="btn btn-outline-secondary<?= $type === 'video' ? ' active' : '' ?>" href="<?= url('projects/' . $p['id'] . '/gallery?type=video') ?>">فیلم</a>
  </div>
  <span class="small text-muted"><?= num(array_sum(array_map(fn($g) => count($g['media']), $groups))) ?> فایل در <?= num(count($groups)) ?> بازدید</span>
</div>
<?php if (!$groups): ?><div class="alert alert-light border">هنوز عکس یا فیلمی برای بازدیدهای این نیروگاه ثبت نشده است.</div><?php endif; ?>
<?php foreach ($groups as $g): ?>
<div class="card mb-3"><div class="card-header d-flex flex-wrap justify-content-between gap-2 small">
  <span><?php if ($g['visit_id']): ?><b>بازدید <?= jdatetime($g['date']) ?></b><?= $g['inspector'] ? ' · بازرس: ' . e($g['inspector']) : '' ?><?php else: ?><b>ارسالی متقاضی (خارج از بازدید)</b><?php endif; ?> · <?= num(count($g['media'])) ?> فایل</span>
  <span><?php if ($g['status']): ?><span class="badge bg-<?= VS::STATUS_COLORS[$g['status']] ?>"><?= e(VS::STATUSES[$g['status']]) ?></span><?php endif; ?>
  <?php if ($g['visit_id']): ?><a href="<?= url('visits/' . $g['visit_id']) ?>" class="ms-2">جزئیات بازدید</a><?php endif; ?></span>
</div><div class="card-body p-2"><?= App\Core\View::partial('visits/_media_grid', ['items' => $g['media'], 'gid' => 'v' . $g['visit_id']]) ?></div></div>
<?php endforeach; ?>
