<?php
App\Core\View::extend('layouts/app', ['title' => 'Horarios', 'breadcrumbs' => [['Clases', '/app/classes'], ['Horarios', null]]]);
$wd = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
$form = function (?array $h) use ($branches, $activities, $instructors, $wd) {
    ob_start(); ?>
    <div class="grid gap-3 sm:grid-cols-2">
      <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), $h['branch_id'] ?? tenant()->branchId(), ['required' => true]) ?>
      <?= ui_select('activity_id', 'Actividad', array_column($activities, 'name', 'id'), $h['activity_id'] ?? null, ['required' => true]) ?>
      <?= ui_select('weekday', 'Día', $wd, $h['weekday'] ?? 1, ['required' => true]) ?>
      <?= ui_field('start_time', 'Hora de inicio', isset($h['start_time']) ? substr($h['start_time'], 0, 5) : '07:00', ['type' => 'time', 'required' => true]) ?>
      <?= ui_field('minutes', 'Duración (min)', $h['minutes'] ?? 60, ['type' => 'number', 'min' => 5, 'max' => 600, 'required' => true]) ?>
      <?= ui_field('capacity', 'Cupo', $h['capacity'] ?? 20, ['type' => 'number', 'min' => 1, 'max' => 500, 'required' => true]) ?>
      <?= ui_select('instructor_id', 'Instructor', array_column($instructors, 'name', 'id'), $h['instructor_id'] ?? null, ['placeholder' => 'Sin asignar']) ?>
      <?= ui_field('room', 'Salón', $h['room'] ?? '', ['maxlength' => 60]) ?>
      <?= ui_field('starts_on', 'Vigente desde', $h['starts_on'] ?? today_local(), ['type' => 'date', 'required' => true]) ?>
      <?= ui_field('ends_on', 'Hasta (opcional)', $h['ends_on'] ?? '', ['type' => 'date']) ?>
      <?= ui_select('status', 'Estado', ['active' => 'Activo', 'inactive' => 'Inactivo'], $h['status'] ?? 'active') ?>
    </div>
    <?php return ob_get_clean();
};
?>
<div class="page-header"><div><h1 class="page-title">Horarios de clases</h1>
  <p class="page-subtitle">Cada horario genera automáticamente sus clases en la agenda con 3 semanas de anticipación.</p></div>
  <a class="btn btn-secondary" href="<?= e(url('/app/classes')) ?>">Ver agenda</a></div>

<?php if (!$activities): ?>
  <?= ui_empty('Primero crea tus actividades', '', '/app/classes/setup', 'Crear actividades') ?>
<?php else: ?>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card self-start">
    <h2 class="card-title">Nuevo horario</h2>
    <form method="post" action="<?= e(url('/app/classes/schedules')) ?>" class="mt-3 space-y-4"><?= csrf_field() ?>
      <?= $form(null) ?><button class="btn btn-primary">Crear horario</button></form>
  </section>
  <section class="card p-0 lg:col-span-2">
    <div class="table-wrap"><table class="table text-sm">
      <thead><tr><th>Día y hora</th><th>Actividad</th><th>Sucursal</th><th>Instructor</th><th>Cupo</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($schedules as $h): ?>
        <tr class="<?= $h['status'] !== 'active' ? 'opacity-50' : '' ?>">
          <td class="whitespace-nowrap"><?= e($wd[$h['weekday']]) ?> <?= e(substr($h['start_time'], 0, 5)) ?> <span class="text-xs text-slate-500">(<?= (int) $h['minutes'] ?> min)</span></td>
          <td><span class="mr-1 inline-block h-2.5 w-2.5 rounded-full" style="background: <?= e($h['color']) ?>"></span><?= e($h['activity']) ?></td>
          <td><?= e($h['branch']) ?></td><td><?= e($h['instructor'] ?? '—') ?></td><td><?= (int) $h['capacity'] ?></td>
          <td><details><summary class="cursor-pointer text-sm text-brand-700">Editar</summary>
            <form method="post" action="<?= e(url("/app/classes/schedules/{$h['id']}")) ?>" class="mt-3 w-80 space-y-3"><?= csrf_field() ?><?= $form($h) ?><button class="btn btn-primary btn-sm">Guardar</button></form>
          </details></td>
        </tr>
      <?php endforeach ?>
      <?php if (!$schedules): ?><tr><td colspan="6" class="py-6 text-center text-slate-500">Aún no hay horarios.</td></tr><?php endif ?>
      </tbody></table></div>
  </section>
</div>
<?php endif ?>
