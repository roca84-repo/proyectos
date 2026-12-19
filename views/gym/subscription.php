<?php
App\Core\View::extend('layouts/app', ['title' => 'Suscripción', 'breadcrumbs' => [['Suscripción', null]]]);
$catalog = app()->config('saas.features');
?>
<div class="page-header"><div><h1 class="page-title">Suscripción a GYM CONTROL</h1>
  <p class="page-subtitle">Es el servicio que tu empresa contrata; no tiene relación con las membresías de tus socios.</p></div></div>
<?php if (!$sub): ?>
  <?= ui_empty('Sin suscripción', 'Contacta a soporte para activar tu servicio.') ?>
<?php else: ?>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card">
    <p class="stat-label">Plan actual</p>
    <p class="mt-1 text-2xl font-semibold"><?= e($sub['plan_name']) ?></p>
    <p class="mt-1 text-sm text-slate-600"><?= e($sub['plan_description']) ?></p>
    <dl class="mt-4 space-y-2 text-sm">
      <div class="flex justify-between"><dt class="text-slate-500">Estado</dt><dd><?= ui_badge(label('sub_status', $sub['status']), status_tone($sub['status'])) ?></dd></div>
      <div class="flex justify-between"><dt class="text-slate-500">Periodicidad</dt><dd><?= e(label('cycle', $sub['billing_cycle'])) ?></dd></div>
      <div class="flex justify-between"><dt class="text-slate-500">Precio pactado</dt><dd><?= e(money($sub['price'], $sub['currency'])) ?></dd></div>
      <div class="flex justify-between"><dt class="text-slate-500">Vigencia</dt><dd><?= e(local_date($sub['starts_on'])) ?> – <?= e(local_date($sub['ends_on'])) ?></dd></div>
    </dl>
    <a href="<?= e(url('/app/support/create')) ?>" class="btn btn-secondary mt-6 w-full">Solicitar cambio o renovación</a>
  </section>
  <section class="card lg:col-span-2">
    <h2 class="card-title">Límites y módulos</h2>
    <div class="table-wrap mt-3"><table class="table">
      <thead><tr><th>Concepto</th><th>Incluido</th><th>En uso</th></tr></thead>
      <tbody>
      <?php foreach ($catalog as $k => [$label, $type]): ?>
        <tr><td><?= e($label) ?></td><td><?= e(feature_value($features[$k] ?? null, $type)) ?></td>
          <td><?= $type === 'limit' && array_key_exists($k, $usage) ? ($k === 'max_members' ? '<span class="text-slate-400">Fase 2</span>' : (int) $usage[$k]) : '' ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
  </section>
</div>
<section class="card mt-6">
  <h2 class="card-title">Historial</h2>
  <div class="table-wrap mt-3"><table class="table">
    <thead><tr><th>Fecha</th><th>Movimiento</th><th>Plan</th><th>Vigencia</th><th>Estado</th></tr></thead>
    <tbody>
    <?php foreach ($history as $h): ?>
      <tr><td><?= e(local_dt($h['created_at'])) ?></td><td><?= e(label('sub_event', $h['type'])) ?></td><td><?= e($h['plan_name']) ?> · <?= e(label('cycle', $h['billing_cycle'])) ?></td>
        <td><?= e(local_date($h['starts_on'])) ?> – <?= e(local_date($h['ends_on'])) ?></td><td><?= e(label('sub_status', $h['to_status'])) ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
</section>
<?php endif ?>
