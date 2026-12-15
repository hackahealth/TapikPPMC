<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\DocumentService as DS; use App\Controllers\WbsController;
$cnt = array_column($counts, 'n', 'status'); $byWbs = []; foreach ($docs as $d) $byWbs[$d['wbs_code']][] = $d; ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'documents']) ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div class="d-flex flex-wrap gap-1 small">
    <?php foreach (DS::STATUSES as $k => $v): if (empty($cnt[$k])) continue; ?>
      <a href="?status=<?= $k ?>" class="badge bg-<?= DS::STATUS_COLORS[$k] ?> text-decoration-none"><?= e($v) ?>: <?= num($cnt[$k]) ?></a>
    <?php endforeach; ?>
  </div>
  <div class="d-flex gap-2">
    <?php if (Auth::is('admin', 'controller')): ?>
      <form method="post" action="<?= url('projects/' . $p['id'] . '/mdl/generate') ?>"><?= Csrf::field() ?><button class="btn btn-outline-primary btn-sm">ایجاد MDL استاندارد</button></form>
    <?php endif; ?>
    <?php if (Auth::is('admin', 'controller', 'applicant')): ?><a class="btn btn-primary btn-sm" href="<?= url('projects/' . $p['id'] . '/documents/create') ?>">+ مدرک جدید</a><?php endif; ?>
  </div>
</div>
<form class="card card-body py-2 mb-3" method="get"><div class="row g-2">
  <div class="col-md-3"><select name="category" class="form-select form-select-sm"><option value="">همه انواع</option><?php foreach (DS::CATEGORIES as $k => $v): ?><option value="<?= $k ?>" <?= query('category') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-3"><select name="status" class="form-select form-select-sm"><option value="">همه وضعیت‌ها</option><?php foreach (DS::STATUSES as $k => $v): ?><option value="<?= $k ?>" <?= query('status') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-4"><select name="wbs" class="form-select form-select-sm"><option value="">همه بندهای WBS</option><?php foreach ($leaves as $l): ?><option value="<?= e($l['code']) ?>" <?= query('wbs') === $l['code'] ? 'selected' : '' ?>><?= e($l['code'] . ' ' . $l['title']) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-2"><button class="btn btn-secondary btn-sm w-100">فیلتر</button></div>
</div></form>
<?php foreach ($byWbs as $code => $list): ?>
<div class="card mb-3">
  <div class="card-header d-flex justify-content-between"><span><span dir="ltr"><?= e($code) ?></span> — <?= e($list[0]['wbs_title']) ?></span>
    <a class="small fw-normal" href="<?= url('projects/' . $p['id'] . '/evidence/' . rawurlencode($code)) ?>">بسته مستندات این بند</a></div>
  <div class="table-responsive"><table class="table table-sm table-hover small mb-0 align-middle">
    <thead class="table-light"><tr><th>کد مدرک</th><th>عنوان</th><th>نوع</th><th>بازنگری</th><th>وضعیت</th><th class="text-end">ادعایی ٪</th><th class="text-end">تأییدشده ٪</th><th>آخرین تغییر</th></tr></thead>
    <tbody>
    <?php foreach ($list as $d): ?>
      <tr role="button" onclick="location.href='<?= url('documents/' . $d['id']) ?>'">
        <td dir="ltr" class="text-end text-nowrap"><?= e($d['mdl_code'] ?? '—') ?></td>
        <td><a class="text-decoration-none" href="<?= url('documents/' . $d['id']) ?>"><?= e($d['title']) ?></a></td>
        <td><?= e(DS::CATEGORIES[$d['category']]) ?></td>
        <td><?= $d['current_rev'] || $d['status'] !== 'planned' ? num($d['current_rev']) : '—' ?></td>
        <td><span class="badge bg-<?= DS::STATUS_COLORS[$d['status']] ?>"><?= e(DS::STATUSES[$d['status']]) ?></span></td>
        <td class="text-end"><?= $d['mdl_code'] ? '' : num($d['claimed_progress']) ?></td>
        <td class="text-end"><?= $d['mdl_code'] ? num(App\Services\ProgressService::designStep($d)) : num($d['approved_progress']) ?></td>
        <td><?= jdatetime($d['updated_at'] ?? $d['created_at']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endforeach; ?>
<?php if (!$docs): ?><div class="alert alert-light border">هنوز مدرکی ثبت نشده است.<?= Auth::is('admin', 'controller') ? ' با «ایجاد MDL استاندارد» فهرست مدارک مهندسی این نیروگاه ساخته می‌شود.' : '' ?></div><?php endif; ?>
