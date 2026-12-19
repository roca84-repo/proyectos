<?php $status = session()->getFlash('status'); ?>
<!DOCTYPE html>
<html lang="es-MX" class="h-full">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(($title ?? '') ? $title . ' · ' : '') ?><?= e(app()->config('name')) ?></title>
<link rel="icon" href="<?= e(url("favicon.svg")) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<script defer src="<?= asset('app.js') ?>"></script>
</head>
<body class="min-h-full bg-gradient-to-br from-brand-950 via-brand-900 to-brand-700">
<main class="flex min-h-screen items-center justify-center p-4">
  <div class="w-full max-w-md">
    <div class="mb-8 flex items-center justify-center gap-3 text-white">
      <div class="grid h-11 w-11 place-items-center rounded-xl bg-brand-500 font-bold">GC</div>
      <span class="text-xl font-semibold tracking-wide"><?= e(app()->config('name')) ?></span>
    </div>
    <div class="rounded-2xl bg-white p-8 shadow-2xl">
      <?php if ($status): ?><div class="alert alert-<?= e($status['type']) ?> mb-5" role="status"><?= e($status['message']) ?></div><?php endif ?>
      <?= App\Core\View::section('content') ?>
    </div>
    <p class="mt-6 text-center text-xs text-blue-200">Administración de gimnasios, estudios y boxes</p>
  </div>
</main>
</body>
</html>
