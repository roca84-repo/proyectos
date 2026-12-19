<?php
/** @var array $k */
$q = 'k=' . rawurlencode($token);
$accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $k['accent_color']) ? $k['accent_color'] : '#f97316';
$cfg = ['codeUrl' => url('/registro/code?' . $q), 'eventsUrl' => url('/registro/events?' . $q), 'checkinUrl' => url('/registro/checkin'),
    'token' => $token, 'lastId' => $last_id, 'period' => (int) $k['qr_seconds']];
$bg = $k['background_path'] ? url('/registro/media?' . $q . '&f=bg') : null;
?>
<!DOCTYPE html>
<html lang="es-MX" class="h-full">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<meta name="theme-color" content="#0b1020">
<title>Registro de entrada · <?= e($k['org']['name']) ?></title>
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<script defer src="<?= asset('app.js') ?>"></script>
<script defer src="<?= asset('vendor/alpine.min.js') ?>"></script>
<style>
  <?php /* Dentro de <style> no se decodifican entidades HTML: el color ya está validado (#rrggbb) y la dirección solo lleva caracteres seguros. */ ?>
  .k-accent { background-color: <?= $accent ?>; }
  .k-ring:focus-visible { outline: 3px solid <?= $accent ?>; outline-offset: 2px; }
  <?php if ($bg): ?>.k-bg { background-image: linear-gradient(rgba(8,11,24,.72), rgba(8,11,24,.86)), url("<?= str_replace(['"', "\\", '<', '>'], '', $bg) ?>"); background-size: cover; background-position: center; }<?php endif ?>
</style>
</head>
<body class="h-full select-none overflow-hidden bg-[#0b1020] text-white">
<main class="k-bg flex h-full flex-col" x-data="kiosk(<?= e(json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS)) ?>)">
  <header class="flex items-center justify-between gap-4 px-6 pt-6 lg:px-10">
    <div class="flex items-center gap-4">
      <?php if ($k['org']['logo_path']): ?>
        <img src="<?= e(url('/registro/media?' . $q . '&f=logo')) ?>" alt="" class="h-16 w-16 rounded-xl bg-white object-contain p-1 lg:h-20 lg:w-20">
      <?php endif ?>
      <div><p class="text-2xl font-bold lg:text-3xl"><?= e($k['org']['name']) ?></p><p class="text-sm text-slate-400"><?= e($k['branch_name']) ?></p></div>
    </div>
    <div class="flex gap-1 rounded-2xl border border-white/10 bg-white/5 p-1.5 text-sm font-semibold">
      <button type="button" class="k-ring rounded-xl px-4 py-2 hover:bg-white/10" x-on:click="fullscreen()" x-text="full ? 'Salir de pantalla completa' : 'Pantalla completa'">Pantalla completa</button>
      <a class="k-ring rounded-xl px-4 py-2 hover:bg-white/10" href="<?= e(url('/app/reception')) ?>">Volver al mostrador</a>
    </div>
  </header>

  <div class="flex flex-1 items-center justify-center px-6 py-6 lg:px-10">
    <div class="grid w-full max-w-6xl items-center gap-10 lg:grid-cols-2">
      <div class="mx-auto w-full max-w-[min(70vh,34rem)]">
        <div class="rounded-[2rem] bg-white p-6 shadow-2xl lg:p-10">
          <div class="aspect-square w-full text-slate-900" x-html="svg" role="img" aria-label="Código QR para registrar tu entrada"></div>
        </div>
        <div class="mt-5 h-2 overflow-hidden rounded-full bg-white/10" aria-hidden="true">
          <div class="k-accent h-full rounded-full transition-[width] duration-200 ease-linear" x-bind:style="'width:' + (left / period * 100) + '%'"></div>
        </div>
        <p class="mt-3 text-center text-sm text-slate-400">El código cambia cada <?= (int) $k['qr_seconds'] ?> segundos</p>
      </div>
      <div class="text-center lg:text-left">
        <h1 class="text-5xl font-black leading-tight tracking-tight lg:text-7xl"><?= e($k['title'] ?: 'Registra tu entrada') ?></h1>
        <p class="mt-4 text-xl text-slate-300 lg:text-2xl"><?= e($k['subtitle'] ?: 'Abre la cámara de tu teléfono y apunta al código.') ?></p>
        <?php if ($k['allow_phone']): ?>
          <button type="button" class="k-accent k-ring mt-10 rounded-2xl px-8 py-5 text-xl font-bold text-white shadow-lg hover:brightness-110" x-on:click="openPad()">¿Sin celular? Escribe tu teléfono</button>
        <?php endif ?>
        <p class="mt-6 text-sm text-amber-300" x-show="offline" x-cloak role="status">Sin conexión con el servidor. Reintentando…</p>
        <p class="mt-6 text-sm text-red-300" x-show="msg && !keypad" x-cloak x-text="msg"></p>
      </div>
    </div>
  </div>

  <?php if ($k['allow_phone']): ?>
  <div class="fixed inset-0 z-20 flex items-center justify-center bg-black/70 p-4" x-show="keypad" x-cloak x-on:keydown.escape.window="closePad()">
    <div class="w-full max-w-md rounded-3xl bg-white p-6 text-slate-900 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="pad-title">
      <div class="flex items-center justify-between"><h2 id="pad-title" class="text-xl font-bold">Escribe tu teléfono</h2>
        <button type="button" class="k-ring rounded-lg px-3 py-1 text-slate-500 hover:bg-slate-100" x-on:click="closePad()" aria-label="Cerrar">✕</button></div>
      <template x-if="!choices.length">
        <div>
          <p class="mt-4 rounded-2xl bg-slate-100 py-4 text-center font-mono text-3xl tracking-widest" x-text="phoneText" aria-live="polite"></p>
          <p class="mt-2 min-h-5 text-center text-sm text-red-600" x-text="msg"></p>
          <div class="mt-2 grid grid-cols-3 gap-3">
            <template x-for="n in ['1','2','3','4','5','6','7','8','9']"><button type="button" class="k-ring rounded-2xl bg-slate-100 py-5 text-2xl font-bold hover:bg-slate-200 active:scale-95" x-on:click="press(n)" x-text="n"></button></template>
            <button type="button" class="k-ring rounded-2xl bg-slate-100 py-5 text-lg font-semibold hover:bg-slate-200" x-on:click="back()" aria-label="Borrar">⌫</button>
            <button type="button" class="k-ring rounded-2xl bg-slate-100 py-5 text-2xl font-bold hover:bg-slate-200 active:scale-95" x-on:click="press('0')">0</button>
            <button type="button" class="k-accent k-ring rounded-2xl py-5 text-lg font-bold text-white disabled:opacity-50" x-on:click="send()" x-bind:disabled="busy || phone.length !== 10">Entrar</button>
          </div>
        </div>
      </template>
      <template x-if="choices.length">
        <div class="mt-4 space-y-2"><p class="text-slate-600">Ese teléfono es de varias personas. ¿Quién eres?</p>
          <template x-for="c in choices" x-bind:key="c.id"><button type="button" class="k-ring w-full rounded-2xl bg-slate-100 px-5 py-4 text-left text-lg font-semibold hover:bg-slate-200" x-on:click="send(c.id)" x-text="c.name"></button></template>
        </div>
      </template>
    </div>
  </div>
  <?php endif ?>

  <div class="fixed inset-0 z-30 flex items-center justify-center p-6" x-show="overlay" x-cloak x-transition.opacity x-on:click="overlay = null" aria-live="assertive">
    <template x-if="overlay">
      <div class="w-full max-w-3xl rounded-[2rem] p-10 text-center text-white shadow-2xl"
        x-bind:class="{ 'bg-green-600': overlay.color === 'green', 'bg-amber-500': overlay.color === 'yellow', 'bg-red-600': overlay.color === 'red' }">
        <p class="text-8xl font-black" x-text="overlay.color === 'green' ? '✓' : '!'" aria-hidden="true"></p>
        <p class="mt-4 text-6xl font-black" x-show="overlay.name" x-text="overlay.name"></p>
        <p class="mt-3 text-4xl font-bold" x-text="overlay.label"></p>
        <p class="mt-4 text-2xl opacity-90" x-text="(overlay.reasons || []).join(' · ')"></p>
      </div>
    </template>
  </div>
</main>
</body>
</html>
