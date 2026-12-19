<?php use App\Core\Csrf; use App\Services\VisitService as VS; $closed = (bool)$v['checkout_at']; $byWbs = []; foreach ($checks as $c) $byWbs[$c['wbs_code']][] = $c; ?>
<div class="d-flex justify-content-between align-items-start mb-2">
  <div><h1 class="h6 mb-0"><?= e($v['name']) ?></h1><div class="small text-muted">ورود: <?= jdatetime($v['checkin_at']) ?></div></div>
  <span class="badge bg-<?= VS::STATUS_COLORS[$v['status']] ?>"><?= e(VS::STATUSES[$v['status']]) ?></span>
</div>
<?php if (!$v['inside']): ?><div class="alert alert-warning small">حضور شما در محدوده تأیید نشد<?= $v['distance_m'] !== null ? ' (فاصله ' . num($v['distance_m']) . ' متر)' : '' ?>. همه موارد ارسالی تا تأیید مدیر سامانه در قرنطینه می‌ماند.</div><?php endif; ?>
<div id="geoState" class="small mb-2 text-muted">در حال دریافت موقعیت…</div>

<?php if (!$closed): ?>
<div class="card mb-3" data-visit="<?= $v['id'] ?>" data-code="<?= e($v['code']) ?>" id="capture"><div class="card-body">
  <div class="mb-2"><label class="form-label">مربوط به بند</label><select id="capWbs" class="form-select form-select-sm"><option value="">عمومی</option>
    <?php foreach ($leaves as $l): ?><option value="<?= e($l['code']) ?>"><?= e($l['code'] . ' ' . $l['title']) ?></option><?php endforeach; ?></select></div>
  <div class="row g-2">
    <div class="col-6"><label class="btn btn-primary w-100 cap-btn d-flex align-items-center justify-content-center">📷 عکس<input type="file" accept="image/*" capture="environment" id="capPhoto" hidden></label></div>
    <div class="col-6"><button class="btn btn-danger w-100 cap-btn" id="capVideoBtn">🎥 فیلم</button></div>
    <div class="col-12"><label class="btn btn-outline-primary w-100 d-flex align-items-center justify-content-center">🖼 عکس‌های واترمارک‌دار از گالری (بدون واترمارک دوباره)<input type="file" accept="image/*" multiple id="capStamped" hidden></label></div>
    <div class="col-6"><button class="btn btn-secondary w-100 cap-btn" id="capAudioBtn">🎙 صدا</button></div>
    <div class="col-6"><button class="btn btn-outline-dark w-100 cap-btn" data-bs-toggle="collapse" data-bs-target="#textBox">📝 متن</button></div>
  </div>
  <div class="collapse mt-2" id="textBox"><textarea id="capText" rows="3" class="form-control mb-2" placeholder="مشاهدات…"></textarea><button class="btn btn-sm btn-dark" id="capTextBtn">ثبت متن</button></div>
  <div id="videoBox" class="mt-2" style="display:none"><canvas id="vCanvas" class="w-100 rounded bg-dark"></canvas><video id="vSrc" playsinline muted style="display:none"></video>
    <button class="btn btn-danger w-100 mt-2" id="vStop">توقف و ارسال فیلم</button></div>
  <div id="capStatus" class="small mt-2"></div>
</div></div>
<?php endif; ?>

<div class="card mb-3"><div class="card-header">موارد ثبت‌شده (<?= num(count($media)) ?>)</div><ul class="list-group list-group-flush small" id="mediaList">
<?php foreach ($media as $m): ?><li class="list-group-item d-flex justify-content-between"><span><?= VS::MEDIA_LABELS[$m['type']] ?> · <?= jdatetime($m['created_at']) ?> <span dir="ltr" class="text-muted"><?= e($m['utm']) ?></span></span>
  <?= $m['quarantine'] === 'pending' ? '<span class="badge bg-danger" title="' . e($m['quarantine_reason']) . '">قرنطینه</span>' : '<span class="badge bg-success">ثبت</span>' ?></li><?php endforeach; ?>
</ul></div>

<?php if ($mdoc): ?>
<form method="post" action="<?= url('visits/' . $v['id'] . '/minutes') ?>" class="card mb-3" id="minutes"><?= Csrf::field() ?>
  <div class="card-header d-flex justify-content-between align-items-center"><span><?= e($mdoc['title']) ?></span>
    <span class="d-flex gap-1"><a class="btn btn-sm btn-outline-secondary" href="<?= url('visits/' . $v['id'] . '/minutes') ?>" target="_blank">چاپ</a><a class="btn btn-sm btn-outline-secondary" href="<?= url('visits/' . $v['id'] . '/minutes.docx') ?>">Word</a></span></div>
  <div class="card-body small">
    <div class="row g-2 mb-2"><?php foreach ($mdoc['header'] as $i => $h): ?><div class="col-6"><label class="form-label mb-0 text-muted"><?= e($h[0]) ?></label>
      <input name="header[<?= $i ?>]" class="form-control form-control-sm" value="<?= e($h[1]) ?>" <?= $closed ? 'disabled' : '' ?>></div><?php endforeach; ?></div>
    <div class="fw-bold mb-1"><?= e($mdoc['rows_title']) ?></div>
    <?php foreach ($mdoc['rows'] as $i => $r): ?><div class="mb-2"><label class="form-label mb-0"><?= fa_digits($r[0]) ?>. <?= e($r[1]) ?></label>
      <textarea name="rows[<?= $i ?>]" rows="2" class="form-control form-control-sm" <?= $closed ? 'disabled' : '' ?>><?= e($r[3]) ?></textarea></div><?php endforeach; ?>
    <?php if ($mdoc['footer']): ?><div class="fw-bold mb-1"><?= e($mdoc['footer_title']) ?></div>
    <?php foreach ($mdoc['footer'] as $i => $f): ?><div class="mb-2"><label class="form-label mb-0 text-muted"><?= e($f[0]) ?></label>
      <input name="footer[<?= $i ?>]" class="form-control form-control-sm" value="<?= $f[2] === '' ? e($f[1]) : '' ?>" placeholder="<?= e($f[1]) ?>" <?= $closed ? 'disabled' : '' ?>></div><?php endforeach; ?><?php endif; ?>
  </div>
  <?php if (!$closed): ?><div class="card-footer"><button class="btn btn-outline-primary btn-sm">ذخیره صورتجلسه</button></div><?php endif; ?>
</form>
<?php endif; ?>

<form method="post" action="<?= url('inspect/visit/' . $v['id'] . '/checks') ?>" class="card mb-3" id="checks"><?= Csrf::field() ?>
  <div class="card-header">چک‌لیست بازدید</div>
  <div class="accordion accordion-flush" id="ckAcc">
  <?php foreach ($byWbs as $code => $items): ?>
    <div class="accordion-item"><h2 class="accordion-header"><button class="accordion-button collapsed py-2 small" type="button" data-bs-toggle="collapse" data-bs-target="#ck<?= md5($code) ?>"><span dir="ltr" class="me-1"><?= e($code) ?></span> <?= e($items[0]['wbs_title']) ?></button></h2>
    <div id="ck<?= md5($code) ?>" class="accordion-collapse collapse"><div class="accordion-body p-2">
    <?php foreach ($items as $c): ?>
      <div class="border-bottom py-2 small"><div class="mb-1"><?= e($c['text']) ?></div>
        <div class="d-flex gap-2 align-items-center flex-wrap">
          <?php foreach (['ok' => 'مطابق', 'nok' => 'نامطابق', 'na' => '—'] as $k => $lbl): ?>
            <label class="form-check-label"><input type="radio" class="form-check-input" name="c[<?= $c['id'] ?>][result]" value="<?= $k ?>" <?= $c['result'] === $k ? 'checked' : '' ?> <?= $closed ? 'disabled' : '' ?>> <?= $lbl ?></label>
          <?php endforeach; ?>
          <input name="c[<?= $c['id'] ?>][progress]" class="form-control form-control-sm" style="width:90px" placeholder="پیشرفت٪" value="<?= e($c['observed_progress']) ?>" inputmode="decimal" <?= $closed ? 'disabled' : '' ?>>
        </div>
        <input name="c[<?= $c['id'] ?>][note]" class="form-control form-control-sm mt-1" placeholder="یادداشت" value="<?= e($c['note']) ?>" <?= $closed ? 'disabled' : '' ?>>
      </div>
    <?php endforeach; ?>
    </div></div></div>
  <?php endforeach; ?>
  </div>
  <?php if (!$closed): ?><div class="card-footer"><button class="btn btn-outline-primary btn-sm">ذخیره چک‌لیست</button></div><?php endif; ?>
</form>

<?php if (!$closed): ?>
<div class="card mb-3" id="finish"><div class="card-header">پایان بازدید</div><div class="card-body">
  <?php if ($otpEnabled): ?>
  <form method="post" action="<?= url('inspect/visit/' . $v['id'] . '/rep-otp') ?>" class="row g-2 mb-3"><?= Csrf::field() ?>
    <div class="col-12 small text-muted">تأیید حضور توسط نماینده متقاضی در محل (کد پیامکی به موبایل نماینده):</div>
    <div class="col-6"><input name="rep_name" class="form-control form-control-sm" placeholder="نام نماینده" value="<?= e($v['applicant_rep_name']) ?>"></div>
    <div class="col-6"><input name="rep_mobile" class="form-control form-control-sm" dir="ltr" placeholder="09…" value="<?= e(trim(explode('/', (string)$v['applicant_rep_mobile'])[0])) ?>"></div>
    <div class="col-12"><button class="btn btn-sm btn-outline-secondary">ارسال کد به نماینده</button></div>
  </form>
  <?php endif; ?>
  <form method="post" action="<?= url('inspect/visit/' . $v['id'] . '/finish') ?>"><?= Csrf::field() ?>
    <textarea name="summary" rows="4" class="form-control mb-2" placeholder="خلاصه مشاهدات: کجا رفتید، چه دیدید، پیشرفت و مشکلات" required></textarea>
    <?php if ($otpEnabled): ?><input name="rep_otp" class="form-control form-control-sm mb-2" placeholder="کد تأیید نماینده متقاضی (اختیاری)" inputmode="numeric"><?php endif; ?>
    <button class="btn btn-success w-100">پایان و ارسال گزارش بازدید</button>
  </form>
</div></div>
<?php endif; ?>
<script>document.addEventListener('DOMContentLoaded', function () { Inspect.visit(<?= (int)$v['id'] ?>, <?= json_encode($v['code']) ?>); });</script>
