<?php
/** Marco de la liga de pago (página pública, sin menú). */
$org = $l['org'] ?? null;
?><!DOCTYPE html>
<html lang="es-MX" class="h-full bg-slate-100">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0f2557">
<title><?= e($title ?? 'Pagar') ?><?= $org ? ' · ' . e($org['name']) : '' ?></title>
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<script defer src="<?= asset('app.js') ?>"></script>
<script defer src="<?= asset('vendor/alpine.min.js') ?>"></script>
</head>
<body class="min-h-full">
<header class="bg-brand-950 px-4 pb-16 pt-8 text-white">
  <div class="mx-auto flex max-w-md items-center gap-3">
    <div class="grid h-11 w-11 place-items-center rounded-xl bg-white/10 text-lg font-bold"><?= e(mb_strtoupper(mb_substr($org['name'] ?? 'G', 0, 1))) ?></div>
    <div><p class="text-lg font-semibold leading-tight"><?= e($org['name'] ?? 'Tu gimnasio') ?></p><p class="text-sm text-blue-200">Pago de membresía</p></div>
  </div>
</header>
<main class="mx-auto -mt-10 max-w-md px-4 pb-10">
  <?= App\Core\View::section('content') ?>
  <p class="mt-6 text-center text-xs text-slate-500">El pago se procesa de forma segura en Mercado Pago. <?= e($org['name'] ?? '') ?> nunca ve los datos de tu tarjeta.</p>
</main>
</body>
</html>
