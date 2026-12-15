<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\ProgressReportService as PR; ?>
<?= App\Core\View::partial('projects/_tabs', ['p' => $p, 'tab' => 'progress']) ?>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
  <p class="small text-muted mb-0">متقاضی درصد پیشرفت هر بند WBS را آنلاین وارد می‌کند (یا فایل MSP مبنا را با درصد پیشرفت بارگذاری می‌کند) و اسناد مثبته (عکس، PDF، صورتجلسه و…) را پیوست می‌کند. پس از زدن تیک تأیید، گزارش قفل و برای مشاور ارسال می‌شود.</p>
  <div class="d-flex gap-2"><a href="<?= url('projects/' . $p['id'] . '/msp-template') ?>" class="btn btn-sm btn-outline-secondary">دریافت MSP مبنا</a>
  <?php if (Auth::is('admin', 'controller', 'applicant')): ?><form method="post" action="<?= url('projects/' . $p['id'] . '/progress') ?>"><?= Csrf::field() ?><button class="btn btn-sm btn-primary">گزارش پیشرفت جدید</button></form><?php endif; ?></div>
</div>
<div class="card"><table class="table table-sm small mb-0 align-middle"><thead class="table-light"><tr><th>شماره</th><th>تاریخ</th><th>منبع</th><th>ارسال</th><th>وضعیت</th><th></th></tr></thead><tbody>
<?php foreach ($list as $r): ?><tr><td><?= fa_digits($r['report_no']) ?></td><td><?= jdate($r['report_date']) ?></td><td><?= $r['source'] === 'msp' ? 'فایل MSP' : 'فرم آنلاین' ?></td>
<td><?= $r['submitted_at'] ? jdatetime($r['submitted_at']) . ' · ' . e($r['submitter']) : '—' ?></td><td><span class="badge bg-<?= PR::STATUS_COLORS[$r['status']] ?>"><?= e(PR::STATUSES[$r['status']]) ?></span></td>
<td><a href="<?= url('progress/' . $r['id']) ?>" class="btn btn-sm btn-outline-primary">باز کردن</a></td></tr><?php endforeach; ?>
<?php if (!$list): ?><tr><td colspan="6" class="text-muted text-center py-3">هنوز گزارشی ثبت نشده است.</td></tr><?php endif; ?>
</tbody></table></div>
