<?php
/** Thumbnail grid with lightbox. $items: visit_media rows (photo/video); $gid: gallery group name; $showDecide: admin decide buttons. */
use App\Core\Auth; use App\Core\Csrf; use App\Services\VisitService as VS;
$gid = $gid ?? 'g';
?>
<div class="row g-2 media-grid">
<?php foreach ($items as $m): $src = url('media/' . $m['id']); $cap = trim(VS::MEDIA_LABELS[$m['type']] . ' · ' . jdatetime($m['taken_at']) . ($m['utm'] ? ' · UTM ' . $m['utm'] : '') . ($m['body'] ? ' — ' . $m['body'] : '')); ?>
  <div class="col-6 col-md-4 col-xl-3"><div class="media-tile border rounded overflow-hidden h-100 <?= $m['quarantine'] === 'pending' ? 'border-danger border-2' : '' ?>">
    <a href="<?= $src ?>" class="d-block position-relative bg-dark" data-gallery="<?= e($gid) ?>" data-type="<?= e($m['type']) ?>" data-caption="<?= e($cap) ?>">
      <?php if ($m['type'] === 'photo'): ?><img src="<?= $src ?>" loading="lazy" alt="" class="w-100" style="aspect-ratio:4/3;object-fit:cover">
      <?php else: ?><video src="<?= $src ?>#t=0.5" preload="metadata" muted playsinline class="w-100" style="aspect-ratio:4/3;object-fit:cover;pointer-events:none"></video>
        <span class="position-absolute top-50 start-50 translate-middle fs-1 text-white" style="text-shadow:0 0 8px #000">▶</span><?php endif; ?>
      <?php if ($m['source'] === 'api'): ?><span class="badge bg-info position-absolute top-0 end-0 m-1">API / AI</span><?php endif; ?>
      <?php if ($m['quarantine'] === 'pending'): ?><span class="badge bg-danger position-absolute top-0 start-0 m-1">قرنطینه</span><?php elseif ($m['quarantine'] === 'rejected'): ?><span class="badge bg-dark position-absolute top-0 start-0 m-1">ردشده</span><?php endif; ?>
    </a>
    <div class="p-1 small">
      <div class="text-truncate"><?= VS::MEDIA_LABELS[$m['type']] ?> · <?= jdatetime($m['taken_at']) ?><?= $m['wbs_code'] ? ' · بند ' . e($m['wbs_code']) : '' ?></div>
      <?php if ($m['body']): ?><div class="text-muted text-truncate" title="<?= e($m['body']) ?>"><?= e($m['body']) ?></div><?php endif; ?>
      <div class="text-muted" style="font-size:.7rem"><span dir="ltr"><?= e($m['utm'] ?? 'بدون موقعیت') ?></span> · <code dir="ltr" title="SHA-256 <?= e((string)$m['sha256']) ?>"><?= e(substr((string)$m['sha256'], 0, 10)) ?>…</code><?= $m['stamped'] ? ' · درج تاریخ/UTM ✔' : '' ?></div>
      <?php if ($m['quarantine'] === 'pending'): ?><div class="text-danger" style="font-size:.75rem"><?= e($m['quarantine_reason']) ?></div>
        <?php if (!empty($showDecide) && Auth::is('admin')): ?><form method="post" action="<?= url('media/' . $m['id'] . '/decide') ?>" class="d-flex gap-1 mt-1"><?= Csrf::field() ?><input type="hidden" name="back" value="visit">
          <button name="decision" value="approve" class="btn btn-sm btn-success py-0">تأیید</button><button name="decision" value="reject" class="btn btn-sm btn-outline-danger py-0">رد</button></form><?php endif; ?>
      <?php endif; ?>
    </div>
  </div></div>
<?php endforeach; ?>
</div>
