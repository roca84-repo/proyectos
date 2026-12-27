<?php
$org = $k['org'] ?? null;
$accent = ($k['accent_color'] ?? null) ?: '#f97316';
$colors = ['green' => 'bg-green-600', 'yellow' => 'bg-amber-500', 'red' => 'bg-red-600'];
?>
<!DOCTYPE html>
<html lang="es-MX">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0b1020">
<title>Registro de entrada<?= $org ? ' · ' . e($org['name']) : '' ?></title>
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<style>.k-accent{background-color:<?= preg_match('/^#[0-9a-fA-F]{6}$/', $accent) ? $accent : '#f97316' ?>}</style>
</head>
<body class="min-h-screen bg-[#0b1020] text-white">
<main class="mx-auto flex min-h-screen max-w-md flex-col justify-center p-5">
  <?php if ($org): ?><p class="mb-4 text-center text-lg font-bold"><?= e($org['name']) ?> <span class="block text-sm font-normal text-slate-400"><?= e($k['branch_name']) ?></span></p><?php endif ?>
  <div class="rounded-3xl bg-white p-6 text-slate-900 shadow-2xl">
  <?php if (!empty($error)): ?>
    <p class="text-5xl" aria-hidden="true">⏱</p>
    <h1 class="mt-3 text-2xl font-bold">No se pudo registrar</h1>
    <p class="mt-2 text-slate-600"><?= e($error) ?></p>

  <?php elseif (!empty($result)): ?>
    <div class="rounded-2xl p-6 text-center text-white <?= $colors[$result['color']] ?>">
      <p class="text-6xl font-black" aria-hidden="true"><?= $result['color'] === 'green' ? '✓' : '!' ?></p>
      <?php if ($result['name']): ?><p class="mt-2 text-3xl font-black"><?= e($result['name']) ?></p><?php endif ?>
      <p class="mt-1 text-xl font-semibold"><?= e($result['color'] === 'green' ? ($result['result'] === 'duplicate' ? 'Tu entrada ya estaba registrada' : '¡Entrada registrada!') : 'Pasa a recepción') ?></p>
    </div>
    <ul class="mt-4 space-y-1 text-slate-700"><?php foreach ($result['reasons'] as $why): ?><li>• <?= e($why) ?></li><?php endforeach ?></ul>
    <?php if (!empty($just_linked)): ?>
      <p class="mt-4 rounded-xl bg-green-50 p-3 text-sm text-green-800">Listo: este teléfono quedó asociado a tu cuenta. La próxima vez solo escanea el código de la pantalla.</p>
    <?php endif ?>
    <p class="mt-4 text-sm text-slate-500">Ya puedes cerrar esta página.</p>
    <?php if (!empty($linked)): ?>
      <form method="post" action="<?= e(url('/entrada')) ?>" class="mt-4 border-t border-slate-100 pt-3">
        <input type="hidden" name="pass" value="<?= e($pass) ?>"><input type="hidden" name="mode" value="forget">
        <button class="text-sm font-medium text-slate-500 underline">¿No eres <?= e($result['name']) ?>? Usar este teléfono con otro número</button>
      </form>
    <?php endif ?>

  <?php elseif (!empty($choose)): ?>
    <h1 class="text-2xl font-bold">¿Quién eres?</h1>
    <p class="mt-1 text-slate-600">Ese teléfono está registrado para varias personas.</p>
    <div class="mt-4 space-y-2">
      <?php foreach ($choose as $c): ?>
      <form method="post" action="<?= e(url('/entrada')) ?>">
        <input type="hidden" name="pass" value="<?= e($pass) ?>"><input type="hidden" name="phone" value="<?= e($phone) ?>"><input type="hidden" name="member_id" value="<?= (int) $c['id'] ?>">
        <button class="w-full rounded-2xl bg-slate-100 px-5 py-4 text-left text-lg font-semibold hover:bg-slate-200"><?= e($c['name']) ?></button>
      </form>
      <?php endforeach ?>
    </div>

  <?php else: ?>
    <h1 class="text-2xl font-bold">Registra tu entrada</h1>
    <?php if (!empty($form_error)): ?><p class="mt-3 rounded-xl bg-red-50 p-3 text-sm text-red-700" role="alert"><?= e($form_error) ?></p><?php endif ?>
    <?php if (!empty($forgotten)): ?><p class="mt-3 rounded-xl bg-slate-100 p-3 text-sm text-slate-700">Este teléfono ya no está asociado. Escribe tu número para registrarte.</p><?php endif ?>
    <p class="mt-1 text-slate-600"><?= $allow_phone ? 'Escribe el teléfono que registraste en el gimnasio. Solo se pide la primera vez: después basta con escanear.' : 'Abre primero tu credencial digital en este teléfono (te la envían de recepción) y vuelve a escanear.' ?></p>
    <?php if ($allow_phone): ?>
      <form method="post" action="<?= e(url('/entrada')) ?>" class="mt-3">
        <input type="hidden" name="pass" value="<?= e($pass) ?>">
        <label class="sr-only" for="phone">Teléfono a 10 dígitos</label>
        <input id="phone" name="phone" class="input py-4 text-center font-mono text-2xl tracking-widest" inputmode="numeric" autocomplete="tel-national"
          pattern="[0-9 ]{10,14}" maxlength="14" required placeholder="10 dígitos" autofocus>
        <button class="k-accent text-white mt-3 w-full rounded-2xl px-5 py-4 text-lg font-bold">Registrar entrada</button>
      </form>
    <?php endif ?>
  <?php endif ?>
  </div>
</main>
</body>
</html>
