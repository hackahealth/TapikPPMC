<?php $x = $x ?? []; ?>
<?php if (!empty($x['images']) && !empty($reportId)): ?>
<div class="row g-3">
<?php foreach($x['images'] as $im): ?>
<figure class="col-md-6 mb-3" style="break-inside:avoid">
  <?php $imageUrl=url('reports/'.$reportId.'/image/'.$im['kind'].'/'.(int)$im['id']); $printing=($imageProfile??'preview')==='print'; ?>
  <?php if (!$printing): ?><a href="<?= e($imageUrl.'?variant=original') ?>" target="_blank" rel="noopener" title="نمایش تصویر اصلی"><?php endif; ?>
  <img src="<?= e($imageUrl.'?variant='.($printing?'print':'preview')) ?>" alt="<?= e($im['caption'] ?: 'تصویر گزارش') ?>" class="img-fluid rounded border w-100 report-image" loading="<?= $printing?'eager':'lazy' ?>" decoding="async" style="max-height:340px;object-fit:contain;<?= $printing?'':'aspect-ratio:4/3' ?>">
  <?php if (!$printing): ?></a><?php endif; ?>
  <figcaption class="small text-muted text-center mt-1"><?= e($im['project']) ?> · <?= jdate($im['date']) ?><?php if ($im['caption']): ?> · <?= e($im['caption']) ?><?php endif; ?></figcaption>
</figure>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php if (!empty($x['rows'])): ?><div class="table-responsive"><table class="table table-sm table-bordered small mb-1">
<?php if (!empty($x['head'])): ?><thead class="table-light"><tr><?php foreach ($x['head'] as $h): ?><th><?= e($h) ?></th><?php endforeach; ?></tr></thead><?php endif; ?>
<tbody><?php foreach ($x['rows'] as $row): ?><tr><?php foreach ($row as $c): ?><td><?= e($c) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php if (!empty($x['note'])): ?><div class="small text-muted mb-2"><?= e($x['note']) ?></div><?php endif; ?>
<?php if (!empty($x['chart'])): $cid = 'c' . bin2hex(random_bytes(3)); ?><div style="height:220px"><canvas id="<?= $cid ?>"></canvas></div>
<script>document.addEventListener('DOMContentLoaded', function () { if (!window.Chart) return; const d = <?= json_encode($x['chart']) ?>;
new Chart(document.getElementById('<?= $cid ?>'), { type: 'line', data: { datasets: [
 { label: 'برنامه', data: d.plan.map(p => ({ x: p[0], y: p[1] })), borderColor: '#0d6efd', pointRadius: 0 },
 { label: 'واقعی', data: d.actual.map(p => ({ x: p[0], y: p[1] })), borderColor: '#dc3545', pointRadius: 0 }] },
 options: { animation: false, maintainAspectRatio: false, parsing: false, scales: { x: { type: 'category', labels: [...new Set([...d.plan.map(p => p[0]), ...d.actual.map(p => p[0])])].sort() }, y: { min: 0, max: 100 } } } }); });</script><?php endif; ?>
