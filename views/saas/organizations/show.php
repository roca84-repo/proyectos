<?php
App\Core\View::extend('layouts/app', ['title' => $org['name'], 'breadcrumbs' => [['Empresas', '/saas/organizations'], [$org['name'], null]]]);
$catalog = app()->config('saas.features');
$ov = array_column($overrides, null, 'feature_key');
$live = $sub && !in_array($sub['status'], ['cancelled', 'replaced'], true);
?>
<div class="page-header">
  <div><h1 class="page-title"><?= e($org['name']) ?></h1>
    <p class="page-subtitle"><?= e(label('business_type', $org['business_type'])) ?> · <?= e($org['legal_name'] ?: 'Sin razón social') ?> <?= $org['rfc'] ? '· RFC ' . e($org['rfc']) : '' ?></p></div>
  <div class="flex items-center gap-2"><?= ui_badge(label('org_status', $org['status']), status_tone($org['status'])) ?>
    <a class="btn btn-secondary" href="<?= e(url("/saas/organizations/{$org['id']}/edit")) ?>">Editar datos</a></div>
</div>

<div class="grid gap-6 lg:grid-cols-3">
  <section class="card lg:col-span-2">
    <h2 class="card-title">Suscripción vigente</h2>
    <?php if (!$sub): ?><p class="mt-3 text-sm text-slate-500">Sin suscripción.</p><?php else: ?>
    <dl class="mt-4 grid gap-4 text-sm sm:grid-cols-4">
      <div><dt class="text-slate-500">Plan</dt><dd class="font-medium"><?= e($sub['plan_name']) ?></dd></div>
      <div><dt class="text-slate-500">Estado</dt><dd><?= ui_badge(label('sub_status', $sub['status']), status_tone($sub['status'])) ?></dd></div>
      <div><dt class="text-slate-500">Precio pactado</dt><dd><?= e(money($sub['price'], $sub['currency'])) ?> <?= e(label('cycle', $sub['billing_cycle'])) ?></dd></div>
      <div><dt class="text-slate-500">Vigencia</dt><dd><?= e(local_date($sub['starts_on'])) ?> – <?= e(local_date($sub['ends_on'])) ?></dd></div>
    </dl>
    <?php if ($live): ?>
    <div class="mt-6 grid gap-3 md:grid-cols-2" x-data="{ action: '' }">
      <div class="flex flex-wrap gap-2 md:col-span-2">
        <button type="button" class="btn btn-secondary btn-sm" @click="action = 'renew'">Renovar</button>
        <button type="button" class="btn btn-secondary btn-sm" @click="action = 'plan'">Cambiar plan</button>
        <?php if ($sub['status'] === 'suspended'): ?>
          <button type="button" class="btn btn-secondary btn-sm" @click="action = 'reactivate'">Reactivar</button>
        <?php else: ?>
          <button type="button" class="btn btn-danger-soft btn-sm" @click="action = 'suspend'">Suspender</button>
        <?php endif ?>
        <button type="button" class="btn btn-danger-soft btn-sm" @click="action = 'cancel'">Cancelar servicio</button>
      </div>
      <form x-show="action === 'renew'" x-cloak method="post" action="<?= e(url("/saas/subscriptions/{$sub['id']}/renew")) ?>" class="subpanel md:col-span-2" data-confirm="¿Registrar la renovación? Se crea un nuevo periodo a partir del vencimiento.">
        <?= csrf_field() ?><?= ui_select('billing_cycle', 'Periodicidad', app()->config('labels.cycle'), $sub['billing_cycle'], ['required' => true]) ?>
        <button class="btn btn-primary btn-sm mt-3" type="submit">Renovar</button></form>
      <form x-show="action === 'plan'" x-cloak method="post" action="<?= e(url("/saas/subscriptions/{$sub['id']}/change-plan")) ?>" class="subpanel grid gap-3 sm:grid-cols-2 md:col-span-2" data-confirm="¿Cambiar el plan? El periodo actual se conserva en el historial y el nuevo inicia hoy.">
        <?= csrf_field() ?>
        <?= ui_select('plan_id', 'Nuevo plan', array_column($plans, 'name', 'id'), $sub['saas_plan_id'], ['required' => true]) ?>
        <?= ui_select('billing_cycle', 'Periodicidad', app()->config('labels.cycle'), $sub['billing_cycle'], ['required' => true]) ?>
        <?= ui_field('notes', 'Notas', '', ['wrap' => 'sm:col-span-2']) ?>
        <div><button class="btn btn-primary btn-sm" type="submit">Cambiar plan</button></div></form>
      <?php foreach (['suspend' => ['Suspender', 'La empresa solo podrá ver su suscripción y soporte.'], 'reactivate' => ['Reactivar', 'Se restablece el acceso.'], 'cancel' => ['Cancelar servicio', 'La empresa ya no podrá iniciar sesión. No se borra información.']] as $act => [$txt, $warn]): ?>
        <form x-show="action === '<?= $act ?>'" x-cloak method="post" action="<?= e(url("/saas/subscriptions/{$sub['id']}/$act")) ?>" class="subpanel md:col-span-2" data-confirm="<?= e($warn . ' ¿Continuar?') ?>">
          <?= csrf_field() ?><?= ui_field('reason', 'Motivo', '', ['required' => true, 'maxlength' => 255]) ?>
          <button class="btn <?= $act === 'reactivate' ? 'btn-primary' : 'btn-danger' ?> btn-sm mt-3" type="submit"><?= e($txt) ?></button></form>
      <?php endforeach ?>
    </div>
    <?php endif ?>
    <?php endif ?>
  </section>
  <section class="card">
    <h2 class="card-title">Contacto</h2>
    <dl class="mt-3 space-y-2 text-sm">
      <div><dt class="text-slate-500">Correo</dt><dd><?= e($org['email'] ?: '—') ?></dd></div>
      <div><dt class="text-slate-500">Teléfono</dt><dd><?= e($org['phone'] ?: '—') ?></dd></div>
      <div><dt class="text-slate-500">Dirección</dt><dd><?= e(trim(implode(', ', array_filter([$org['street'], $org['city'], $org['state'], $org['postal_code']]))) ?: '—') ?></dd></div>
      <div><dt class="text-slate-500">Zona horaria / moneda</dt><dd><?= e($org['timezone']) ?> · <?= e($org['currency']) ?></dd></div>
      <div><dt class="text-slate-500">Cliente desde</dt><dd><?= e(local_dt($org['created_at'], 'd/m/Y')) ?></dd></div>
    </dl>
  </section>
</div>

<section class="card mt-6">
  <h2 class="card-title">Límites</h2>
  <p class="card-subtitle">El valor del plan aplica salvo que definas una excepción para esta empresa (-1 = ilimitado; vacío = quitar excepción).</p>
  <div class="table-wrap mt-3"><table class="table">
    <thead><tr><th>Concepto</th><th>Efectivo</th><th>En uso</th><th>Excepción</th></tr></thead>
    <tbody>
    <?php foreach ($catalog as $k => [$labelText, $type]): ?>
      <tr>
        <td><?= e($labelText) ?></td>
        <td><?= e(feature_value($features[$k] ?? null, $type)) ?></td>
        <td><?= $type === 'limit' && $k !== 'max_members' ? (int) ($usage[$k] ?? 0) : '' ?></td>
        <td>
          <form method="post" action="<?= e(url("/saas/organizations/{$org['id']}/override")) ?>" class="flex flex-wrap items-center gap-2">
            <?= csrf_field() ?><input type="hidden" name="feature_key" value="<?= e($k) ?>">
            <?php if ($type === 'limit'): ?>
              <input name="value" value="<?= e($ov[$k]['value'] ?? '') ?>" class="input w-24 py-1" inputmode="numeric" aria-label="Excepción <?= e($labelText) ?>">
            <?php else: ?>
              <select name="value" class="input w-36 py-1" aria-label="Excepción <?= e($labelText) ?>"><option value="">Según plan</option>
                <option value="1" <?= ($ov[$k]['value'] ?? null) === '1' ? 'selected' : '' ?>>Incluido</option>
                <option value="0" <?= ($ov[$k]['value'] ?? null) === '0' ? 'selected' : '' ?>>No incluido</option></select>
            <?php endif ?>
            <input name="reason" value="<?= e($ov[$k]['reason'] ?? '') ?>" placeholder="Motivo" class="input w-40 py-1" aria-label="Motivo">
            <button class="btn btn-secondary btn-sm" type="submit">Guardar</button>
          </form>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
</section>

<div class="mt-6 grid gap-6 lg:grid-cols-2">
  <section class="card"><h2 class="card-title">Sucursales (<?= count($branches) ?>)</h2>
    <ul class="mt-3 divide-y divide-slate-100 text-sm">
      <?php foreach ($branches as $b): ?><li class="flex justify-between py-2"><span><?= e($b['name']) ?> <span class="text-slate-500"><?= e($b['city'] ?? '') ?></span></span><?= ui_badge(label('branch_status', $b['status']), status_tone($b['status'])) ?></li><?php endforeach ?>
    </ul></section>
  <section class="card"><h2 class="card-title">Usuarios (<?= count($users) ?>)</h2>
    <ul class="mt-3 divide-y divide-slate-100 text-sm">
      <?php foreach ($users as $u): ?><li class="flex justify-between gap-2 py-2"><span><?= e($u['name']) ?> <span class="text-slate-500"><?= e($u['email']) ?></span></span>
        <span class="whitespace-nowrap"><?= $u['mfa_enabled_at'] ? ui_badge('2 pasos', 'green') : '' ?> <?= ui_badge(label('user_status', $u['status']), status_tone($u['status'])) ?></span></li><?php endforeach ?>
    </ul></section>
</div>

<section class="card mt-6">
  <h2 class="card-title">Historial de suscripciones</h2>
  <div class="table-wrap mt-3"><table class="table">
    <thead><tr><th>Fecha</th><th>Movimiento</th><th>Plan</th><th>Precio</th><th>Vigencia</th><th>De → a</th><th>Por</th><th>Detalle</th></tr></thead>
    <tbody>
    <?php foreach ($history as $h): $data = json_decode((string) $h['data'], true) ?: []; ?>
      <tr><td class="whitespace-nowrap"><?= e(local_dt($h['created_at'])) ?></td><td><?= e(label('sub_event', $h['type'])) ?></td>
        <td><?= e($h['plan_name']) ?> · <?= e(label('cycle', $h['billing_cycle'])) ?></td><td><?= e(money($h['price'])) ?></td>
        <td class="whitespace-nowrap"><?= e(local_date($h['starts_on'])) ?> – <?= e(local_date($h['ends_on'])) ?></td>
        <td><?= e(label('sub_status', $h['from_status'])) ?> → <?= e(label('sub_status', $h['to_status'])) ?></td>
        <td><?= e($h['user_name'] ?? 'Sistema') ?></td><td class="text-xs text-slate-500"><?= e($data['reason'] ?? '') ?></td></tr>
    <?php endforeach ?>
    </tbody>
  </table></div>
</section>
