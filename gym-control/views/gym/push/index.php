<?php
App\Core\View::extend('layouts/app', ['title' => 'Avisos en Windows', 'breadcrumbs' => [['Avisos en Windows', null]]]);
$ua = function (?string $u): string {
    $u = (string) $u;
    $b = str_contains($u, 'Edg/') ? 'Edge' : (str_contains($u, 'Chrome/') ? 'Chrome' : (str_contains($u, 'Firefox/') ? 'Firefox' : (str_contains($u, 'Safari/') ? 'Safari' : 'Navegador')));
    $o = str_contains($u, 'Windows') ? 'Windows' : (str_contains($u, 'Android') ? 'Android' : (str_contains($u, 'Mac OS') ? 'Mac' : (str_contains($u, 'iPhone') ? 'iPhone' : 'otro sistema')));
    return "$b en $o";
};
$canEdit = can('settings.update');
?>
<div class="page-header">
  <div><h1 class="page-title">Avisos en Windows</h1>
  <p class="page-subtitle">Recibe en la esquina de la pantalla (o en el celular) las mensualidades por vencer, los cumpleaños del día y los mensajes nuevos de WhatsApp, aunque GYM CONTROL esté cerrado.</p></div>
</div>

<div class="grid gap-4 lg:grid-cols-2">
  <section class="card" x-data="pushSetup(<?= e(json_encode(['key' => $key, 'sw' => url('/sw-avisos.js'), 'subscribe' => url('/app/push/subscribe'),
      'unsubscribe' => url('/app/push/unsubscribe'), 'test' => url('/app/push/test')], JSON_UNESCAPED_SLASHES)) ?>)">
    <h2 class="text-base font-semibold text-slate-900">Este equipo</h2>
    <template x-if="!supported">
      <p class="mt-2 text-sm text-slate-600">Este navegador no admite avisos. Usa Google Chrome o Microsoft Edge en Windows.</p>
    </template>
    <template x-if="supported">
      <div class="mt-2 space-y-3">
        <p class="text-sm" :class="subscribed ? 'text-green-700' : 'text-slate-600'"
           x-text="subscribed ? 'Avisos activos en este equipo.' : (permission === 'denied' ? 'El navegador tiene bloqueados los avisos de este sitio.' : 'Este equipo todavía no recibe avisos.')"></p>
        <div class="flex flex-wrap gap-2">
          <button type="button" class="btn btn-primary" x-show="!subscribed" @click="enable()" :disabled="busy">Activar avisos en este equipo</button>
          <button type="button" class="btn btn-secondary" x-show="subscribed" @click="test()" :disabled="busy">Enviar aviso de prueba</button>
          <button type="button" class="btn btn-secondary" x-show="subscribed" @click="disable()" :disabled="busy">Desactivar en este equipo</button>
        </div>
        <p class="text-sm text-green-700" x-show="msg" x-text="msg" role="status"></p>
        <p class="text-sm text-red-700" x-show="err" x-text="err" role="alert"></p>
        <p class="text-sm text-slate-600" x-show="permission === 'denied'">Para desbloquearlos: haz clic en el candado junto a la dirección › Notificaciones › Permitir, y recarga la página.</p>
      </div>
    </template>
    <div class="mt-4 rounded-lg bg-slate-50 p-3 text-xs text-slate-600">
      <p class="font-medium text-slate-700">Para que lleguen con la página cerrada</p>
      <p class="mt-1">El navegador debe seguir funcionando en segundo plano. En Chrome: Configuración › Sistema › «Seguir ejecutando aplicaciones en segundo plano al cerrar Google Chrome». En Edge: Configuración › Sistema y rendimiento › «Continuar ejecutando extensiones y aplicaciones en segundo plano». Si el navegador está totalmente cerrado o el equipo apagado, el aviso aparece al volver a abrirlo (hasta un día después).</p>
      <p class="mt-1">Revisa también que Windows no tenga activado «No molestar» (Configuración › Sistema › Notificaciones).</p>
    </div>
  </section>

  <section class="card">
    <h2 class="text-base font-semibold text-slate-900">Qué avisar</h2>
    <form method="post" action="<?= e(url('/app/push/settings')) ?>" class="mt-3 space-y-3">
      <?= csrf_field() ?>
      <fieldset <?= $canEdit ? '' : 'disabled' ?> class="space-y-3">
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?>> Enviar el resumen todos los días</label>
        <div class="flex flex-wrap items-center gap-2 text-sm">
          <label for="hour">A partir de las</label>
          <select id="hour" name="hour" class="input w-auto">
            <?php for ($h = 5; $h <= 22; $h++): ?><option value="<?= $h ?>" <?= (int) $cfg['hour'] === $h ? 'selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option><?php endfor ?>
          </select>
          <span>(hora del gimnasio)</span>
        </div>
        <label class="flex flex-wrap items-center gap-2 text-sm"><input type="checkbox" name="expiring" value="1" <?= $cfg['expiring'] ? 'checked' : '' ?>>
          Mensualidades que vencen hoy y en los próximos
          <input type="number" name="days" min="0" max="15" value="<?= (int) $cfg['days'] ?>" class="input w-20" aria-label="Días"> días</label>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="birthdays" value="1" <?= $cfg['birthdays'] ? 'checked' : '' ?>> Cumpleaños del día</label>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="inbox" value="1" <?= $cfg['inbox'] ? 'checked' : '' ?>> Mensajes nuevos de WhatsApp, al instante (a quien puede ver la Bandeja)</label>
      </fieldset>
      <?php if ($canEdit): ?><button class="btn btn-primary">Guardar</button><?php else: ?><p class="text-xs text-slate-500">Solo quien puede cambiar la configuración del gimnasio edita estos ajustes.</p><?php endif ?>
      <p class="text-xs text-slate-500">El aviso dice quiénes son; al hacer clic se abre «Avisos WhatsApp» con la lista para escribirles. Llega a todos los equipos donde el personal haya activado los avisos.<?php if ($cfg['last_digest']): ?> Último resumen: <?= e(local_date($cfg['last_digest'])) ?>.<?php endif ?></p>
    </form>
  </section>
</div>

<?php if ($devices): ?>
<section class="card mt-4">
  <h2 class="text-base font-semibold text-slate-900">Tus equipos con avisos</h2>
  <ul class="mt-2 divide-y divide-slate-100 text-sm">
    <?php foreach ($devices as $d): ?>
      <li class="flex flex-wrap items-center justify-between gap-2 py-2">
        <span><?= e($ua($d['user_agent'])) ?> · desde <?= e(local_dt($d['created_at'], 'd/m/Y')) ?>
          <?php if ($d['last_error']): ?><span class="text-red-700"> · último intento falló</span><?php elseif ($d['last_success_at']): ?><span class="text-slate-500"> · último aviso <?= e(local_dt($d['last_success_at'], 'd/m H:i')) ?></span><?php endif ?></span>
        <form method="post" action="<?= e(url('/app/push/devices/' . (int) $d['id'] . '/delete')) ?>"><?= csrf_field() ?><button class="link text-sm">Quitar</button></form>
      </li>
    <?php endforeach ?>
  </ul>
</section>
<?php endif ?>
