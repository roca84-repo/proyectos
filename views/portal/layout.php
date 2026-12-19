<?php
/** @var array|null $l */
$title = $title ?? 'Mi gimnasio';
$nav = array_values(array_filter([['/portal', 'Inicio', 'home'], !empty($showQr) ? ['/portal/qr', 'Mi QR', 'qr'] : null, ['/portal/clases', 'Clases', 'calendar'],
    ['/portal/asistencias', 'Asistencias', 'door'], ['/portal/pagos', 'Pagos', 'receipt'], ['/portal/perfil', 'Perfil', 'user']]));
if (count($nav) > 5) {
    $nav = array_values(array_filter($nav, fn ($n) => $n[0] !== '/portal/asistencias'));
}
$appName = $l ? $l['org']['name'] : 'Mi gimnasio';
$installCfg = ['open' => !empty($install), 'appLink' => $l ? url('/portal/entrar?t=' . $l['token']) : null, 'name' => $appName];
?>
<!DOCTYPE html>
<html lang="es-MX" class="h-full bg-slate-100">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0f2557">
<meta name="portal-sw" content="<?= e(url('/portal/sw')) ?>" data-scope="<?= e(url('/portal')) ?>">
<link rel="manifest" href="<?= e(url('/portal/manifest')) ?>" crossorigin="use-credentials">
<link rel="icon" href="<?= e(url('/portal/icon?s=192')) ?>" type="image/png">
<link rel="apple-touch-icon" href="<?= e(url('/portal/icon?s=180')) ?>">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="<?= e(mb_substr($appName, 0, 20)) ?>">
<title><?= e($title) ?><?= $l ? ' · ' . e($l['org']['name']) : '' ?></title>
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<script defer src="<?= asset('app.js') ?>"></script>
<script defer src="<?= asset('vendor/alpine.min.js') ?>"></script>
</head>
<body class="min-h-full pb-24" x-data="installApp(<?= e(json_encode($installCfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS)) ?>)">
<header class="bg-brand-900 px-5 pb-6 pt-[max(1.25rem,env(safe-area-inset-top))] text-white">
  <p class="text-sm text-brand-200"><?= $l ? e($l['org']['name']) : 'GYM CONTROL' ?></p>
  <h1 class="text-2xl font-bold"><?= e($title) ?></h1>
</header>
<main class="mx-auto mt-4 max-w-lg space-y-4 px-4">
  <?php if ($flashOk): ?><div class="alert alert-success" role="status"><?= e($flashOk) ?></div><?php endif ?>
  <?php if ($flashErr): ?><div class="alert alert-error" role="alert"><?= e($flashErr) ?></div><?php endif ?>
  <?php if ($l): ?>
  <section class="card flex items-center gap-3" x-show="canOffer && !dismissed" x-cloak>
    <img src="<?= e(url('/portal/icon?s=192')) ?>" alt="" class="h-12 w-12 rounded-xl ring-1 ring-slate-200">
    <span class="flex-1"><span class="block font-semibold">Instala la app</span><span class="text-sm text-slate-500">Ábrela desde tu pantalla de inicio</span></span>
    <button type="button" class="btn btn-primary btn-sm" x-on:click="start()">Instalar</button>
    <button type="button" class="px-1 text-slate-400" x-on:click="dismiss()" aria-label="Ahora no">✕</button>
  </section>
  <?php endif ?>
  <?= App\Core\View::section('content') ?>
</main>

<?php if ($l): ?>
<div class="fixed inset-0 z-30 flex items-end justify-center bg-black/60 p-3 sm:items-center" x-show="sheet" x-cloak x-on:keydown.escape.window="sheet = false" x-transition.opacity>
  <div class="w-full max-w-md rounded-3xl bg-white p-6 text-slate-900 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="install-title">
    <div class="flex items-center gap-4">
      <img src="<?= e(url('/portal/icon?s=192')) ?>" alt="" class="h-16 w-16 rounded-2xl ring-1 ring-slate-200">
      <div><h2 id="install-title" class="text-xl font-bold">Instala <?= e($appName) ?></h2><p class="text-sm text-slate-500">Queda como una app en tu celular.</p></div>
    </div>
    <template x-if="platform === 'android' && deferred">
      <div class="mt-5"><button type="button" class="btn btn-primary w-full justify-center py-3 text-base" x-on:click="promptInstall()">Instalar app</button></div>
    </template>
    <template x-if="platform === 'ios'">
      <ol class="mt-5 space-y-3 text-sm">
        <li class="flex gap-3"><span class="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-brand-100 font-bold text-brand-800">1</span>
          <span>Toca el botón <strong>Compartir</strong> <svg class="inline h-5 w-5 align-text-bottom text-blue-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3v12M8 7l4-4 4 4M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"/></svg> en la barra de Safari.</span></li>
        <li class="flex gap-3"><span class="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-brand-100 font-bold text-brand-800">2</span>
          <span>Elige <strong>«Agregar a inicio»</strong> (desliza hacia abajo si no lo ves).</span></li>
        <li class="flex gap-3"><span class="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-brand-100 font-bold text-brand-800">3</span>
          <span>Toca <strong>Agregar</strong>. Listo: abre <?= e($appName) ?> desde tu pantalla de inicio.</span></li>
        <li class="rounded-xl bg-amber-50 p-3 text-amber-800" x-show="!safari">Si abriste el enlace desde WhatsApp, primero toca <strong>⋯</strong> o el ícono de brújula y elige <strong>«Abrir en Safari»</strong>.</li>
      </ol>
    </template>
    <template x-if="platform === 'android' && !deferred">
      <ol class="mt-5 space-y-3 text-sm">
        <li class="flex gap-3"><span class="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-brand-100 font-bold text-brand-800">1</span><span>Toca el menú <strong>⋮</strong> de Chrome (arriba a la derecha).</span></li>
        <li class="flex gap-3"><span class="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-brand-100 font-bold text-brand-800">2</span><span>Elige <strong>«Instalar app»</strong> o <strong>«Agregar a la pantalla principal»</strong>.</span></li>
        <li class="rounded-xl bg-amber-50 p-3 text-amber-800">Si abriste el enlace desde WhatsApp, primero toca <strong>⋮</strong> y elige <strong>«Abrir en Chrome»</strong>.</li>
      </ol>
    </template>
    <template x-if="platform === 'other'">
      <p class="mt-5 text-sm text-slate-600">Abre este enlace en tu celular y agrégalo a tu pantalla de inicio desde el menú del navegador.</p>
    </template>
    <button type="button" class="mt-5 w-full py-2 text-sm font-medium text-slate-500" x-on:click="later()">Ahora no</button>
  </div>
</div>
<?php endif ?>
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
