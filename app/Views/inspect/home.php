<?php use App\Services\VisitService as VS; use App\Core\Jalali; ?>
<?php if ($open): ?>
  <div class="alert alert-<?= $open['status'] === 'open' ? 'success' : 'warning' ?>">
    بازدید باز: <b><?= e($open['name']) ?></b> از <?= jdatetime($open['checkin_at']) ?>
    <a class="btn btn-sm btn-primary ms-2" href="<?= url('inspect/visit/' . $open['id']) ?>">ادامه بازدید</a>
  </div>
<?php endif; ?>
<div id="geoState" class="small text-muted mb-2">در حال دریافت موقعیت…</div>

<div class="card mb-3"><div class="card-header">برنامه بازدیدهای من</div>
<ul class="list-group list-group-flush">
<?php foreach ($plan as $pl): ?>
  <li class="list-group-item d-flex justify-content-between align-items-center <?= $pl['planned_date'] === date('Y-m-d') ? 'list-group-item-warning' : '' ?>">
    <div><b><?= jdate($pl['planned_date']) ?></b> <span class="text-muted small"><?= jweekday($pl['planned_date']) ?></span><br>
      <?= e($pl['name']) ?> <span class="small text-muted">— <?= e($pl['county']) ?></span></div>
    <?php if ($pl['status'] === 'done'): ?><span class="badge bg-success">انجام شد</span><?php else: ?>
    <button class="btn btn-sm btn-success" data-checkin="<?= $pl['project_id'] ?>">ثبت حضور</button><?php endif; ?>
  </li>
<?php endforeach; ?>
<?php if (!$plan): ?><li class="list-group-item text-muted small">برنامه تأییدشده‌ای برای شما ثبت نشده است.</li><?php endif; ?>
</ul></div>

<div class="card mb-3"><div class="card-header">شروع بازدید (ثبت حضور در محدوده نیروگاه)</div><div class="card-body">
  <input class="form-control form-control-sm mb-2" placeholder="جستجوی نیروگاه…" oninput="App.filterList(this, '#plist .list-group-item')">
  <div class="list-group" id="plist" style="max-height:340px;overflow:auto">
  <?php foreach ($projects as $p): ?>
    <div class="list-group-item d-flex justify-content-between align-items-center" data-lat="<?= e($p['lat']) ?>" data-lng="<?= e($p['lng']) ?>">
      <div class="small"><b><?= e($p['investor']) ?></b> <span class="text-muted"><?= num($p['capacity_mw']) ?>MW · <?= e($p['county']) ?></span><br><span class="dist text-muted"></span></div>
      <button class="btn btn-sm btn-outline-success" data-checkin="<?= $p['id'] ?>">ثبت حضور</button>
    </div>
  <?php endforeach; ?>
  </div>
</div></div>

<div class="card"><div class="card-header">بازدیدهای اخیر من</div><ul class="list-group list-group-flush small">
<?php foreach ($recent as $r): ?><li class="list-group-item d-flex justify-content-between"><a href="<?= url($r['checkout_at'] ? 'visits/' . $r['id'] : 'inspect/visit/' . $r['id']) ?>"><?= e($r['name']) ?></a>
  <span><?= jdatetime($r['checkin_at']) ?> <span class="badge bg-<?= VS::STATUS_COLORS[$r['status']] ?>"><?= e(VS::STATUSES[$r['status']]) ?></span></span></li><?php endforeach; ?>
</ul></div>
<script>document.addEventListener('DOMContentLoaded', function () { Inspect.home(); });</script>
