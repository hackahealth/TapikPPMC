<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\VisitService as VS; ?>
<h1 class="h4 mb-1">قرنطینه مدارک خارج از محدوده</h1>
<p class="text-muted small">مواردی که بازرس خارج از محدوده نیروگاه، بدون موقعیت یا با تاریخ قدیمی فرستاده است. تا تأیید مدیر سامانه در پروفایل پروژه نمایش داده نمی‌شوند. هر مورد جداگانه بررسی شود.</p>
<div class="row g-3">
<?php foreach ($items as $m): ?>
  <div class="col-md-6 col-xl-4"><div class="card h-100"><div class="card-body small">
    <?php if ($m['type'] === 'photo'): ?><img src="<?= url('media/' . $m['id']) ?>" class="img-fluid rounded mb-2" loading="lazy">
    <?php elseif ($m['type'] === 'video'): ?><video src="<?= url('media/' . $m['id']) ?>" controls preload="metadata" class="w-100 mb-2"></video>
    <?php elseif ($m['type'] === 'audio'): ?><audio src="<?= url('media/' . $m['id']) ?>" controls class="w-100 mb-2"></audio>
    <?php else: ?><div class="bg-light p-2 rounded mb-2"><?= e($m['body']) ?></div><?php endif; ?>
    <b><?= e($m['name']) ?></b><br><?= VS::MEDIA_LABELS[$m['type']] ?> · <?= e($m['uploader']) ?> · <?= jdatetime($m['created_at']) ?> · <?= e($m['source']) ?><br>
    <span dir="ltr"><?= e($m['utm'] ?? 'بدون موقعیت') ?></span><div class="text-danger mt-1"><?= e($m['quarantine_reason']) ?></div>
    <?php if ($m['visit_id']): ?><a href="<?= url('visits/' . $m['visit_id']) ?>">مشاهده بازدید</a><?php endif; ?>
  </div>
  <?php if (Auth::is('admin')): ?><div class="card-footer"><form method="post" action="<?= url('media/' . $m['id'] . '/decide') ?>" class="d-flex gap-2"><?= Csrf::field() ?>
    <input name="note" class="form-control form-control-sm" placeholder="توضیح"><button name="decision" value="approve" class="btn btn-sm btn-success">تأیید</button><button name="decision" value="reject" class="btn btn-sm btn-outline-danger">رد</button></form></div><?php endif; ?>
  </div></div>
<?php endforeach; ?>
<?php if (!$items): ?><div class="col-12 text-muted">موردی در قرنطینه نیست.</div><?php endif; ?>
</div>
