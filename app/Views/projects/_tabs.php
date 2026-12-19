<?php use App\Core\Auth; $t = $tab ?? ''; $tabs = [
  '' => ['شناسنامه', 'projects/' . $p['id']],
  'documents' => ['مدارک و MDL', 'projects/' . $p['id'] . '/documents'],
  'progress' => ['گزارش پیشرفت و اسناد', 'projects/' . $p['id'] . '/progress'],
  'schedule' => ['برنامه زمان‌بندی و انحراف', 'projects/' . $p['id'] . '/schedule'],
  'visits' => ['بازدیدها', 'projects/' . $p['id'] . '/visits'],
  'gallery' => ['گالری عکس و فیلم', 'projects/' . $p['id'] . '/gallery'],
  'satellite' => ['تصاویر ماهواره‌ای', 'projects/' . $p['id'] . '/satellite'],
  'reports' => ['گزارش‌ها', 'reports?project=' . $p['id']],
]; ?>
<?php if (empty($noTitle)): ?><div class="d-flex flex-wrap align-items-center gap-2 mb-2">
  <h1 class="h5 mb-0 me-2"><?= e($p['name']) ?></h1><span class="text-muted small" dir="ltr"><?= e($p['code']) ?></span>
</div><?php endif; ?>
<ul class="nav nav-tabs mb-3 small flex-nowrap overflow-auto">
  <?php foreach ($tabs as $k => [$label, $href]): ?>
    <li class="nav-item"><a class="nav-link text-nowrap<?= $t === $k ? ' active' : '' ?>" href="<?= url($href) ?>"><?= e($label) ?></a></li>
  <?php endforeach; ?>
</ul>
