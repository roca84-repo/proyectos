<?php /** @var array $l */ $codeUrl = url('/credencial/code?t=' . $token); ?>
<!DOCTYPE html>
<html lang="es-MX">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0f2557">
<title>Credencial · <?= e($l['org_name']) ?></title>
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<script defer src="<?= asset('app.js') ?>"></script>
<script defer src="<?= asset('vendor/alpine.min.js') ?>"></script>
</head>
<body class="min-h-screen bg-gradient-to-br from-brand-950 via-brand-900 to-brand-700">
<main class="mx-auto flex min-h-screen max-w-sm flex-col justify-center p-4" x-data="credential(<?= e(json_encode(['codeUrl' => $codeUrl], JSON_UNESCAPED_SLASHES)) ?>)">
  <div class="rounded-3xl bg-white p-6 text-center shadow-2xl">
    <p class="text-sm font-semibold uppercase tracking-wide text-brand-700"><?= e($l['org_name']) ?></p>
    <h1 class="mt-1 text-2xl font-bold text-slate-900"><?= e($l['first_name']) ?></h1>
    <p class="text-sm text-slate-500">Socio #<?= (int) $l['member_number'] ?></p>
    <div class="mx-auto mt-5 aspect-square w-full max-w-72 rounded-2xl bg-white p-2 ring-1 ring-slate-200" x-html="svg" role="img" aria-label="Código QR de acceso"></div>
    <p class="mt-3 text-sm text-slate-600" x-show="!error && left > 0">Se actualiza solo · <span x-text="left"></span> s</p>
    <p class="mt-3 text-sm font-medium text-red-700" x-show="error" x-cloak x-text="error"></p>
    <button type="button" class="btn btn-secondary mt-3" x-on:click="refresh()">Actualizar código</button>
    <p class="mt-5 text-xs text-slate-500">Muestra este código en recepción. No compartas este enlace: es personal. Una captura de pantalla no sirve porque el código vence en segundos.</p>
  </div>
</main>
</body>
</html>
