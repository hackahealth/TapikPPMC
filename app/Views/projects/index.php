<?php use App\Services\ProjectService as PS; use App\Core\Auth;
$qs = http_build_query(array_filter(['q' => query('q'), 'county' => query('county'), 'status' => query('status'), 'contract_type' => query('contract_type')]));
$sumCap = array_sum(array_column($projects, 'capacity_mw')); $sumOp = array_sum(array_map(fn($p) => (float)$p['operating_mw'], $projects)); ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <h1 class="h4 mb-0">فهرست نیروگاه‌ها <small class="text-muted fs-6">(<?= num(count($projects)) ?> مورد · <?= num($sumCap, 1) ?> مگاوات)</small></h1>
  <div class="btn-group flex-wrap">
    <?php if (Auth::canManageProjects()): ?>
    <a class="btn btn-primary btn-sm" href="<?= url('projects/create') ?>">+ ثبت تکی نیروگاه</a>
    <a class="btn btn-outline-primary btn-sm" href="<?= url('projects/import') ?>">ورود از اکسل</a>
    <?php endif; ?>
    <a class="btn btn-outline-success btn-sm" href="<?= url('projects/export' . ($qs ? '?' . $qs : '')) ?>">خروجی اکسل</a>
    <a class="btn btn-outline-secondary btn-sm" href="<?= url('projects/export?format=csv' . ($qs ? '&' . $qs : '')) ?>">CSV</a>
  </div>
</div>

<form class="card card-body mb-3 py-2" method="get">
  <div class="row g-2 align-items-end">
    <div class="col-md-4"><input class="form-control form-control-sm" name="q" value="<?= e(query('q')) ?>" placeholder="جستجو: نام، متقاضی، کد، پروانه، پست"></div>
    <div class="col-6 col-md-2"><select class="form-select form-select-sm" name="county"><option value="">همه شهرستان‌ها</option>
      <?php foreach ($counties as $c): ?><option <?= query('county') === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?></select></div>
    <div class="col-6 col-md-2"><select class="form-select form-select-sm" name="status"><option value="">همه وضعیت‌ها</option>
      <?php foreach (PS::STATUSES as $k => $v): ?><option value="<?= $k ?>" <?= query('status') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach; ?></select></div>
    <div class="col-8 col-md-3"><select class="form-select form-select-sm" name="contract_type"><option value="">همه انواع قرارداد</option>
      <?php foreach ($types as $t): ?><option <?= query('contract_type') === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
    <div class="col-4 col-md-1"><button class="btn btn-sm btn-secondary w-100">فیلتر</button></div>
  </div>
</form>

<div class="card">
<div class="table-responsive">
<table class="table table-hover table-sm align-middle mb-0 small">
  <thead class="table-light"><tr>
    <th>ردیف</th><th>کد</th><th>متقاضی</th><th>شهرستان</th><th>پست / ولتاژ</th><th class="text-end">ظرفیت MW</th><th class="text-end">بهره‌برداری MW</th>
    <th>نوع قرارداد</th><th>وضعیت</th><th style="min-width:110px">پیشرفت تأییدشده</th><th>موقعیت</th>
  </tr></thead>
  <tbody>
  <?php foreach ($projects as $p): ?>
    <tr role="button" onclick="location.href='<?= url('projects/' . $p['id']) ?>'">
      <td><?= num($p['row_no']) ?></td>
      <td class="text-nowrap" dir="ltr"><?= e($p['code']) ?></td>
      <td><a href="<?= url('projects/' . $p['id']) ?>" class="text-decoration-none fw-semibold"><?= e($p['investor']) ?></a></td>
      <td><?= e($p['county']) ?></td>
      <td><?= e($p['substation']) ?> <span class="text-muted"><?= $p['voltage_kv'] !== null ? num($p['voltage_kv']) . 'kV' : '' ?></span></td>
      <td class="text-end"><?= num($p['capacity_mw'], (float)$p['capacity_mw'] == floor((float)$p['capacity_mw']) ? 0 : 2) ?></td>
      <td class="text-end"><?= $p['operating_mw'] === null ? '—' : num($p['operating_mw'], (float)$p['operating_mw'] == floor((float)$p['operating_mw']) ? 0 : 2) ?></td>
      <td class="text-truncate" style="max-width:160px" title="<?= e($p['contract_type']) ?>"><?= e($p['contract_type']) ?></td>
      <td><span class="badge bg-<?= PS::STATUS_COLORS[$p['status']] ?>"><?= e(PS::STATUSES[$p['status']]) ?><?= $p['monitoring_paused']?' · خارج از پایش':'' ?></span></td>
      <td><div class="progress" style="height:14px"><div class="progress-bar" style="width:<?= round((float)$p['progress'], 1) ?>%"><?= num($p['progress'], 1) ?>٪</div></div></td>
      <td><?= $p['polygon_geojson'] ? '<span class="text-success" title="محدوده ثبت شده">⬟</span>' : ($p['lat'] ? '<span class="text-primary" title="نقطه ثبت شده">●</span>' : '<span class="text-danger" title="ثبت نشده">✕</span>') ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$projects): ?><tr><td colspan="11" class="text-center text-muted py-4">موردی یافت نشد.</td></tr><?php endif; ?>
  </tbody>
  <?php if ($projects): ?>
  <tfoot class="table-light fw-bold"><tr><td colspan="5">جمع</td><td class="text-end"><?= num($sumCap, 1) ?></td><td class="text-end"><?= num($sumOp, 1) ?></td><td colspan="4"></td></tr></tfoot>
  <?php endif; ?>
</table>
</div>
</div>
