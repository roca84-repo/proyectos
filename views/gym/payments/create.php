<?php
App\Core\View::extend('layouts/app', ['title' => 'Cobrar', 'breadcrumbs' => [['Cobrar', null]]]);
$pre = $preselect ? [$preselect] : array_map(fn ($r) => (int) $r['id'], $receivables);
$recJson = array_map(fn ($r) => ['id' => (int) $r['id'], 'balance' => (float) $r['balance']], $receivables);
$methodsJson = array_map(fn ($m) => ['id' => (int) $m['id'], 'ref' => (bool) $m['requires_reference'], 'kind' => $m['kind']], $methods);
?>
<div class="page-header"><div><h1 class="page-title">Cobrar</h1>
  <p class="page-subtitle"><?= $session ? 'Caja abierta: ' . e($session['register_name']) . ' · ' . e($session['folio']) : '' ?></p></div></div>

<?php if (!$session): ?>
  <div class="alert alert-warning mb-6">No hay caja abierta en esta sucursal. <?php if (can('cash.create')): ?><a class="link" href="<?= e(url('/app/cash')) ?>">Abre la caja</a> para poder cobrar.<?php else: ?>Pide a un responsable que abra la caja.<?php endif ?></div>
<?php endif ?>

<?php if (!$member): ?>
  <form method="get" class="card mb-4 flex gap-3" role="search">
    <input type="search" name="q" value="<?= e($q) ?>" class="input text-base" placeholder="Nombre, número de socio o teléfono" autofocus aria-label="Buscar socio">
    <button class="btn btn-primary" type="submit"><?= icon('search', 'h-4 w-4') ?> Buscar</button>
  </form>
  <?php if ($q !== ''): ?>
    <?php if (!$found): ?><?= ui_empty('Sin resultados', 'Revisa el nombre o número.', can('members.create') ? '/app/members/create' : '', 'Registrar socio') ?>
    <?php else: ?>
      <ul class="card divide-y divide-slate-100 p-0">
        <?php foreach ($found as $m): ?>
          <li><a href="<?= e(url('/app/payments/create?member_id=' . $m['id'])) ?>" class="flex items-center justify-between gap-3 px-5 py-3 hover:bg-slate-50">
            <span><span class="font-mono text-slate-500">#<?= (int) $m['member_number'] ?></span> <span class="font-medium"><?= e($m['first_name'] . ' ' . $m['last_name']) ?></span>
              <span class="text-sm text-slate-500"><?= e($m['phone'] ?? '') ?></span></span>
            <span class="flex items-center gap-2"><?= (float) $m['balance'] > 0 ? '<span class="font-medium text-red-700">' . e(money($m['balance'])) . '</span>' : '' ?><?= ui_badge(label('member_status', $m['status']), status_tone($m['status'])) ?></span></a></li>
        <?php endforeach ?>
      </ul>
    <?php endif ?>
  <?php endif ?>
<?php else: ?>
<form method="post" action="<?= e(url('/app/payments')) ?>" class="grid gap-6 lg:grid-cols-3" data-loading
  x-data="cobro(<?= e(json_encode(['recs' => $recJson, 'selected' => $pre, 'methods' => $methodsJson])) ?>)">
  <?= csrf_field() ?>
  <input type="hidden" name="member_id" value="<?= (int) $member['id'] ?>">
  <input type="hidden" name="idempotency_key" value="<?= e($idempotency) ?>">
  <section class="card lg:col-span-2 p-0">
    <div class="flex items-center justify-between px-5 py-4">
      <div><p class="text-lg font-semibold">#<?= (int) $member['member_number'] ?> <?= e($member['first_name'] . ' ' . $member['last_name']) ?></p>
        <p class="text-sm text-slate-500">Debe <?= e(money($balance['owed'])) ?><?= $balance['credit'] > 0 ? ' · saldo a favor ' . e(money($balance['credit'])) : '' ?></p></div>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('/app/payments/create')) ?>">Otro socio</a>
    </div>
    <?php if (!$receivables): ?>
      <p class="px-5 pb-5 text-sm text-slate-600">No tiene cuentas pendientes. Lo que cobres quedará como <b>anticipo</b> (saldo a favor). <a class="link" href="<?= e(url("/app/members/{$member['id']}?tab=membresias")) ?>">Vender o renovar membresía</a></p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th class="w-10"></th><th>Concepto</th><th>Vence</th><th class="text-right">Saldo</th></tr></thead>
      <tbody>
      <?php foreach ($receivables as $r): ?>
        <tr><td><input type="checkbox" name="receivable_ids[]" value="<?= (int) $r['id'] ?>" class="checkbox" x-model.number="selected" aria-label="Pagar <?= e($r['folio']) ?>"></td>
          <td><span class="font-mono text-xs text-slate-500"><?= e($r['folio']) ?></span> <?= e($r['description']) ?></td>
          <td><?= e(local_date($r['due_on'])) ?></td><td class="text-right font-medium"><?= e(money($r['balance'])) ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
    <?php endif ?>
  </section>
  <section class="card h-fit space-y-4">
    <div><label class="label" for="amount">Importe recibido <span class="text-red-600">*</span></label>
      <input id="amount" name="amount" type="number" step="0.01" min="0.01" required class="input text-2xl font-semibold" x-model="amount" inputmode="decimal">
      <p class="help" x-show="selectedTotal() > 0">Seleccionado: <span x-text="fmt(selectedTotal())"></span></p>
      <p class="help font-medium text-amber-700" x-show="amount > 0 && amount < selectedTotal()" x-cloak>Pago parcial: quedará saldo pendiente.</p>
      <p class="help font-medium text-brand-700" x-show="amount > selectedTotal() && selectedTotal() > 0" x-cloak>El excedente queda como anticipo.</p>
      <?php if (error('amount')): ?><p class="error-text"><?= e(error('amount')) ?></p><?php endif ?></div>
    <div><span class="label">Método</span>
      <div class="grid grid-cols-2 gap-2">
        <?php foreach ($methods as $i => $m): ?>
          <label class="check-card justify-center"><input type="radio" name="payment_method_id" value="<?= (int) $m['id'] ?>" class="sr-only" x-model.number="method" <?= $i === 0 ? 'checked' : '' ?> required>
            <span><?= e($m['name']) ?></span></label>
        <?php endforeach ?>
      </div></div>
    <div x-show="needsRef()" x-cloak><?= ui_field('reference', 'Referencia / autorización', '', ['maxlength' => 100]) ?></div>
    <?= ui_field('notes', 'Nota (opcional)', '', ['maxlength' => 255]) ?>
    <button class="btn btn-primary w-full py-3 text-base" type="submit" <?= $session ? '' : 'disabled' ?>>Registrar pago <span x-show="amount > 0" x-text="fmt(amount)"></span></button>
  </section>
</form>
<?php endif ?>
