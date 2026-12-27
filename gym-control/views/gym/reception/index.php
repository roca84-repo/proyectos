<?php
App\Core\View::extend('layouts/app', ['title' => 'Recepción', 'breadcrumbs' => [['Recepción', null]]]);
$cfg = ['scanUrl' => url('/app/reception/scan'), 'searchUrl' => url('/app/reception/search'), 'memberUrl' => url('/app/reception/members/{id}'),
    'jsqrUrl' => asset('vendor/jsqr.min.js'), 'recent' => $recent];
?>
<div class="page-header"><div><h1 class="page-title">Recepción</h1>
  <p class="page-subtitle"><?= $branch ? 'Registrando accesos en ' . e($branch['name']) : 'Sin sucursal seleccionada' ?></p></div>
  <?php if ($branch): ?><a class="btn btn-secondary" href="<?= e(url('/app/reception/kiosk')) ?>"><?= icon('qr', 'h-4 w-4') ?> Pantalla de registro</a><?php endif ?></div>

<?php if (!$branch): ?>
  <?= ui_empty('Selecciona una sucursal', 'Elige la sucursal en la parte superior para registrar accesos.') ?>
<?php else: ?>
<div class="grid gap-6 lg:grid-cols-5" x-data="reception(<?= e(json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS)) ?>)">
  <div class="space-y-4 lg:col-span-2">
    <section class="card">
      <form x-on:submit.prevent="submitCode()">
        <label class="label" for="code">Código QR</label>
        <input id="code" x-ref="code" x-model="code" class="input font-mono" autocomplete="off" autofocus
          placeholder="Escanea con el lector o escribe el número de socio" aria-describedby="code-help">
        <p id="code-help" class="mt-1 text-xs text-slate-500">El lector USB escribe el código y presiona Enter solo. Un número de socio solo consulta, no registra entrada.</p>
        <div class="mt-3 flex flex-wrap gap-2">
          <button class="btn btn-primary" type="submit" x-bind:disabled="busy">Validar</button>
          <button class="btn btn-secondary" type="button" x-show="!camera" x-on:click="startCamera()"><?= icon('qr', 'h-4 w-4') ?> Usar cámara</button>
          <button class="btn btn-secondary" type="button" x-show="camera" x-cloak x-on:click="stopCamera()">Apagar cámara</button>
        </div>
      </form>
      <div x-show="camera" x-cloak class="mt-3 overflow-hidden rounded-xl bg-black">
        <video x-ref="video" class="aspect-video w-full object-cover" playsinline muted></video>
      </div>
    </section>

    <section class="card">
      <label class="label" for="q">Buscar socio</label>
      <input id="q" x-model="q" x-on:input.debounce.300ms="search()" class="input" placeholder="Nombre, teléfono o número" autocomplete="off">
      <ul class="mt-2 divide-y divide-slate-100" x-show="results.length" x-cloak>
        <template x-for="m in results" x-bind:key="m.id">
          <li><button type="button" class="w-full px-2 py-2 text-left hover:bg-slate-50" x-on:click="pick(m.id)">
            <span class="block text-sm font-medium" x-text="m.title"></span><span class="block text-xs text-slate-500" x-text="m.subtitle"></span></button></li>
        </template>
      </ul>
    </section>
  </div>

  <div class="space-y-4 lg:col-span-3">
    <div x-show="error" x-cloak class="alert alert-error" role="alert" x-text="error"></div>

    <section class="card min-h-64" aria-live="assertive">
      <template x-if="!result">
        <div class="grid h-56 place-items-center text-center text-slate-500"><div><?= icon('qr', 'mx-auto h-12 w-12 text-slate-300') ?><p class="mt-2">Esperando lectura…</p></div></div>
      </template>
      <template x-if="result">
        <div>
          <div class="flex items-center gap-4 rounded-xl p-4 text-white"
            x-bind:class="{ 'bg-green-600': result.color === 'green', 'bg-amber-500': result.color === 'yellow', 'bg-red-600': result.color === 'red' }">
            <div class="text-4xl font-bold" x-text="result.color === 'green' ? '✓' : (result.color === 'yellow' ? '!' : '✕')" aria-hidden="true"></div>
            <div><p class="text-xl font-semibold" x-text="result.label"></p>
              <p class="text-sm opacity-90" x-show="!result.recorded">Consulta: todavía no se registra la entrada.</p></div>
          </div>
          <ul class="mt-3 list-disc pl-5 text-sm text-slate-700"><template x-for="r in result.reasons"><li x-text="r"></li></template></ul>
          <template x-if="result.member">
            <div class="mt-4 flex items-start gap-4">
              <template x-if="result.member.photo"><img x-bind:src="result.member.photo" alt="Fotografía del socio" class="h-24 w-24 rounded-xl object-cover ring-1 ring-slate-200"></template>
              <template x-if="!result.member.photo"><div class="grid h-24 w-24 place-items-center rounded-xl bg-slate-100 text-slate-400"><?= icon('user', 'h-10 w-10') ?></div></template>
              <dl class="grid flex-1 grid-cols-2 gap-x-4 gap-y-1 text-sm">
                <dt class="col-span-2 text-lg font-semibold text-slate-900" x-text="'#' + result.member.number + ' ' + result.member.name"></dt>
                <dt class="text-slate-500">Estado</dt><dd x-text="result.member.status"></dd>
                <dt class="text-slate-500">Plan</dt><dd x-text="result.member.plan || '—'"></dd>
                <dt class="text-slate-500">Vigencia</dt><dd x-text="result.member.ends_on || '—'"></dd>
                <dt class="text-slate-500">Visitas restantes</dt><dd x-text="result.member.visits_left === null ? 'Ilimitadas' : result.member.visits_left"></dd>
                <dt class="text-slate-500">Saldo pendiente</dt><dd x-bind:class="result.member.balance > 0 ? 'font-semibold text-red-700' : ''" x-text="result.member.balance_text"></dd>
              </dl>
            </div>
          </template>
          <template x-if="result.member">
            <div class="mt-4 flex flex-wrap gap-2">
              <?php if (can('access.create')): ?>
              <button type="button" class="btn btn-primary" x-show="!result.recorded && result.color === 'green'" x-on:click="checkin()" x-bind:disabled="busy">Registrar entrada</button>
              <?php endif ?>
              <?php if (can('access.authorize')): ?>
              <button type="button" class="btn btn-secondary" x-show="result.color !== 'green'" x-on:click="authOpen = true">Autorizar acceso manual</button>
              <?php endif ?>
              <?php if (can('payments.create')): ?>
              <a class="btn btn-secondary" x-show="result.member.balance > 0" x-bind:href="'<?= e(url('/app/payments/create?member_id=')) ?>' + result.member.id">Cobrar</a>
              <?php endif ?>
              <a class="btn btn-secondary" x-bind:href="'<?= e(url('/app/members/')) ?>' + result.member.id" target="_blank" rel="noopener">Ver expediente</a>
            </div>
          </template>
          <?php if (can('access.authorize')): ?>
          <form class="mt-4 rounded-xl bg-slate-50 p-4" x-show="authOpen" x-cloak x-on:submit.prevent="authorize()">
            <label class="label" for="reason">Motivo de la autorización</label>
            <input id="reason" class="input" x-model="reason" maxlength="200" required placeholder="Ej. pagará hoy en la tarde, autorizó el gerente">
            <p class="mt-1 text-xs text-slate-500">Queda registrado en la bitácora con tu usuario.</p>
            <div class="mt-3 flex gap-2"><button class="btn btn-primary" type="submit" x-bind:disabled="busy">Autorizar</button>
              <button class="btn btn-secondary" type="button" x-on:click="authOpen = false">Cancelar</button></div>
          </form>
          <?php endif ?>
        </div>
      </template>
    </section>

    <section class="card p-0">
      <h2 class="card-title px-5 pt-5">Últimos accesos en esta sucursal</h2>
      <ul class="divide-y divide-slate-100 text-sm">
        <template x-for="(e, i) in recent" x-bind:key="i">
          <li class="flex items-center justify-between gap-3 px-5 py-2">
            <span><span class="font-mono text-xs text-slate-500" x-text="e.time"></span>
              <template x-if="e.url"><a class="ml-2 font-medium hover:underline" x-bind:href="e.url" x-text="e.name"></a></template>
              <template x-if="!e.url"><span class="ml-2 text-slate-500" x-text="e.name"></span></template>
              <span class="block truncate pl-12 text-xs text-slate-500" x-text="e.method + (e.reasons ? ' · ' + e.reasons : '')"></span></span>
            <span class="badge" x-bind:class="{ 'badge-green': e.result === 'granted', 'badge-blue': e.result === 'authorized', 'badge-gray': e.result === 'duplicate', 'badge-yellow': e.result === 'review', 'badge-red': e.result === 'denied' }" x-text="e.label"></span>
          </li>
        </template>
        <li class="px-5 py-6 text-center text-slate-500" x-show="!recent.length">Sin accesos todavía.</li>
      </ul>
    </section>
  </div>
</div>
<?php endif ?>
