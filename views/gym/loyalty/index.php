<?php
App\Core\View::extend('layouts/app', ['title' => 'Fidelización', 'breadcrumbs' => [['Fidelización', null]]]);
$sen = implode(', ', array_map(fn ($m, $p) => "$m:$p", array_keys($rules['seniority']), $rules['seniority']));
$edit = can('loyalty.update');
$rstatus = ['issued' => ['Por entregar', 'blue'], 'used' => ['Entregada', 'green'], 'cancelled' => ['Cancelada', 'gray'], 'expired' => ['Vencida', 'gray']];
?>
<div class="page-header">
  <div><h1 class="page-title">Fidelización</h1>
    <p class="page-subtitle"><?= $rules['enabled'] ? 'Activa' : 'Desactivada' ?> · <?= number_format($issued) ?> puntos otorgados · <?= number_format($outstanding) ?> puntos por canjear</p></div>
</div>
<?php if (!$rules['enabled']): ?><div class="alert alert-warning mb-4">El programa está desactivado: no se otorgan puntos. Actívalo en «Reglas».</div><?php endif ?>
<div class="grid gap-6 xl:grid-cols-3">
  <form method="post" action="<?= e(url('/app/loyalty/rules')) ?>" class="card space-y-3 xl:col-span-1" data-loading>
    <?= csrf_field() ?><h2 class="card-title">Reglas</h2>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" class="checkbox" <?= $rules['enabled'] ? 'checked' : '' ?> <?= $edit ? '' : 'disabled' ?>> Programa de puntos activo</label>
    <div class="grid grid-cols-2 gap-3">
      <?= ui_field('points_per_100', 'Puntos por cada $100 pagados', $rules['points_per_100'], ['type' => 'number', 'min' => 0]) ?>
      <?= ui_field('visit_points', 'Puntos por visita (1 al día)', $rules['visit_points'], ['type' => 'number', 'min' => 0]) ?>
      <?= ui_field('renewal_bonus', 'Bono por renovar', $rules['renewal_bonus'], ['type' => 'number', 'min' => 0, 'help' => 'Doble si renueva antes de vencer.']) ?>
      <?= ui_field('referral_points', 'Por recomendar a un socio', $rules['referral_points'], ['type' => 'number', 'min' => 0, 'help' => 'Con el primer pago del recomendado.']) ?>
      <?= ui_field('birthday_points', 'Regalo de cumpleaños', $rules['birthday_points'], ['type' => 'number', 'min' => 0]) ?>
      <?= ui_field('expiry_months', 'Vencen tras meses sin actividad', $rules['expiry_months'], ['type' => 'number', 'min' => 0, 'help' => '0 = no vencen.']) ?>
    </div>
    <?= ui_field('seniority', 'Reconocimientos por antigüedad (meses:puntos)', $sen, ['help' => 'Ejemplo: 6:100, 12:250, 24:500. Se otorgan una sola vez.']) ?>
    <?php if ($edit): ?><button class="btn btn-primary w-full">Guardar reglas</button><?php endif ?>
  </form>

  <div class="space-y-6 xl:col-span-2">
    <section id="recompensas" class="card">
      <h2 class="card-title">Recompensas</h2>
      <?php if (!$rewards): ?><p class="mt-2 text-sm text-slate-500">Aún no hay recompensas. Ejemplos: una semana gratis, un shaker, una clase personal.</p><?php else: ?>
      <div class="table-wrap -mx-5 mt-2"><table class="table text-sm">
        <thead><tr><th>Recompensa</th><th class="text-right">Puntos</th><th class="text-right">Canjes</th><th>Condiciones</th><th>Estado</th></tr></thead>
        <tbody><?php foreach ($rewards as $rw): ?>
          <tr><td class="font-medium"><?= e($rw['name']) ?><p class="text-xs font-normal text-slate-500"><?= e($rw['description'] ?? '') ?></p></td>
            <td class="text-right"><?= number_format((int) $rw['points_cost']) ?></td>
            <td class="text-right"><?= (int) $rw['redeemed'] ?><?= $rw['stock'] !== null ? ' / ' . (int) $rw['stock'] : '' ?></td>
            <td class="text-xs text-slate-600"><?= $rw['once_per_member'] ? 'Una vez por socio · ' : '' ?>entrega en <?= (int) $rw['redeem_days'] ?> días<?= $rw['valid_until'] ? ' · hasta ' . e(local_date($rw['valid_until'])) : '' ?></td>
            <td><?= ui_badge($rw['status'] === 'active' ? 'Activa' : 'Inactiva', status_tone($rw['status'])) ?></td></tr>
        <?php endforeach ?></tbody>
      </table></div>
      <?php endif ?>
      <?php if ($edit): ?>
      <details class="mt-3"><summary class="cursor-pointer text-sm font-medium text-brand-700">Nueva recompensa</summary>
        <form method="post" action="<?= e(url('/app/loyalty/rewards')) ?>" class="mt-3 grid gap-3 sm:grid-cols-3" data-loading><?= csrf_field() ?>
          <?= ui_field('name', 'Nombre', '', ['required' => true, 'maxlength' => 120]) ?>
          <?= ui_field('points_cost', 'Puntos', '', ['type' => 'number', 'min' => 1, 'required' => true]) ?>
          <?= ui_field('stock', 'Existencia (opcional)', '', ['type' => 'number', 'min' => 0]) ?>
          <?= ui_field('description', 'Descripción', '', ['maxlength' => 500, 'wrap' => 'sm:col-span-3']) ?>
          <?= ui_field('valid_until', 'Disponible hasta', '', ['type' => 'date']) ?>
          <?= ui_field('redeem_days', 'Días para entregarla', 30, ['type' => 'number', 'min' => 1]) ?>
          <label class="flex items-center gap-2 self-end pb-2 text-sm"><input type="checkbox" name="once_per_member" value="1" class="checkbox"> Una vez por socio</label>
          <button class="btn btn-secondary sm:col-span-3">Agregar recompensa</button>
        </form></details>
      <?php endif ?>
    </section>

    <section id="cupones" class="card">
      <h2 class="card-title">Cupones</h2><p class="card-subtitle">Se aplican en el punto de venta escribiendo el código. Cada uso queda registrado y no se rebasan los límites.</p>
      <?php if ($coupons): ?>
      <div class="table-wrap -mx-5 mt-2"><table class="table text-sm">
        <thead><tr><th>Código</th><th>Descuento</th><th class="text-right">Usos</th><th>Vigencia</th><th></th></tr></thead>
        <tbody><?php foreach ($coupons as $c): ?>
          <tr class="<?= $c['status'] === 'active' ? '' : 'opacity-60' ?>"><td class="font-mono font-medium"><?= e($c['code']) ?><p class="font-sans text-xs text-slate-500"><?= e($c['description'] ?? '') ?></p></td>
            <td><?= $c['discount_type'] === 'percent' ? rtrim(rtrim((string) $c['value'], '0'), '.') . '%' : e(money($c['value'])) ?></td>
            <td class="text-right"><?= (int) $c['uses'] ?><?= $c['max_uses'] !== null ? ' / ' . (int) $c['max_uses'] : '' ?></td>
            <td class="text-xs"><?= $c['valid_from'] ? e(local_date($c['valid_from'])) : 'desde hoy' ?> – <?= $c['valid_until'] ? e(local_date($c['valid_until'])) : 'sin fin' ?></td>
            <td class="text-right"><?php if ($edit): ?><?= ui_post_button("/app/loyalty/coupons/{$c['id']}/toggle", $c['status'] === 'active' ? 'Desactivar' : 'Activar', '', 'btn btn-secondary btn-sm') ?><?php endif ?></td></tr>
        <?php endforeach ?></tbody>
      </table></div>
      <?php endif ?>
      <?php if ($edit): ?>
      <details class="mt-3"><summary class="cursor-pointer text-sm font-medium text-brand-700">Nuevo cupón</summary>
        <form method="post" action="<?= e(url('/app/loyalty/coupons')) ?>" class="mt-3 grid gap-3 sm:grid-cols-4" data-loading><?= csrf_field() ?>
          <?= ui_field('code', 'Código', '', ['required' => true, 'maxlength' => 30, 'placeholder' => 'VERANO10']) ?>
          <?= ui_select('discount_type', 'Tipo', ['percent' => 'Porcentaje', 'amount' => 'Importe fijo'], 'percent') ?>
          <?= ui_field('value', 'Valor', '', ['type' => 'number', 'step' => '0.01', 'min' => '0.01', 'required' => true]) ?>
          <?= ui_field('max_uses', 'Usos máximos', '', ['type' => 'number', 'min' => 1]) ?>
          <?= ui_field('description', 'Descripción', '', ['maxlength' => 255, 'wrap' => 'sm:col-span-2']) ?>
          <?= ui_field('valid_from', 'Desde', '', ['type' => 'date']) ?><?= ui_field('valid_until', 'Hasta', '', ['type' => 'date']) ?>
          <button class="btn btn-secondary sm:col-span-4">Crear cupón</button>
        </form></details>
      <?php endif ?>
    </section>

    <div class="grid gap-6 lg:grid-cols-2">
      <section class="card">
        <h2 class="card-title">Canjes recientes</h2>
        <?php if (!$redemptions): ?><p class="mt-2 text-sm text-slate-500">Sin canjes. Se hacen desde el expediente del socio, pestaña «Puntos».</p><?php else: ?>
        <ul class="mt-2 divide-y divide-slate-100 text-sm">
          <?php foreach (array_slice($redemptions, 0, 12) as $x): ?>
            <li class="flex items-center justify-between gap-2 py-2"><span><a class="link" href="<?= e(url("/app/members/{$x['member_id']}?tab=puntos")) ?>"><?= e($x['member_name']) ?></a> · <?= e($x['reward']) ?>
              <span class="font-mono text-xs text-slate-500"><?= e($x['code']) ?></span></span><?= ui_badge(...$rstatus[$x['status']]) ?></li>
          <?php endforeach ?>
        </ul><?php endif ?>
      </section>
      <section class="card">
        <h2 class="card-title">Socios con más puntos</h2>
        <?php if (!$top): ?><p class="mt-2 text-sm text-slate-500">Aún no hay puntos otorgados.</p><?php else: ?>
        <ol class="mt-2 divide-y divide-slate-100 text-sm">
          <?php foreach ($top as $i => $t): ?><li class="flex justify-between py-1.5"><a class="link" href="<?= e(url("/app/members/{$t['id']}?tab=puntos")) ?>"><?= $i + 1 ?>. <?= e($t['first_name'] . ' ' . $t['last_name']) ?></a><span class="font-medium"><?= number_format((int) $t['points']) ?></span></li><?php endforeach ?>
        </ol><?php endif ?>
      </section>
    </div>
  </div>
</div>
