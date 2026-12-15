<?php use App\Services\DocumentService as DS; ?>
<h1>بسته مستندات اثبات پیشرفت</h1>
<table class="table table-bordered table-sm">
  <tr><th style="width:180px">نیروگاه</th><td><?= e($p['name']) ?> (<span dir="ltr"><?= e($p['code']) ?></span>) — متقاضی: <?= e($p['investor']) ?></td></tr>
  <tr><th>بند WBS</th><td><span dir="ltr"><?= e($w['code']) ?></span> <?= e($w['title']) ?> — وزن <?= num($pw['weight'] ?? $w['weight'], 2) ?>٪</td></tr>
  <tr><th>پیشرفت تأییدشده</th><td><?= num($pw['approved_progress'] ?? 0, 2) ?>٪ (ادعای متقاضی: <?= num($pw['claimed_progress'] ?? 0, 2) ?>٪)</td></tr>
  <tr><th>صحت زنجیره سوابق</th><td><?= $chain['ok'] ? 'سالم — ' . num($chain['count']) . ' رویداد' : 'شکسته در رویداد ' . num($chain['broken_at']) ?> · هش آخر: <code dir="ltr"><?= e($chain['last_hash']) ?></code></td></tr>
</table>
<h2>مدارک</h2>
<?php foreach ($docs as $d): ?>
  <div class="mb-3 border rounded p-2">
    <b><?= e($d['title']) ?></b> <?= $d['mdl_code'] ? '<span dir="ltr">(' . e($d['mdl_code']) . ')</span>' : '' ?> — <?= e(DS::STATUSES[$d['status']]) ?>
    <?php foreach ($d['revs'] as $r): ?>
      <div class="mt-2 ps-3 border-start">
        بازنگری <?= num($r['rev_no']) ?> · ارسال: <?= e($r['submitter']) ?> در <?= jdatetime($r['submitted_at']) ?> <?= $r['otp_id'] ? '(امضای پیامکی شماره ' . num($r['otp_id']) . ')' : '(بدون امضای پیامکی)' ?>
        <?php if ($r['reviewed_at']): ?> · بررسی: <?= e($r['reviewer']) ?> در <?= jdatetime($r['reviewed_at']) ?> — کد <?= e($r['review_code']) ?><?= $r['approved_progress'] !== null ? ' — پیشرفت ' . num($r['approved_progress']) . '٪' : '' ?><?php endif; ?>
        <table class="table table-sm mb-1 mt-1"><?php foreach ($r['files'] as $f): ?><tr><td><?= e($f['kind']) ?></td><td><?= e($f['original_name']) ?></td><td><code dir="ltr"><?= e($f['sha256']) ?></code></td></tr><?php endforeach; ?></table>
        <div>امضای ارسال: <code dir="ltr"><?= e($r['signature_hash']) ?></code></div>
        <?php if ($r['review_note']): ?><div>نظر بررسی: <?= e($r['review_note']) ?></div><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>
<?php if (!$docs): ?><p class="text-muted">مدرکی ثبت نشده است.</p><?php endif; ?>
<?php if ($visits): ?>
<h2>بازدیدهای میدانی</h2>
<table class="table table-sm table-bordered"><thead><tr><th>تاریخ</th><th>بازرس</th><th>بند بررسی</th><th>نتیجه</th><th>پیشرفت مشاهده‌شده</th><th>یادداشت</th><th>تأیید نماینده متقاضی</th></tr></thead><tbody>
<?php foreach ($visits as $v): ?><tr><td><?= jdatetime($v['checkin_at']) ?></td><td><?= e($v['inspector']) ?></td><td><?= e($v['check_text']) ?></td><td><?= e(['ok' => 'مطابق', 'nok' => 'نامطابق', 'na' => '—'][$v['result']]) ?></td>
<td><?= num($v['observed_progress']) ?>٪</td><td><?= e($v['check_note']) ?></td><td><?= $v['rep_confirmed_at'] ? e($v['rep_confirm_name']) . ' — ' . jdatetime($v['rep_confirmed_at']) : '—' ?></td></tr><?php endforeach; ?>
</tbody></table>
<?php endif; ?>
<?php if ($media): ?>
<h2>تصاویر بازدید (دارای تاریخ و UTM)</h2>
<div class="row g-2"><?php foreach ($media as $m): if ($m['type'] !== 'photo') continue; ?>
  <div class="col-4"><img src="<?= url('media/' . $m['id']) ?>" class="img-fluid border"><div class="small" dir="ltr"><?= e($m['utm']) ?> · <code><?= substr($m['sha256'], 0, 16) ?></code></div></div>
<?php endforeach; ?></div>
<?php endif; ?>
