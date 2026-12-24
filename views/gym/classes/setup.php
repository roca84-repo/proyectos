<?php
App\Core\View::extend('layouts/app', ['title' => 'Actividades y reglas', 'breadcrumbs' => [['Clases', '/app/classes'], ['Actividades y reglas', null]]]);
$tabs = ['actividades' => 'Actividades', 'instructores' => 'Instructores', 'reglas' => 'Reglas de reservación'];
$actForm = function (?array $a) {
    ob_start(); ?>
    <?= ui_field('name', 'Nombre', $a['name'] ?? '', ['required' => true, 'maxlength' => 80, 'placeholder' => 'CrossFit, Spinning, Yoga…']) ?>
    <?= ui_field('description', 'Descripción', $a['description'] ?? '', ['maxlength' => 500]) ?>
    <div class="grid grid-cols-3 gap-3">
      <?= ui_field('default_capacity', 'Cupo', $a['default_capacity'] ?? 20, ['type' => 'number', 'min' => 1, 'max' => 500, 'required' => true]) ?>
      <?= ui_field('default_minutes', 'Minutos', $a['default_minutes'] ?? 60, ['type' => 'number', 'min' => 5, 'max' => 600, 'required' => true]) ?>
      <?= ui_field('color', 'Color', $a['color'] ?? '#2563eb', ['type' => 'color']) ?>
    </div>
    <?= ui_select('status', 'Estado', ['active' => 'Activa', 'inactive' => 'Inactiva'], $a['status'] ?? 'active') ?>
    <?php return ob_get_clean();
};
$insForm = function (?array $i) use ($users) {
    ob_start(); ?>
    <?= ui_field('name', 'Nombre', $i['name'] ?? '', ['required' => true, 'maxlength' => 120]) ?>
    <div class="grid grid-cols-2 gap-3"><?= ui_field('phone', 'Teléfono', $i['phone'] ?? '', ['maxlength' => 30]) ?><?= ui_field('email', 'Correo', $i['email'] ?? '', ['type' => 'email', 'maxlength' => 190]) ?></div>
    <?= ui_select('user_id', 'Usuario del sistema (opcional)', array_map(fn ($u) => $u['name'] . ' · ' . $u['email'], array_column($users, null, 'id')), $i['user_id'] ?? null, ['placeholder' => 'Sin usuario']) ?>
    <?= ui_select('status', 'Estado', ['active' => 'Activo', 'inactive' => 'Inactivo'], $i['status'] ?? 'active') ?>
    <?php return ob_get_clean();
};
?>
<div class="page-header"><div><h1 class="page-title">Actividades y reglas</h1></div></div>
<nav class="mb-6 flex overflow-x-auto border-b border-slate-200" aria-label="Secciones">
  <?php foreach ($tabs as $k => $label): ?><a href="<?= e(url('/app/classes/setup?tab=' . $k)) ?>" class="whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium <?= $tab === $k ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-800' ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>><?= e($label) ?></a><?php endforeach ?>
</nav>

<?php if ($tab === 'instructores'): ?>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card self-start"><h2 class="card-title">Nuevo instructor</h2>
    <form method="post" action="<?= e(url('/app/classes/instructors')) ?>" class="mt-3 space-y-4"><?= csrf_field() ?><?= $insForm(null) ?><button class="btn btn-primary">Agregar</button></form>
    <p class="mt-3 text-xs text-slate-500">Si el instructor usa el sistema, crea su usuario con el rol «Instructor» y asócialo aquí.</p></section>
  <section class="card p-0 lg:col-span-2"><div class="table-wrap"><table class="table text-sm">
    <thead><tr><th>Instructor</th><th>Contacto</th><th>Usuario</th><th></th><th></th></tr></thead><tbody>
    <?php foreach ($instructors as $i): ?>
      <tr class="<?= $i['status'] !== 'active' ? 'opacity-50' : '' ?>"><td class="font-medium"><?= e($i['name']) ?></td><td><?= e(trim(($i['phone'] ?? '') . ' ' . ($i['email'] ?? '')) ?: '—') ?></td><td><?= e($i['user_email'] ?? '—') ?></td>
        <td><details><summary class="cursor-pointer text-sm text-brand-700">Editar</summary>
          <form method="post" action="<?= e(url("/app/classes/instructors/{$i['id']}")) ?>" class="mt-3 w-72 space-y-3"><?= csrf_field() ?><?= $insForm($i) ?><button class="btn btn-primary btn-sm">Guardar</button></form></details></td>
        <td class="text-right"><?php if (can('classes.delete')): $u = $insUsage[(int) $i['id']] ?? null; ?>
          <form method="post" action="<?= e(url("/app/classes/instructors/{$i['id']}/delete")) ?>" data-loading
                data-confirm="<?= e('¿Eliminar al instructor ' . $i['name'] . '?' . ($u ? ' Tiene ' . $u['sessions'] . ' clase' . ($u['sessions'] === 1 ? '' : 's') . ($u['upcoming'] ? ' (' . $u['upcoming'] . ' próximas)' : '') . ' que quedarán sin instructor.' : '') . ' No se puede deshacer.') ?>">
            <?= csrf_field() ?><button class="btn btn-sm text-red-700 hover:bg-red-50" title="Eliminar" aria-label="Eliminar instructor <?= e($i['name']) ?>"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14M10 11v6M14 11v6"/></svg></button></form>
        <?php endif ?></td></tr>
    <?php endforeach ?>
    <?php if (!$instructors): ?><tr><td colspan="5" class="py-6 text-center text-slate-500">Aún no hay instructores.</td></tr><?php endif ?>
    </tbody></table></div></section>
</div>

<?php elseif ($tab === 'reglas'): ?>
<form method="post" action="<?= e(url('/app/classes/rules')) ?>" class="card max-w-3xl space-y-5"><?= csrf_field() ?>
  <div class="grid gap-4 sm:grid-cols-2">
    <?= ui_field('book_ahead_days', 'Se puede reservar con (días de anticipación)', $rules['book_ahead_days'], ['type' => 'number', 'min' => 1, 'max' => 60, 'required' => true]) ?>
    <?= ui_field('book_close_minutes', 'La reserva cierra (minutos antes de la clase)', $rules['book_close_minutes'], ['type' => 'number', 'min' => 0, 'max' => 1440, 'required' => true]) ?>
    <?= ui_field('cancel_limit_minutes', 'Cancelación sin penalización hasta (minutos antes)', $rules['cancel_limit_minutes'], ['type' => 'number', 'min' => 0, 'max' => 2880, 'required' => true]) ?>
    <?= ui_field('max_active_bookings', 'Máximo de reservas activas por socio (0 = sin límite)', $rules['max_active_bookings'], ['type' => 'number', 'min' => 0, 'max' => 50, 'required' => true]) ?>
    <?= ui_field('no_show_limit', 'Inasistencias en 30 días que suspenden reservas (0 = nunca)', $rules['no_show_limit'], ['type' => 'number', 'min' => 0, 'max' => 50, 'required' => true]) ?>
    <?= ui_field('block_days', 'Días de suspensión', $rules['block_days'], ['type' => 'number', 'min' => 0, 'max' => 90, 'required' => true]) ?>
  </div>
  <fieldset class="space-y-2 text-sm"><legend class="label">Penalizaciones y automatismos</legend>
    <?php foreach (['late_cancel_consumes' => 'La cancelación tardía consume una sesión del paquete', 'no_show_consumes' => 'La inasistencia consume una sesión del paquete',
        'waitlist' => 'Lista de espera cuando la clase está llena (entra el primero si alguien cancela)', 'auto_attend_on_checkin' => 'Marcar la asistencia a la clase cuando el socio registra su entrada al gimnasio'] as $k => $label): ?>
      <label class="flex items-start gap-2"><input type="checkbox" name="<?= e($k) ?>" value="1" class="checkbox mt-0.5" <?= $rules[$k] ? 'checked' : '' ?>> <?= e($label) ?></label>
    <?php endforeach ?>
  </fieldset>
  <p class="text-xs text-slate-500">Los consumos solo aplican a planes por sesiones. Las reglas de anticipación y suspensión aplican a las reservas que el socio hace desde su portal; recepción puede reservar en cualquier momento antes de la clase y cancelar sin penalización.</p>
  <button class="btn btn-primary">Guardar reglas</button>
</form>

<?php else: ?>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card self-start"><h2 class="card-title">Nueva actividad</h2>
    <form method="post" action="<?= e(url('/app/classes/activities')) ?>" class="mt-3 space-y-4"><?= csrf_field() ?><?= $actForm(null) ?><button class="btn btn-primary">Crear</button></form></section>
  <section class="card p-0 lg:col-span-2"><div class="table-wrap"><table class="table text-sm">
    <thead><tr><th>Actividad</th><th>Cupo</th><th>Duración</th><th></th><th></th></tr></thead><tbody>
    <?php foreach ($activities as $a): ?>
      <tr class="<?= $a['status'] !== 'active' ? 'opacity-50' : '' ?>"><td><span class="mr-2 inline-block h-3 w-3 rounded-full" style="background: <?= e($a['color']) ?>"></span><span class="font-medium"><?= e($a['name']) ?></span>
          <?php if ($a['description']): ?><p class="text-xs text-slate-500"><?= e($a['description']) ?></p><?php endif ?></td>
        <td><?= (int) $a['default_capacity'] ?></td><td><?= (int) $a['default_minutes'] ?> min</td>
        <td><details><summary class="cursor-pointer text-sm text-brand-700">Editar</summary>
          <form method="post" action="<?= e(url("/app/classes/activities/{$a['id']}")) ?>" class="mt-3 w-72 space-y-3"><?= csrf_field() ?><?= $actForm($a) ?><button class="btn btn-primary btn-sm">Guardar</button></form></details></td>
        <td class="text-right"><?php if (can('classes.delete')): $u = $actUsage[(int) $a['id']] ?? null; ?>
          <?php if ($u && $u['bookings']): ?>
            <span class="text-xs text-slate-400" title="Tiene <?= $u['bookings'] ?> reservaciones en su historial. Para ocultarla, edítala y márcala como Inactiva.">Con historial</span>
          <?php else: ?>
          <form method="post" action="<?= e(url("/app/classes/activities/{$a['id']}/delete")) ?>" data-loading
                data-confirm="<?= e('¿Eliminar la actividad ' . $a['name'] . '?' . ($u ? ' También se borran sus horarios y ' . $u['sessions'] . ' clase' . ($u['sessions'] === 1 ? '' : 's') . ' programada' . ($u['sessions'] === 1 ? '' : 's') . '.' : '') . ' No se puede deshacer.') ?>">
            <?= csrf_field() ?><button class="btn btn-sm text-red-700 hover:bg-red-50" title="Eliminar" aria-label="Eliminar actividad <?= e($a['name']) ?>"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14M10 11v6M14 11v6"/></svg></button></form>
          <?php endif ?>
        <?php endif ?></td></tr>
    <?php endforeach ?>
    <?php if (!$activities): ?><tr><td colspan="5" class="py-6 text-center text-slate-500">Aún no hay actividades.</td></tr><?php endif ?>
    </tbody></table></div></section>
</div>
<?php endif ?>
