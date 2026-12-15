<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\ReportService as RS; use App\Services\VisitPlanService as VPS; ?>
<?php if ($p): ?><?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'reports']) ?><?php else: ?>
<div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h4 mb-0">گزارش‌ها</h1>
<?php if (Auth::is('admin', 'controller')): ?><a class="btn btn-sm btn-outline-secondary" href="<?= url('reports/templates') ?>">قالب‌های گزارش</a><?php endif; ?></div><?php endif; ?>
<?php if (Auth::is('admin', 'controller')): ?>
<div class="card mb-3"><div class="card-body">
<form method="post" action="<?= url('reports') ?>" class="row g-2 align-items-end small"><?= Csrf::field() ?>
  <div class="col-md-4"><label class="form-label">قالب</label><select name="template_id" id="tpl" class="form-select form-select-sm">
    <?php foreach ($templates as $t): ?><option value="<?= $t['id'] ?>" data-scope="<?= $t['scope'] ?>"><?= e($t['name']) ?><?= $t['is_approved'] ? ' ✔ مصوب' : ' (پیشنهادی)' ?></option><?php endforeach; ?></select></div>
  <div class="col-md-4" id="projBox"><label class="form-label">نیروگاه</label><select name="project_id" class="form-select form-select-sm">
    <option value="all">همه نیروگاه‌های در حال اجرا</option>
    <?php foreach ($projects as $pj): ?><option value="<?= $pj['id'] ?>" <?= $p && (int)$p['id'] === (int)$pj['id'] ? 'selected' : '' ?>><?= e($pj['code'] . ' — ' . $pj['investor']) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-2"><label class="form-label">دوره</label><select name="period" class="form-select form-select-sm"><?php foreach ($periods as $pr): ?><option value="<?= $pr ?>"><?= e(VPS::label($pr)) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-2"><button class="btn btn-sm btn-primary w-100">ساخت گزارش</button></div>
  <div class="col-12 form-text">جدول‌ها فقط از مدارک و بازدیدهای تأییدشده ساخته می‌شوند. بخش‌های متنی را کارشناس می‌نویسد یا پیش‌نویس خودکار می‌گیرد و پس از بازبینی، مدیر تأیید و منتشر می‌کند.</div>
</form></div></div>
<script>document.addEventListener('DOMContentLoaded', function () { const t = document.getElementById('tpl'), b = document.getElementById('projBox');
 const f = () => b.style.visibility = t.selectedOptions[0]?.dataset.scope === 'overall' ? 'hidden' : 'visible'; t.addEventListener('change', f); f(); });</script>
<?php endif; ?>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover small mb-0 align-middle">
<thead class="table-light"><tr><th>دوره</th><th>عنوان</th><th>تهیه‌کننده</th><th>وضعیت</th><th></th></tr></thead><tbody>
<?php foreach ($reports as $r): ?><tr><td class="text-nowrap"><?= e(VPS::label($r['period'])) ?></td><td><a href="<?= url('reports/' . $r['id']) ?>"><?= e($r['title']) ?></a></td><td><?= e($r['preparer']) ?></td>
<td><span class="badge bg-<?= RS::STATUS_COLORS[$r['status']] ?>"><?= RS::STATUSES[$r['status']] ?></span></td>
<td class="text-nowrap"><a class="btn btn-sm btn-outline-secondary" href="<?= url('reports/' . $r['id'] . '/print') ?>">چاپ/PDF</a> <a class="btn btn-sm btn-outline-primary" href="<?= url('reports/' . $r['id'] . '/docx') ?>">Word</a></td></tr><?php endforeach; ?>
<?php if (!$reports): ?><tr><td colspan="5" class="text-center text-muted py-4">گزارشی وجود ندارد.</td></tr><?php endif; ?>
</tbody></table></div></div>
