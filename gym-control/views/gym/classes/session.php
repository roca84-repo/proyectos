<?php
$start = (new DateTimeImmutable($s['starts_at'], new DateTimeZone('UTC')))->setTimezone($tz);
$end = (new DateTimeImmutable($s['ends_at'], new DateTimeZone('UTC')))->setTimezone($tz);
App\Core\View::extend('layouts/app', ['title' => $s['activity'], 'breadcrumbs' => [['Clases', '/app/classes?date=' . $start->format('Y-m-d')], [$s['activity'] . ' ' . $start->format('d/m H:i'), null]]]);
$tones = ['booked' => 'blue', 'waitlist' => 'yellow', 'attended' => 'green', 'no_show' => 'red', 'late_cancel' => 'red', 'cancelled' => 'gray', 'session_cancelled' => 'gray'];
$active = $s['status'] === 'scheduled';
$started = $start->getTimestamp() <= time();
$canMark = $active && $start->getTimestamp() <= time() + 3600;
$counts = array_count_values(array_column($roster, 'status'));
?>
<div class="page-header">
  <div>
    <h1 class="page-title"><span class="mr-2 inline-block h-3 w-3 rounded-full" style="background: <?= e($s['color']) ?>"></span><?= e($s['activity']) ?></h1>
    <p class="page-subtitle"><?= e($start->format('d/m/Y')) ?> · <?= e($start->format('H:i')) ?>–<?= e($end->format('H:i')) ?> · <?= e($s['branch']) ?><?= $s['room'] ? ' · ' . e($s['room']) : '' ?> · <?= e($s['instructor'] ?? 'Sin instructor') ?></p>
  </div>
  <div class="flex items-center gap-3">
    <?php if (!$active): ?><?= ui_badge('Cancelada', 'red') ?><?php endif ?>
    <div class="text-right"><p class="text-2xl font-bold"><?= (int) $s['booked_count'] ?>/<?= (int) $s['capacity'] ?></p><p class="text-xs text-slate-500">lugares ocupados<?= !empty($counts['waitlist']) ? ' · ' . (int) $counts['waitlist'] . ' en espera' : '' ?></p></div>
  </div>
</div>
<?php if (!$active && $s['cancelled_reason']): ?><div class="alert alert-error mb-4">Motivo de la cancelación: <?= e($s['cancelled_reason']) ?></div><?php endif ?>

<div class="grid gap-6 lg:grid-cols-3">
  <section class="card p-0 lg:col-span-2">
    <h2 class="card-title px-5 pt-5">Lista de la clase</h2>
    <?php if ($canMark && can('classes.update')): ?><p class="px-5 text-sm text-slate-500">Marca la asistencia; si el socio registró su entrada al gimnasio antes de la clase, ya aparece marcada.</p><?php endif ?>
    <div class="table-wrap mt-2"><table class="table text-sm">
      <thead><tr><th>Socio</th><th>Estado</th><th class="text-right">Acciones</th></tr></thead>
      <tbody>
      <?php foreach ($roster as $b): ?>
        <tr>
          <td><a class="font-medium hover:underline" href="<?= e(url("/app/members/{$b['member_id']}?tab=clases")) ?>">#<?= (int) $b['member_number'] ?> <?= e($b['first_name'] . ' ' . $b['last_name']) ?></a>
            <p class="text-xs text-slate-500"><?= $b['source'] === 'portal' ? 'Reservó desde el portal' : 'Reservó en recepción' ?><?= $b['consumed'] ? ' · consumió sesión' : '' ?></p></td>
          <td><?= ui_badge(App\Domain\Classes\ClassService::STATUS[$b['status']], $tones[$b['status']]) ?></td>
          <td class="whitespace-nowrap text-right">
            <?php if ($canMark && can('classes.update') && in_array($b['status'], ['booked', 'no_show'], true)): ?>
              <form method="post" class="inline" action="<?= e(url("/app/classes/sessions/{$s['id']}/bookings/{$b['id']}/attendance")) ?>"><?= csrf_field() ?><input type="hidden" name="attended" value="1">
                <button class="btn btn-primary btn-sm">Asistió</button></form>
            <?php elseif ($active && can('classes.update') && $b['status'] === 'attended'): ?>
              <form method="post" class="inline" action="<?= e(url("/app/classes/sessions/{$s['id']}/bookings/{$b['id']}/attendance")) ?>"><?= csrf_field() ?><input type="hidden" name="attended" value="0">
                <button class="btn btn-secondary btn-sm">Quitar asistencia</button></form>
            <?php endif ?>
            <?php if ($active && can('classes.cancel') && in_array($b['status'], ['booked', 'waitlist'], true)): ?>
              <?= ui_post_button("/app/classes/sessions/{$s['id']}/bookings/{$b['id']}/cancel", 'Cancelar', '¿Cancelar la reserva? Desde recepción no se aplica penalización.', 'btn btn-danger-soft btn-sm') ?>
            <?php endif ?>
          </td>
        </tr>
      <?php endforeach ?>
      <?php if (!$roster): ?><tr><td colspan="3" class="py-6 text-center text-slate-500">Nadie ha reservado todavía.</td></tr><?php endif ?>
      </tbody>
    </table></div>
  </section>

  <div class="space-y-6">
    <?php if ($active && !$started && can('classes.create')): ?>
    <section class="card">
      <h2 class="card-title">Reservar a un socio</h2>
      <form method="get" class="mt-3 flex gap-2"><label class="sr-only" for="q">Buscar socio</label>
        <input id="q" name="q" value="<?= e($q) ?>" class="input" placeholder="Nombre, teléfono o número"><button class="btn btn-secondary">Buscar</button></form>
      <ul class="mt-3 divide-y divide-slate-100 text-sm">
        <?php foreach ($found as $m): ?>
          <li class="flex items-center justify-between gap-2 py-2">
            <span>#<?= (int) $m['member_number'] ?> <?= e($m['first_name'] . ' ' . $m['last_name']) ?><?php if ($m['why']): ?><span class="block text-xs <?= $m['eligible'] ? 'text-amber-700' : 'text-red-700' ?>"><?= e($m['why']) ?></span><?php endif ?></span>
            <?php if ($m['eligible']): ?>
              <form method="post" action="<?= e(url("/app/classes/sessions/{$s['id']}/book")) ?>"><?= csrf_field() ?><input type="hidden" name="member_id" value="<?= (int) $m['id'] ?>">
                <button class="btn btn-primary btn-sm"><?= $s['booked_count'] >= $s['capacity'] ? 'Lista de espera' : 'Reservar' ?></button></form>
            <?php endif ?>
          </li>
        <?php endforeach ?>
        <?php if ($q !== '' && !$found): ?><li class="py-2 text-slate-500">Sin resultados.</li><?php endif ?>
      </ul>
    </section>
    <?php endif ?>

    <?php if ($active && can('classes.manage')): ?>
    <section class="card">
      <h2 class="card-title">Datos de la sesión</h2>
      <form method="post" action="<?= e(url("/app/classes/sessions/{$s['id']}")) ?>" class="mt-3 space-y-3"><?= csrf_field() ?>
        <?= ui_select('instructor_id', 'Instructor', array_column($instructors, 'name', 'id'), $s['instructor_id'], ['placeholder' => 'Sin asignar']) ?>
        <?= ui_field('capacity', 'Cupo', $s['capacity'], ['type' => 'number', 'min' => max(1, (int) $s['booked_count']), 'max' => 500, 'required' => true, 'help' => 'Si lo amplías, entran los de la lista de espera.']) ?>
        <?= ui_field('room', 'Salón', $s['room'], ['maxlength' => 60]) ?>
        <?= ui_field('notes', 'Notas', $s['notes'], ['maxlength' => 500]) ?>
        <button class="btn btn-secondary">Guardar</button>
      </form>
    </section>
    <?php endif ?>

    <?php if ($active && !$started && can('classes.cancel')): ?>
    <section class="card">
      <h2 class="card-title">Cancelar la clase</h2>
      <form method="post" action="<?= e(url("/app/classes/sessions/{$s['id']}/cancel")) ?>" class="mt-3 space-y-3" data-confirm="Se cancelarán todas las reservas de esta clase. ¿Continuar?"><?= csrf_field() ?>
        <?= ui_field('reason', 'Motivo', '', ['required' => true, 'maxlength' => 255, 'placeholder' => 'Ej. instructor enfermo']) ?>
        <button class="btn btn-danger">Cancelar clase</button>
      </form>
    </section>
    <?php endif ?>
  </div>
</div>
