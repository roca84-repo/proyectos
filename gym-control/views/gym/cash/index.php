<?php
App\Core\View::extend('layouts/app', ['title' => 'Caja', 'breadcrumbs' => [['Caja', null]]]);
$kinds = App\Domain\Cash\CashService::KINDS;
?>
<div class="page-header"><div><h1 class="page-title">Caja</h1><p class="page-subtitle">Sucursal activa. Cambia de sucursal en la barra superior.</p></div></div>

<?php if (!$open): ?>
  <section class="card max-w-xl">
    <h2 class="card-title">Abrir caja</h2>
    <p class="card-subtitle">Cuenta el efectivo con el que inicias el turno.</p>
    <?php if (!can('cash.create')): ?><p class="mt-3 text-sm text-slate-600">No tienes permiso para abrir caja.</p>
    <?php elseif (!$registers): ?><p class="mt-3 text-sm text-slate-600">Esta sucursal no tiene cajas registradas.</p>
    <?php else: ?>
    <form method="post" action="<?= e(url('/app/cash/open')) ?>" class="mt-4 grid gap-4 sm:grid-cols-2" data-loading>
      <?= csrf_field() ?>
      <?= ui_select('cash_register_id', 'Caja', array_column($registers, 'name', 'id'), null, ['required' => true]) ?>
      <?= ui_field('opening_amount', 'Fondo inicial (efectivo)', '0.00', ['type' => 'number', 'step' => '0.01', 'min' => 0, 'required' => true]) ?>
      <div><button class="btn btn-primary" type="submit">Abrir caja</button></div>
    </form>
    <?php endif ?>
  </section>
<?php else: $t = $open['live']; ?>
  <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
    <div class="stat lg:col-span-1"><p class="stat-label">Turno</p><p class="stat-value text-xl"><?= e($open['folio']) ?></p>
      <p class="stat-foot"><?= e($open['register_name']) ?> · abrió <?= e($open['opened_by_name']) ?> <?= e(local_dt($open['opened_at'], 'H:i')) ?></p></div>
    <div class="stat"><p class="stat-label">Efectivo esperado</p><p class="stat-value"><?= e(money($t['expected_cash'])) ?></p><p class="stat-foot">Incluye fondo de <?= e(money($t['opening'])) ?></p></div>
    <?php foreach (['transfer', 'card', 'terminal'] as $k): ?>
      <div class="stat"><p class="stat-label"><?= e($kinds[$k]) ?></p><p class="stat-value"><?= e(money($t['by_kind'][$k])) ?></p></div>
    <?php endforeach ?>
  </div>

  <?php if (can('cash.create')): ?>
  <div class="mt-6 grid gap-6 lg:grid-cols-3">
    <form method="post" action="<?= e(url('/app/cash/movement')) ?>" class="card space-y-3" data-loading>
      <?= csrf_field() ?><h2 class="card-title">Entrada o retiro de efectivo</h2>
      <?= ui_select('type', 'Tipo', ['income' => 'Entrada', 'withdrawal' => 'Retiro'], null, ['required' => true]) ?>
      <?= ui_field('amount', 'Importe', '', ['type' => 'number', 'step' => '0.01', 'min' => '0.01', 'required' => true]) ?>
      <?= ui_field('description', 'Motivo', '', ['required' => true]) ?>
      <button class="btn btn-secondary w-full">Registrar</button>
    </form>
    <form method="post" action="<?= e(url('/app/cash/count')) ?>" class="card space-y-3" data-loading>
      <?= csrf_field() ?><h2 class="card-title">Arqueo</h2><p class="card-subtitle">Cuenta el efectivo sin cerrar el turno.</p>
      <?= ui_field('counted', 'Efectivo contado', '', ['type' => 'number', 'step' => '0.01', 'min' => 0, 'required' => true]) ?>
      <?= ui_field('notes', 'Notas', '') ?>
      <button class="btn btn-secondary w-full">Registrar arqueo</button>
    </form>
    <form method="post" action="<?= e(url("/app/cash/sessions/{$open['id']}/close")) ?>" class="card space-y-3 ring-2 ring-brand-200" data-confirm="Al cerrar, el corte queda definitivo y no se puede modificar. ¿Cerrar la caja?">
      <?= csrf_field() ?><h2 class="card-title">Cerrar caja (corte)</h2><p class="card-subtitle">Transferencias y tarjeta se reportan aparte; aquí cuentas solo efectivo.</p>
      <?= ui_field('counted', 'Efectivo contado', '', ['type' => 'number', 'step' => '0.01', 'min' => 0, 'required' => true]) ?>
      <?= ui_field('notes', 'Observaciones', '') ?>
      <button class="btn btn-primary w-full">Cerrar caja</button>
    </form>
  </div>
  <?php endif ?>

  <section class="card mt-6 p-0">
    <div class="flex items-center justify-between px-5 py-4"><h2 class="card-title">Movimientos del turno</h2><a class="link text-sm" href="<?= e(url("/app/cash/sessions/{$open['id']}")) ?>">Ver detalle</a></div>
    <div class="table-wrap"><table class="table text-sm">
      <thead><tr><th>Hora</th><th>Tipo</th><th>Método</th><th>Descripción</th><th>Usuario</th><th class="text-right">Importe</th></tr></thead>
      <tbody>
      <?php foreach (array_reverse(array_slice($open['movements'], -20)) as $m): ?>
        <tr><td><?= e(local_dt($m['created_at'], 'H:i')) ?></td><td><?= e(label('cash_movement', $m['type'])) ?></td><td><?= e($kinds[$m['method_kind']] ?? $m['method_kind']) ?></td>
          <td><?= e($m['description']) ?></td><td><?= e($m['user_name']) ?></td><td class="text-right font-medium <?= (float) $m['amount'] < 0 ? 'text-red-700' : '' ?>"><?= e(money($m['amount'])) ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
  </section>
<?php endif ?>

<section class="card mt-6 p-0">
  <h2 class="card-title px-5 py-4">Cortes recientes</h2>
  <div class="table-wrap"><table class="table text-sm">
    <thead><tr><th>Folio</th><th>Caja</th><th>Abrió</th><th>Apertura</th><th>Cierre</th><th class="text-right">Esperado</th><th class="text-right">Contado</th><th class="text-right">Diferencia</th></tr></thead>
    <tbody>
    <?php foreach (array_slice($sessions, 0, 20) as $s): ?>
      <tr><td class="font-mono"><a class="link" href="<?= e(url("/app/cash/sessions/{$s['id']}")) ?>"><?= e($s['folio']) ?></a></td><td><?= e($s['register_name']) ?></td><td><?= e($s['opened_by_name']) ?></td>
        <td><?= e(local_dt($s['opened_at'])) ?></td><td><?= $s['status'] === 'open' ? ui_badge('Abierta', 'blue') : e(local_dt($s['closed_at'])) ?></td>
        <td class="text-right"><?= $s['expected_cash'] !== null ? e(money($s['expected_cash'])) : '—' ?></td><td class="text-right"><?= $s['counted_cash'] !== null ? e(money($s['counted_cash'])) : '—' ?></td>
        <td class="text-right font-medium <?= (float) $s['difference'] != 0 ? 'text-red-700' : '' ?>"><?= $s['difference'] !== null ? e(money($s['difference'])) : '—' ?></td></tr>
    <?php endforeach ?>
    <?php if (!$sessions): ?><tr><td colspan="8" class="text-center text-slate-500">Sin cortes.</td></tr><?php endif ?>
    </tbody>
  </table></div>
</section>
