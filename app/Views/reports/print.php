<?php use App\Services\ReportService as RS; use App\Services\VisitPlanService as VPS; ?>
<h1 class="text-center mb-1"><?= e($r['title']) ?></h1>
<div class="text-center text-muted mb-3">دوره: <?= e(VPS::label($r['period'])) ?> · وضعیت: <?= RS::STATUSES[$r['status']] ?><?= $r['content_sha256'] ? ' · شناسه صحت: <span dir="ltr">' . substr($r['content_sha256'], 0, 16) . '</span>' : '' ?></div>
<?php foreach ($sections as $s): ?>
<h2><?= e($s['title']) ?></h2>
<?php if ($s['type'] === 'text'): ?><p style="white-space:pre-wrap;text-align:justify"><?= e(($texts[$s['key']] ?? '') ?: '—') ?></p>
<?php else: ?><?= App\Core\View::partial('reports/_auto', ['x' => array_diff_key($rdata[$s['key']] ?? [], ['chart' => 1]), 'reportId'=>(int)$r['id'], 'imageProfile'=>'print']) ?><?php endif; ?>
<?php endforeach; ?>
<table class="table table-bordered mt-4"><tr><?php foreach (RS::signers($r) as [$role, $name]): ?><td style="height:90px;width:50%"><b><?= e($role) ?>:</b> <?= e($name) ?><br><?php if ($role === 'تأییدکننده' && $r['approved_at']): ?><span class="text-muted">تاریخ تأیید: <?= jdate($r['approved_at']) ?></span><?php endif; ?></td><?php endforeach; ?></tr></table>

<script>
// The dedicated print button waits for all report images (including off-screen ones).
window.addEventListener('DOMContentLoaded', function () {
  const button = document.querySelector('.noprint button[onclick="print()"]');
  if (!button) return;
  const images = Array.from(document.querySelectorAll('img.report-image'));
  button.disabled = true;
  Promise.all(images.map(img => img.decode().catch(() => null))).then(() => {
    button.disabled = false;
    button.onclick = function () {
      if (images.some(img => !img.complete || !img.naturalWidth) && !confirm('بارگذاری برخی تصاویر موفق نبود. چاپ بدون این تصاویر انجام شود؟')) return;
      window.print();
    };
  });
});
</script>
