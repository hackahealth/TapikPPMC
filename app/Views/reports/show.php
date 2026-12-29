<?php use App\Core\Auth; use App\Core\Csrf; use App\Services\ReportService as RS; use App\Services\VisitPlanService as VPS;
$can = Auth::is('admin', 'controller') && in_array($r['status'], ['draft', 'review'], true); ?>
<?php if ($r['project_id']): ?><?= App\Core\View::partial('projects/_tabs', ['p' => ['id' => $r['project_id'], 'name' => $r['name'], 'code' => $r['code']], 'tab' => 'reports']) ?><?php endif; ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
  <div><h1 class="h5 mb-1"><?= e($r['title']) ?></h1>
    <div class="small text-muted">قالب: <?= e($r['template_name']) ?><?= $r['template_approved'] ? ' (مصوب)' : ' (پیشنهادی)' ?> · تهیه: <?= e($r['preparer']) ?> · داده‌ها تا <?= jdatetime(($rdata['_meta']['built_at'] ?? null)) ?>
    <?php if (!$r['approved_at'] && !empty($r['assignee_name'])): ?> · مسئول تأیید: <?= e($r['assignee_name']) ?><?php endif; ?>
    <?php if ($r['approved_at']): ?> · تأیید: <?= e($r['approver']) ?> در <?= jdatetime($r['approved_at']) ?><?php endif; ?>
    <?php if ($r['content_sha256']): ?> · شناسه صحت <code dir="ltr"><?= substr($r['content_sha256'], 0, 16) ?></code><?php endif; ?></div></div>
  <div class="d-flex flex-wrap gap-1"><span class="badge bg-<?= RS::STATUS_COLORS[$r['status']] ?> align-self-center"><?= RS::STATUSES[$r['status']] ?></span>
    <a class="btn btn-sm btn-outline-secondary" href="<?= url('reports/' . $r['id'] . '/print') ?>">چاپ / PDF</a>
    <a class="btn btn-sm btn-outline-primary" href="<?= url('reports/' . $r['id'] . '/docx') ?>">خروجی Word</a>
    <?php if (Auth::is('admin', 'controller')): ?>
      <?php if ($can): ?><form method="post" action="<?= url('reports/' . $r['id'] . '/refresh') ?>"><?= Csrf::field() ?><button class="btn btn-sm btn-outline-secondary">به‌روزرسانی داده‌ها</button></form><?php endif; ?>
      <?php foreach (['draft' => ['review', 'ارسال برای تأیید', 'warning'], 'review' => ['approve', 'تأیید گزارش', 'success'], 'approved' => ['publish', 'انتشار برای کارفرما و متقاضی', 'success']] as $st => [$act, $lbl, $cls]):
        if ($r['status'] === $st && ($act === 'review' || ($act==='approve' && RS::canApprove($r,Auth::user())) || ($act==='publish' && Auth::is('admin')))): ?>
        <form method="post" action="<?= url('reports/' . $r['id'] . '/status') ?>"><?= Csrf::field() ?><button name="action" value="<?= $act ?>" class="btn btn-sm btn-<?= $cls ?>"><?= $lbl ?></button></form>
      <?php endif; endforeach; ?>
      <?php if (Auth::is('admin') && $r['status'] !== 'draft'): ?><form method="post" action="<?= url('reports/' . $r['id'] . '/status') ?>" onsubmit="return confirm('گزارش به پیش‌نویس برگردد؟')"><?= Csrf::field() ?><button name="action" value="reopen" class="btn btn-sm btn-outline-danger">برگشت به پیش‌نویس</button></form><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php if ($can && !$aiReady): ?><div class="alert alert-light border small">برای پیش‌نویس خودکار بخش‌های متنی، کلید سرویس هوش مصنوعی را در <a href="<?= url('settings#ai') ?>">تنظیمات</a> ثبت کنید.</div><?php endif; ?>
<form method="post" action="<?= url('reports/' . $r['id'] . '/save') ?>" id="repForm"><?= Csrf::field() ?>
<?php foreach ($sections as $s): ?>
<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center"><b><?= e($s['title']) ?></b>
  <?php if ($can && $s['type'] === 'text' && $aiReady): ?><button class="btn btn-sm btn-outline-info" formaction="<?= url('reports/' . $r['id'] . '/save') ?>" name="then" value="ai" onclick="document.getElementById('aiSec').value='<?= e($s['key']) ?>'">پیش‌نویس خودکار</button><?php endif; ?></div>
<div class="card-body">
<?php if ($s['type'] === 'text'): ?>
  <?php if ($can): ?><textarea name="content[<?= e($s['key']) ?>]" class="form-control" rows="6" placeholder="<?= e($s['hint'] ?? '') ?>"><?= e($texts[$s['key']] ?? '') ?></textarea>
  <?php else: ?><div style="white-space:pre-wrap"><?= e(($texts[$s['key']] ?? '') ?: '—') ?></div><?php endif; ?>
<?php else: ?><?= App\Core\View::partial('reports/_auto', ['x' => $rdata[$s['key']] ?? [], 'reportId'=>(int)$r['id']]) ?><?php endif; ?>
</div></div>
<?php endforeach; ?>
<input type="hidden" name="section" id="aiSec" value="">
<?php if ($can): ?><div class="d-flex gap-2 sticky-bottom bg-white py-2 border-top"><button class="btn btn-primary">ذخیره متن‌ها</button>
  <?php if ($aiReady): ?><button class="btn btn-outline-info" name="then" value="ai" onclick="document.getElementById('aiSec').value=''">پیش‌نویس خودکار همه بخش‌های متنی</button><?php endif; ?></div><?php endif; ?>
</form>
