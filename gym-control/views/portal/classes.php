<?php
App\Core\View::extend('portal/layout', ['title' => 'Clases']);
$byDay = [];
foreach ($sessions as $s) {
    $st = (new DateTimeImmutable($s['starts_at'], new DateTimeZone('UTC')))->setTimezone($tz);
    $byDay[$st->format('Y-m-d')][] = $s + ['st' => $st];
}
$token = App\Http\Controllers\Portal\PortalController::csrf($l);
?>
<?php if (count($branches) > 1): ?>
<form method="get" class="card flex items-end gap-2"><div class="flex-1"><label class="label" for="sucursal">Sucursal</label>
  <select id="sucursal" name="sucursal" class="input"><?php foreach ($branches as $b): ?><option value="<?= (int) $b['id'] ?>" <?= (int) $b['id'] === $branch ? 'selected' : '' ?>><?= e($b['name']) ?></option><?php endforeach ?></select></div>
  <button class="btn btn-secondary">Ver</button></form>
<?php endif ?>
<p class="px-1 text-xs text-slate-500">Puedes reservar con <?= (int) $rules['book_ahead_days'] ?> día(s) de anticipación<?= $rules['cancel_limit_minutes'] ? ' y cancelar sin penalización hasta ' . (int) $rules['cancel_limit_minutes'] . ' minutos antes' : '' ?>.</p>
<?php foreach ($byDay as $day => $list): ?>
<section class="card p-0">
  <h2 class="border-b border-slate-100 px-4 py-3 font-semibold"><?= e(fmt_day(new DateTimeImmutable($day), false)) ?></h2>
  <ul class="divide-y divide-slate-100">
    <?php foreach ($list as $s): $full = $s['booked_count'] >= $s['capacity']; $mine = $s['my_status']; ?>
      <li class="flex items-center gap-3 px-4 py-3">
        <span class="h-12 w-1.5 rounded-full" style="background: <?= e($s['color']) ?>"></span>
        <span class="flex-1"><span class="block font-medium"><?= e($s['st']->format('H:i')) ?> · <?= e($s['activity']) ?></span>
          <span class="block text-xs text-slate-500"><?= e($s['instructor'] ?? '') ?><?= $s['instructor'] ? ' · ' : '' ?><?= $full ? 'Llena' : ((int) $s['capacity'] - (int) $s['booked_count']) . ' lugar(es)' ?></span></span>
        <?php if (in_array($mine, ['booked', 'waitlist'], true)): ?>
          <form method="post" action="<?= e(url("/portal/reservas/{$s['my_booking']}/cancelar")) ?>" data-confirm="<?= e($mine === 'waitlist' ? '¿Salir de la lista de espera?' : '¿Cancelar tu reserva?') ?>">
            <input type="hidden" name="_pt" value="<?= e($token) ?>">
            <button class="btn btn-secondary btn-sm"><?= $mine === 'waitlist' ? 'Salir de espera' : 'Cancelar' ?></button></form>
        <?php elseif ($mine === 'attended'): ?><?= ui_badge('Asististe', 'green') ?>
        <?php else: ?>
          <form method="post" action="<?= e(url("/portal/clases/{$s['id']}/reservar")) ?>"><input type="hidden" name="_pt" value="<?= e($token) ?>">
            <button class="btn <?= $full ? 'btn-secondary' : 'btn-primary' ?> btn-sm"><?= $full ? 'Lista de espera' : 'Reservar' ?></button></form>
        <?php endif ?>
      </li>
    <?php endforeach ?>
  </ul>
</section>
<?php endforeach ?>
<?php if (!$byDay): ?><section class="card text-center text-slate-500">No hay clases programadas en los próximos días.</section><?php endif ?>
