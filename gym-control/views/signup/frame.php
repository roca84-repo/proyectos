<?php
/** Marco del pre-registro público (sin menú). */
$org = $org ?? null;
?><!DOCTYPE html>
<html lang="es-MX" class="h-full bg-slate-100">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0f2557">
<title><?= e($title ?? 'Registro') ?><?= $org ? ' · ' . e($org['name']) : '' ?></title>
<?php if ($org && !empty($key)):
  $ogTitle = 'Regístrate en ' . $org['name'];
  $ogDesc = 'Date de alta como socio de ' . $org['name'] . ' desde tu celular' . (!empty($org['signup_id_scan']) ? '. Toma una foto de tu INE y llenamos tus datos; ' : ' en 2 minutos; ') . 'en recepción confirmamos tu alta.';
  $ogImg = url('/alta/' . $key . '/og.png?v=' . App\Http\Controllers\Api\SignupController::ogVersion($org)); ?>
<meta name="description" content="<?= e($ogDesc) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= e($org['name']) ?>">
<meta property="og:locale" content="es_MX">
<meta property="og:title" content="<?= e($ogTitle) ?>">
<meta property="og:description" content="<?= e($ogDesc) ?>">
<meta property="og:url" content="<?= e(url('/alta/' . $key)) ?>">
<meta property="og:image" content="<?= e($ogImg) ?>">
<meta property="og:image:type" content="image/png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="<?= e($org['name']) ?> · Registro en línea">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= e($ogTitle) ?>">
<meta name="twitter:description" content="<?= e($ogDesc) ?>">
<meta name="twitter:image" content="<?= e($ogImg) ?>">
<?php endif ?>
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<script defer src="<?= asset('app.js') ?>"></script>
<script defer src="<?= asset('vendor/alpine.min.js') ?>"></script>
</head>
<body class="min-h-full">
<header class="bg-brand-950 px-4 pb-16 pt-8 text-white">
  <div class="mx-auto flex max-w-lg items-center gap-3">
    <?php if ($org && $org['logo_path'] && !empty($key)): ?>
      <img src="<?= e(url('/alta/' . $key . '/logo')) ?>" alt="" class="h-12 w-12 rounded-xl bg-white object-contain p-1">
    <?php else: ?>
      <div class="grid h-12 w-12 place-items-center rounded-xl bg-white/10 text-lg font-bold"><?= e(mb_strtoupper(mb_substr($org['name'] ?? 'G', 0, 1))) ?></div>
    <?php endif ?>
    <div><p class="text-lg font-semibold leading-tight"><?= e($org['name'] ?? 'Tu gimnasio') ?></p><p class="text-sm text-blue-200">Registro de nuevo socio</p></div>
  </div>
</header>
<main class="mx-auto -mt-10 max-w-lg px-4 pb-10">
  <?= App\Core\View::section('content') ?>
</main>
</body>
</html>
