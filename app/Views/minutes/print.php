<?php /** @var array $doc */ ?>
<style>.mt td,.mt th{border:1px solid #333;padding:6px;vertical-align:top}.mt{width:100%;border-collapse:collapse}.sig td{height:90px}</style>
<div class="d-flex justify-content-between align-items-center mb-2">
  <h1 class="mb-0"><?= e($doc['title']) ?></h1>
  <?php if ($doc['logo'] !== ''): ?><div class="border px-3 py-2 text-muted"><?= e($doc['logo']) ?></div><?php endif; ?>
</div>
<table class="mt mb-3"><tbody>
<?php foreach (array_chunk($doc['header'], 3) as $chunk): ?><tr><?php foreach ($chunk as $h): ?><td><b><?= e($h[0]) ?>:</b> <?= e($h[1]) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table>
<h2><?= e($doc['rows_title']) ?></h2>
<table class="mt mb-3"><thead><tr><th style="width:50px">ردیف</th><th style="width:40%">شرح کار</th><th>مشاهدات</th></tr></thead><tbody>
<?php foreach ($doc['rows'] as $r): ?><tr><td class="text-center"><?= fa_digits($r[0]) ?></td><td><?= e($r[1]) ?></td><td style="white-space:pre-line"><?= e($r[3]) ?></td></tr><?php endforeach; ?>
</tbody></table>
<?php if ($doc['footer']): ?><?php if ($doc['footer_title'] !== ''): ?><h2><?= e($doc['footer_title']) ?></h2><?php endif; ?>
<table class="mt mb-3"><tbody><?php foreach ($doc['footer'] as $f): ?><tr><td style="width:45%"><b><?= e($f[0]) ?></b></td><td><?= e($f[1]) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
<?php if ($doc['signatures']): ?><table class="mt sig"><tr><?php foreach ($doc['signatures'] as $s): ?><th class="text-center"><?= e($s) ?></th><?php endforeach; ?></tr>
<tr><?php foreach ($doc['signatures'] as $s): ?><td class="text-center text-muted align-bottom">محل امضا</td><?php endforeach; ?></tr></table><?php endif; ?>
