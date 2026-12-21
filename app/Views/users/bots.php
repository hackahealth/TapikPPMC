<?php use App\Core\Auth; use App\Core\Csrf; ?>
<h1 class="h4">اعضای ربات</h1>
<p class="text-muted">هر ردیف یک اتصال است. مسدودسازی فقط همان پیام‌رسان را قطع می‌کند. پس از رفع مسدودی، ورود دوباره لازم است.</p>
<form method="post" action="<?= url('bot-members') ?>">
<?= Csrf::field() ?>
<div class="card mb-3"><div class="card-body">
<label for="body" class="form-label">پیام برای اعضای انتخاب‌شده</label>
<textarea id="body" class="form-control mb-2" name="message" rows="3" maxlength="3500"></textarea>
<button type="submit" class="btn btn-primary" name="action" value="message" onclick="return confirm('پیام برای اتصال‌های انتخاب‌شده ارسال شود؟')">ارسال پیام</button>
</div></div>
<div class="table-responsive"><table class="table table-hover align-middle">
<thead><tr><th>انتخاب</th><th>عضو</th><th>موبایل</th><th>نقش</th><th>ربات</th><th>وضعیت</th><th>دسترسی</th></tr></thead>
<tbody>
<?php foreach ($rows as $key=>$r): ?>
<tr><td><input class="form-check-input" aria-label="<?= e($r['name'].' '.$r['platform']) ?>" type="checkbox" name="members[]" value="<?= e($key) ?>" <?= $r['ready']?'':'disabled' ?>></td>
<td><?= e($r['name']) ?></td><td dir="ltr"><?= e($r['mobile']) ?></td><td><?= e(Auth::ROLES[$r['role']]) ?></td><td><?= $r['platform'] ?></td>
<td><?= $r['blocked']?'مسدود':($r['ready']?'متصل':'نیازمند ورود') ?></td>
<td><?php if ((int)explode('-',$key)[1]!==Auth::id()): ?>
<button class="btn btn-sm btn-outline-<?= $r['blocked']?'success':'danger' ?>" name="action" value="<?= $r['blocked']?'unblock':'block' ?>:<?= e($key) ?>"><?= $r['blocked']?'رفع مسدودی':'مسدود کردن' ?></button><?php endif; ?></td></tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="7">هنوز عضوی متصل نشده است.</td></tr><?php endif; ?>
</tbody></table></div></form>
