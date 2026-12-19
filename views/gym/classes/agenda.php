<?php
App\Core\View::extend('layouts/app', ['title' => 'Clases', 'breadcrumbs' => [['Clases', null]]]);
$wd = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
$prev = $start->modify('-7 days')->format('Y-m-d');
$next = $start->modify('+7 days')->format('Y-m-d');
$qs = fn (string $d) => url('/app/classes?' . http_build_query(array_filter(['date' => $d, 'branch_id' => $branch])));
$today = today_local();
?>
<div class="page-header">
  <div><h1 class="page-title">Clases</h1>
    <p class="page-subtitle">Semana del <?= e($start->format('d/m')) ?> al <?= e($start->modify('+6 days')->format('d/m/Y')) ?></p></div>
  <div class="flex flex-wrap gap-2">
    <a class="btn btn-secondary" href="<?= e($qs($prev)) ?>" aria-label="Semana anterior">‹</a>
    <a class="btn btn-secondary" href="<?= e($qs($today)) ?>">Hoy</a>
    <a class="btn btn-secondary" href="<?= e($qs($next)) ?>" aria-label="Semana siguiente">›</a>
    <?php if (can('classes.manage')): ?>
      <a class="btn btn-secondary" href="<?= e(url('/app/classes/schedules')) ?>">Horarios</a>
      <a class="btn btn-secondary" href="<?= e(url('/app/classes/setup')) ?>">Actividades y reglas</a>
    <?php endif ?>
  </div>
</div>

<?php if (count($branches) > 1): ?>
<form method="get" class="mb-4 flex items-end gap-2"><input type="hidden" name="date" value="<?= e($start->format('Y-m-d')) ?>">
  <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), $branch) ?><button class="btn btn-secondary">Ver</button></form>
<?php endif ?>

<?php if (!$activities && can('classes.manage')): ?>
  <?= ui_empty('Primero crea tus actividades', 'Por ejemplo CrossFit, Spinning o Yoga. Después define los horarios de la semana.', '/app/classes/setup', 'Crear actividades') ?>
<?php elseif (!$hasSchedules && can('classes.manage')): ?>
  <div class="alert alert-info mb-4">Aún no hay horarios. <a class="link" href="<?= e(url('/app/classes/schedules')) ?>">Crea los horarios de la semana</a> y las clases aparecerán aquí automáticamente.</div>
<?php endif ?>

<div class="grid gap-3 md:grid-cols-7">
  <?php $i = 0; foreach ($days as $date => $list): ?>
  <section class="rounded-xl border <?= $date === $today ? 'border-brand-300 bg-brand-50/40' : 'border-slate-200 bg-white' ?> p-2" aria-label="<?= e($wd[$i] . ' ' . $date) ?>">
    <h2 class="px-1 pb-2 text-sm font-semibold text-slate-700"><?= e($wd[$i]) ?> <span class="font-normal text-slate-500"><?= e(substr($date, 8, 2) . '/' . substr($date, 5, 2)) ?></span></h2>
    <div class="space-y-2">
      <?php foreach ($list as $s): $full = $s['booked_count'] >= $s['capacity']; ?>
        <a href="<?= e(url("/app/classes/sessions/{$s['id']}")) ?>" class="block rounded-lg border-l-4 bg-white p-2 text-sm shadow-sm ring-1 ring-slate-100 hover:ring-brand-300 <?= $s['status'] === 'cancelled' ? 'opacity-50 line-through' : '' ?>" style="border-left-color: <?= e($s['color']) ?>">
          <span class="block font-mono text-xs text-slate-500"><?= e($s['local_start']->format('H:i')) ?></span>
          <span class="block font-semibold text-slate-900"><?= e($s['activity']) ?></span>
          <?php if ($s['instructor']): ?><span class="block truncate text-xs text-slate-500"><?= e($s['instructor']) ?></span><?php endif ?>
          <span class="mt-1 block text-xs <?= $full ? 'font-semibold text-amber-700' : 'text-slate-600' ?>"><?= (int) $s['booked_count'] ?>/<?= (int) $s['capacity'] ?><?= $s['waitlist_count'] ? ' · espera ' . (int) $s['waitlist_count'] : '' ?></span>
        </a>
      <?php endforeach ?>
      <?php if (!$list): ?><p class="px-1 py-3 text-xs text-slate-400">Sin clases</p><?php endif ?>
    </div>
  </section>
  <?php $i++; endforeach ?>
</div>

<?php if (can('classes.manage') && $activities): ?>
<details class="card mt-6">
  <summary class="cursor-pointer font-medium">Agregar una sesión individual (p. ej. entrenamiento personalizado)</summary>
  <form method="post" action="<?= e(url('/app/classes/sessions')) ?>" class="mt-4 grid gap-4 md:grid-cols-4"><?= csrf_field() ?>
    <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), $branch, ['required' => true]) ?>
    <?= ui_select('activity_id', 'Actividad', array_column($activities, 'name', 'id'), null, ['required' => true]) ?>
    <?= ui_select('instructor_id', 'Instructor', array_column($instructors, 'name', 'id'), null, ['placeholder' => 'Sin asignar']) ?>
    <?= ui_field('date', 'Fecha', $today, ['type' => 'date', 'required' => true]) ?>
    <?= ui_field('start_time', 'Hora', '07:00', ['type' => 'time', 'required' => true]) ?>
    <?= ui_field('minutes', 'Duración (min)', 60, ['type' => 'number', 'min' => 5, 'max' => 600, 'required' => true]) ?>
    <?= ui_field('capacity', 'Cupo', 1, ['type' => 'number', 'min' => 1, 'max' => 500, 'required' => true]) ?>
    <?= ui_field('room', 'Salón', '', ['maxlength' => 60]) ?>
    <div class="md:col-span-4"><button class="btn btn-primary">Crear sesión</button></div>
  </form>
</details>
<?php endif ?>
