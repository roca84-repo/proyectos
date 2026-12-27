<!DOCTYPE html>
<html lang="es-MX">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= (int) $status ?> · <?= e($title) ?></title>
<link rel="stylesheet" href="<?= asset('app.css') ?>"></head>
<body class="grid min-h-screen place-items-center bg-slate-50 p-6">
<div class="max-w-md text-center">
  <p class="text-5xl font-bold text-brand-800"><?= (int) $status ?></p>
  <h1 class="mt-3 text-xl font-semibold text-slate-900"><?= e($title) ?></h1>
  <?php if ($message): ?><p class="mt-2 text-sm text-slate-600"><?= e($message) ?></p><?php endif ?>
  <a href="<?= e(url('/')) ?>" class="btn btn-primary mt-6">Ir al inicio</a>
</div>
</body>
</html>
