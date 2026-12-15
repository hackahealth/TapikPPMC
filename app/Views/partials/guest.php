<!doctype html>
<html lang="fa" dir="rtl">
<head><?= App\Core\View::partial('partials/head', ['title' => $title ?? '']) ?></head>
<body class="guest-bg d-flex flex-column min-vh-100">
<main class="flex-grow-1 d-flex align-items-center justify-content-center p-3">
  <div class="w-100" style="max-width:420px">
  <?php foreach (take_flashes() as [$type, $msg]): ?>
    <div class="alert alert-<?= e($type) ?>"><?= e($msg) ?></div>
  <?php endforeach; ?>
  <?= $content ?>
  </div>
</main>
<footer class="text-center text-white-50 small py-3">طراحی و توسعه: یعقوب طیبی</footer>
</body>
</html>
