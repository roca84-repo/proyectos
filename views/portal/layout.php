<?php
/** @var array|null $l */
$title = $title ?? 'Mi gimnasio';
$nav = [['/portal', 'Inicio', 'home'], ['/portal/qr', 'Mi QR', 'qr'], ['/portal/clases', 'Clases', 'calendar'], ['/portal/pagos', 'Pagos', 'receipt'], ['/portal/perfil', 'Perfil', 'user']];
?>
<!DOCTYPE html>
<html lang="es-MX" class="h-full bg-slate-100">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0f2557">
<meta name="portal-sw" content="<?= e(url('/portal/sw')) ?>" data-scope="<?= e(url('/portal')) ?>">
<link rel="manifest" href="<?= e(url('/portal/manifest')) ?>">
<link rel="icon" href="<?= e(url('portal-icon.svg')) ?>" type="image/svg+xml">
<link rel="apple-touch-icon" href="<?= e(url('portal-icon.svg')) ?>">
<title><?= e($title) ?><?= $l ? ' · ' . e($l['org']['name']) : '' ?></title>
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<script defer src="<?= asset('app.js') ?>"></script>
<script defer src="<?= asset('vendor/alpine.min.js') ?>"></script>
</head>
<body class="min-h-full pb-24">
<header class="bg-brand-900 px-5 pb-6 pt-[max(1.25rem,env(safe-area-inset-top))] text-white">
  <p class="text-sm text-brand-200"><?= $l ? e($l['org']['name']) : 'GYM CONTROL' ?></p>
  <h1 class="text-2xl font-bold"><?= e($title) ?></h1>
</header>
<main class="mx-auto mt-4 max-w-lg space-y-4 px-4">
  <?php if ($flashOk): ?><div class="alert alert-success" role="status"><?= e($flashOk) ?></div><?php endif ?>
  <?php if ($flashErr): ?><div class="alert alert-error" role="alert"><?= e($flashErr) ?></div><?php endif ?>
  <?= App\Core\View::section('content') ?>
</main>
<?php if ($l): ?>
<nav class="fixed inset-x-0 bottom-0 z-10 border-t border-slate-200 bg-white pb-[env(safe-area-inset-bottom)]" aria-label="Menú del portal">
  <ul class="mx-auto grid max-w-lg grid-cols-5">
    <?php foreach ($nav as [$href, $label, $ic]): $on = $path === $href || ($href !== '/portal' && str_starts_with($path, $href)); ?>
      <li><a href="<?= e(url($href)) ?>" class="flex flex-col items-center gap-0.5 py-2 text-xs <?= $on ? 'font-semibold text-brand-700' : 'text-slate-500' ?>" <?= $on ? 'aria-current="page"' : '' ?>>
        <?= icon($ic, 'h-6 w-6') ?><?= e($label) ?></a></li>
    <?php endforeach ?>
  </ul>
</nav>
<?php endif ?>
</body>
</html>
