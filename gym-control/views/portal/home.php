<?php
App\Core\View::extend('portal/layout', ['title' => 'Hola, ' . $l['member']['first_name']]);
$tz = new DateTimeZone($l['org']['timezone']);
?>
<section class="card">
  <div class="flex items-start justify-between gap-3">
    <div><p class="text-sm text-slate-500">Socio #<?= (int) $l['member']['member_number'] ?></p>
      <p class="text-lg font-semibold"><?= $mm ? e($mm['plan_name']) : 'Sin membresía vigente' ?></p></div>
    <?php if ($mm): ?><?= ui_badge($mm['status'] === 'frozen' ? 'Congelada' : 'Activa', $mm['status'] === 'frozen' ? 'yellow' : 'green') ?><?php endif ?>
  </div>
  <?php if ($mm): ?>
  <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
    <div><dt class="text-slate-500">Vence</dt><dd class="font-medium"><?= e($mm['ends_on'] ? local_date($mm['ends_on']) : 'Sin vencimiento') ?></dd></div>
    <?php if ($mm['access_limit'] !== null): ?><div><dt class="text-slate-500">Visitas restantes</dt><dd class="font-medium"><?= (int) $mm['access_limit'] - (int) $mm['accesses_used'] ?></dd></div><?php endif ?>
    <?php if ($mm['session_limit'] !== null): ?><div><dt class="text-slate-500">Clases restantes</dt><dd class="font-medium"><?= (int) $mm['session_limit'] - (int) $mm['sessions_used'] ?></dd></div><?php endif ?>
    <div><dt class="text-slate-500">Asistencias (30 días)</dt><dd class="font-medium"><?= (int) $visits30 ?></dd></div>
  </dl>
  <?php else: ?><p class="mt-2 text-sm text-slate-600">Acude a recepción para renovar.</p><?php endif ?>
  <?php if (!empty($canRenew)): ?>
    <form method="post" action="<?= e(url('/portal/renovar')) ?>" class="mt-4"><input type="hidden" name="_pt" value="<?= e(App\Http\Controllers\Portal\PortalController::csrf($l)) ?>">
      <button class="btn btn-primary w-full">Renovar en línea</button></form>
  <?php endif ?>
  <?php if ($balance > 0): ?><p class="mt-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-800">Tienes un saldo pendiente de <strong><?= e(money($balance)) ?></strong>. <a class="underline" href="<?= e(url('/portal/pagos')) ?>">Ver detalle</a></p><?php endif ?>
</section>

<?php if ($showQr): ?>
<a href="<?= e(url('/portal/qr')) ?>" class="card flex items-center gap-4 hover:ring-brand-300">
  <span class="grid h-12 w-12 place-items-center rounded-xl bg-brand-50 text-brand-700"><?= icon('qr', 'h-7 w-7') ?></span>
  <span><span class="block font-semibold">Mostrar mi QR</span><span class="text-sm text-slate-500">Para entrar en recepción</span></span>
</a>
<?php endif ?>

<section class="card">
  <div class="flex items-center justify-between"><h2 class="font-semibold">Mis próximas clases</h2><a class="text-sm font-medium text-brand-700" href="<?= e(url('/portal/clases')) ?>">Reservar</a></div>
  <ul class="mt-3 space-y-2">
    <?php foreach ($next as $b): $st = (new DateTimeImmutable($b['starts_at'], new DateTimeZone('UTC')))->setTimezone($tz); ?>
      <li class="flex items-center gap-3 rounded-xl bg-slate-50 p-3"><span class="h-10 w-1.5 rounded-full" style="background: <?= e($b['color']) ?>"></span>
        <span class="flex-1"><span class="block font-medium"><?= e($b['activity']) ?></span><span class="text-sm text-slate-500"><?= e(fmt_day($st)) ?> · <?= e($b['branch']) ?></span></span>
        <?php if ($b['status'] === 'waitlist'): ?><?= ui_badge('En espera', 'yellow') ?><?php endif ?></li>
    <?php endforeach ?>
    <?php if (!$next): ?><li class="text-sm text-slate-500">No tienes clases reservadas.</li><?php endif ?>
  </ul>
</section>
<?php if (!empty($points)): ?>
<section class="card">
  <div class="flex items-center justify-between"><h2 class="font-semibold">Mis puntos</h2><span class="text-2xl font-semibold text-brand-700"><?= number_format($points['balance']) ?></span></div>
  <?php if ($points['rewards']): ?>
  <p class="mt-1 text-sm text-slate-500">Canjéalos en recepción por:</p>
  <ul class="mt-2 space-y-1.5 text-sm"><?php foreach (array_slice($points['rewards'], 0, 6) as $rw): ?>
    <li class="flex justify-between gap-2"><span><?= e($rw['name']) ?></span><span class="<?= $points['balance'] >= (int) $rw['points_cost'] ? 'font-semibold text-emerald-700' : 'text-slate-500' ?>"><?= number_format((int) $rw['points_cost']) ?> pts</span></li>
  <?php endforeach ?></ul>
  <?php endif ?>
</section>
<?php endif ?>
<a class="block text-center text-sm font-medium text-brand-700" href="<?= e(url('/portal/asistencias')) ?>">Ver mis asistencias</a>
