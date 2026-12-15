<?php use App\Services\VisitService as VS; use App\Core\Auth; ?>
<?php if ($p): ?><?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'visits']) ?><?php else: ?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2"><h1 class="h4 mb-0">بازدیدهای میدانی</h1>
  <div class="d-flex gap-2"><?php foreach (['' => 'همه', 'submitted' => 'در انتظار تأیید', 'quarantined' => 'قرنطینه', 'approved' => 'تأییدشده'] as $k => $l): ?>
    <a class="btn btn-sm <?= query('status', '') === $k ? 'btn-primary' : 'btn-outline-primary' ?>" href="?status=<?= $k ?>"><?= $l ?></a><?php endforeach; ?>
    <a class="btn btn-sm btn-outline-danger" href="<?= url('quarantine') ?>">قرنطینه مدارک</a><a class="btn btn-sm btn-outline-secondary" href="<?= url('visit-plans') ?>">برنامه بازدید</a></div></div>
<?php endif; ?>
<?php if (!empty($plans)): ?><div class="alert alert-light border small">بازدیدهای برنامه‌ریزی‌شده: <?php foreach ($plans as $pl): ?><span class="me-3"><?= jdate($pl['planned_date']) ?> — <?= e($pl['inspector'] ?? 'تعیین نشده') ?></span><?php endforeach; ?></div><?php endif; ?>
<div class="card"><div class="table-responsive"><table class="table table-sm table-hover small mb-0 align-middle">
<thead class="table-light"><tr><th>ورود</th><?php if (!$p): ?><th>نیروگاه</th><?php endif; ?><th>بازرس</th><th>حضور در محدوده</th><th>مدت</th><th>موارد</th><th>تأیید نماینده متقاضی</th><th>وضعیت</th></tr></thead><tbody>
<?php foreach ($visits as $v): ?><tr role="button" onclick="location.href='<?= url('visits/' . $v['id']) ?>'">
  <td class="text-nowrap"><?= jdatetime($v['checkin_at']) ?></td><?php if (!$p): ?><td><?= e($v['investor']) ?> <span dir="ltr" class="text-muted"><?= e($v['code']) ?></span></td><?php endif; ?>
  <td><?= e($v['inspector']) ?></td><td><?= $v['inside'] ? '<span class="text-success">✔ داخل</span>' : '<span class="text-danger">✕ ' . ($v['distance_m'] !== null ? num($v['distance_m']) . ' متر' : 'نامشخص') . '</span>' ?></td>
  <td><?= $v['checkout_at'] ? num(round((strtotime($v['checkout_at']) - strtotime($v['checkin_at'])) / 60)) . ' دقیقه' : '—' ?></td><td><?= num($v['media_n']) ?></td>
  <td><?= $v['rep_confirmed_at'] ? '✔ ' . e($v['rep_confirm_name']) : '—' ?></td>
  <td><span class="badge bg-<?= VS::STATUS_COLORS[$v['status']] ?>"><?= e(VS::STATUSES[$v['status']]) ?></span></td></tr><?php endforeach; ?>
<?php if (!$visits): ?><tr><td colspan="8" class="text-center text-muted py-4">بازدیدی ثبت نشده است.</td></tr><?php endif; ?>
</tbody></table></div></div>
