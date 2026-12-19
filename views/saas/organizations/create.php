<?php
App\Core\View::extend('layouts/app', ['title' => 'Registrar empresa', 'breadcrumbs' => [['Empresas', '/saas/organizations'], ['Registrar', null]]]);
$planOptions = [];
foreach ($plans as $p) {
    $planOptions[$p['id']] = $p['name'] . ' · ' . money($p['price_monthly']) . '/mes · ' . money($p['price_yearly']) . '/año';
}
?>
<div class="page-header"><h1 class="page-title">Registrar empresa</h1></div>
<form method="post" action="<?= e(url('/saas/organizations')) ?>" class="space-y-6" data-loading>
  <?= csrf_field() ?>
  <section class="card"><h2 class="card-title">Datos de la empresa</h2>
    <div class="mt-4 grid gap-4 sm:grid-cols-2"><?= App\Core\View::partial('saas/organizations/_fields', ['org' => null]) ?></div></section>
  <section class="card"><h2 class="card-title">Propietario</h2><p class="card-subtitle">Primer usuario con acceso total. Deberá activar la verificación en dos pasos al entrar.</p>
    <div class="mt-4 grid gap-4 sm:grid-cols-3">
      <?= ui_field('owner_name', 'Nombre', '', ['required' => true]) ?>
      <?= ui_field('owner_email', 'Correo', '', ['type' => 'email', 'required' => true]) ?>
      <?= ui_field('owner_password', 'Contraseña inicial', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'help' => 'Mín. 10 caracteres con letras y números.']) ?>
    </div></section>
  <section class="card"><h2 class="card-title">Suscripción y sucursal</h2>
    <div class="mt-4 grid gap-4 sm:grid-cols-3">
      <?= ui_select('plan_id', 'Plan', $planOptions, null, ['required' => true, 'wrap' => 'sm:col-span-2']) ?>
      <?= ui_select('billing_cycle', 'Periodicidad', app()->config('labels.cycle'), 'monthly', ['required' => true]) ?>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" name="trial" value="1" class="checkbox" <?= old('trial') ? 'checked' : '' ?>> Iniciar con periodo de prueba (días definidos en el plan)</label>
      <?= ui_field('branch_name', 'Nombre de la primera sucursal', 'Matriz', ['required' => true]) ?>
    </div></section>
  <div class="flex gap-3"><button class="btn btn-primary" type="submit">Registrar empresa</button><a class="btn btn-secondary" href="<?= e(url('/saas/organizations')) ?>">Cancelar</a></div>
</form>
