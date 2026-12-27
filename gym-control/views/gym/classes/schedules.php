<?php
App\Core\View::extend('layouts/app', ['title' => 'Horarios', 'breadcrumbs' => [['Clases', '/app/classes'], ['Horarios', null]]]);
$wd = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
$wdShort = [1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 7 => 'Dom'];
/** «Lun a Vie», «Lun, Mié y Vie», «Todos los días»… */
$daysLabel = function (array $days) use ($wd, $wdShort): string {
    if (count($days) === 7) {
        return 'Todos los días';
    }
    if (count($days) === 1) {
        return $wd[$days[0]];
    }
    if (count($days) >= 3 && $days === range($days[0], end($days))) {
        return $wdShort[$days[0]] . ' a ' . $wdShort[end($days)];
    }
    $names = array_map(fn ($d) => $wdShort[$d], $days);
    $last = array_pop($names);
    return implode(', ', $names) . ' y ' . $last;
};
$dayPicker = function (array $selected) use ($wdShort): string {
    $selected = array_map('intval', old('weekdays', $selected) ?: []);
    $err = error('weekdays');
    ob_start(); ?>
    <fieldset class="sm:col-span-2">
      <legend class="label">Días <span class="text-red-600">*</span></legend>
      <div class="flex flex-wrap gap-1.5">
        <?php foreach ($wdShort as $n => $name): ?>
          <label class="check-card cursor-pointer px-2.5 py-1.5 text-sm"><input type="checkbox" name="weekdays[]" value="<?= $n ?>" class="checkbox"<?= in_array($n, $selected, true) ? ' checked' : '' ?>> <span><?= e($name) ?></span></label>
        <?php endforeach ?>
      </div>
      <div class="mt-1.5 flex gap-3 text-xs" x-data>
        <?php foreach (['Lun a Vie' => '[1,2,3,4,5]', 'Todos' => '[1,2,3,4,5,6,7]', 'Ninguno' => '[]'] as $txt => $set): ?>
          <button type="button" class="text-brand-700 hover:underline" @click="$el.closest('fieldset').querySelectorAll('input[name=\'weekdays[]\']').forEach(i => i.checked = <?= $set ?>.includes(+i.value))"><?= e($txt) ?></button>
        <?php endforeach ?>
      </div>
      <?php if ($err): ?><p class="error-text"><?= e($err) ?></p><?php endif ?>
    </fieldset>
    <?php return ob_get_clean();
};
$form = function (?array $h) use ($branches, $activities, $instructors, $dayPicker) {
    ob_start(); ?>
    <div class="grid gap-3 sm:grid-cols-2">
      <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), $h['branch_id'] ?? tenant()->branchId(), ['required' => true]) ?>
      <?= ui_select('activity_id', 'Actividad', array_column($activities, 'name', 'id'), $h['activity_id'] ?? null, ['required' => true]) ?>
      <?= $dayPicker($h['weekdays'] ?? [1]) ?>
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
    <p class="text-xs text-slate-500">Marca todos los días en que se repite la clase a la misma hora.</p>
    <form method="post" action="<?= e(url('/app/classes/schedules')) ?>" class="mt-3 space-y-4"><?= csrf_field() ?>
      <?= $form(null) ?><button class="btn btn-primary">Crear horario</button></form>
  </section>
  <section class="card p-0 lg:col-span-2">
    <div class="table-wrap"><table class="table text-sm">
      <thead><tr><th>Días y hora</th><th>Actividad</th><th>Sucursal</th><th>Instructor</th><th>Cupo</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($schedules as $h): ?>
        <tr class="<?= $h['status'] !== 'active' ? 'opacity-50' : '' ?>">
          <td><span class="font-medium"><?= e($daysLabel($h['weekdays'])) ?></span> <?= e(substr($h['start_time'], 0, 5)) ?> <span class="text-xs text-slate-500">(<?= (int) $h['minutes'] ?> min)</span></td>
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
