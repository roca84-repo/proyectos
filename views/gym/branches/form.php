<?php
$editing = $branch !== null;
App\Core\View::extend('layouts/app', ['title' => $editing ? 'Editar sucursal' : 'Nueva sucursal',
    'breadcrumbs' => [['Sucursales', '/app/branches'], [$editing ? $branch['name'] : 'Nueva', null]]]);
$hours = $editing ? (json_decode((string) $branch['opening_hours'], true) ?: []) : [];
$oldHours = old('hours', null);
?>
<div class="page-header"><h1 class="page-title"><?= $editing ? 'Editar sucursal' : 'Nueva sucursal' ?></h1></div>
<form method="post" action="<?= e(url($editing ? "/app/branches/{$branch['id']}" : '/app/branches')) ?>" class="space-y-6" data-loading>
  <?= csrf_field() ?>
  <section class="card grid gap-4 sm:grid-cols-2">
    <?= ui_field('name', 'Nombre', $branch['name'] ?? '', ['required' => true, 'maxlength' => 120]) ?>
    <?= ui_field('phone', 'Teléfono', $branch['phone'] ?? '', ['type' => 'tel', 'inputmode' => 'numeric', 'placeholder' => '10 dígitos']) ?>
    <?= ui_field('street', 'Calle y número', $branch['street'] ?? '', ['wrap' => 'sm:col-span-2']) ?>
    <?= ui_field('city', 'Ciudad', $branch['city'] ?? '') ?>
    <?= ui_field('state', 'Estado', $branch['state'] ?? '') ?>
    <?= ui_field('postal_code', 'Código postal', $branch['postal_code'] ?? '', ['inputmode' => 'numeric', 'maxlength' => 5]) ?>
    <?= ui_select('manager_user_id', 'Responsable', array_column($managers, 'name', 'id'), $branch['manager_user_id'] ?? null, ['placeholder' => 'Sin asignar']) ?>
    <?= ui_select('status', 'Estado', app()->config('labels.branch_status'), $branch['status'] ?? 'active', ['required' => true]) ?>
  </section>
  <section class="card">
    <h2 class="card-title">Horario</h2>
    <p class="card-subtitle">Deja vacío el día en que no abre.</p>
    <?php if (error('hours')): ?><p class="error-text mt-2"><?= e(error('hours')) ?></p><?php endif ?>
    <div class="mt-4 grid gap-3">
      <?php foreach (app()->config('labels.weekday') as $day => $name):
          $open = $oldHours[$day]['open'] ?? ($hours[$day][0][0] ?? '');
          $close = $oldHours[$day]['close'] ?? ($hours[$day][0][1] ?? ''); ?>
        <div class="grid grid-cols-[7rem_1fr_1fr] items-center gap-3">
          <span class="text-sm font-medium"><?= e($name) ?></span>
          <input type="time" name="hours[<?= $day ?>][open]" value="<?= e($open) ?>" class="input" aria-label="Apertura <?= e($name) ?>">
          <input type="time" name="hours[<?= $day ?>][close]" value="<?= e($close) ?>" class="input" aria-label="Cierre <?= e($name) ?>">
        </div>
      <?php endforeach ?>
    </div>
  </section>
  <div class="flex gap-3"><button class="btn btn-primary" type="submit">Guardar</button><a href="<?= e(url('/app/branches')) ?>" class="btn btn-secondary">Cancelar</a></div>
</form>
