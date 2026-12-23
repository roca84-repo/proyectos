<?php
App\Core\View::extend('layouts/app', ['title' => 'Cobrar', 'breadcrumbs' => [['Cobrar', null]]]);
$pre = $preselect ? [$preselect] : array_map(fn ($r) => (int) $r['id'], $receivables);
$recJson = array_map(fn ($r) => ['id' => (int) $r['id'], 'balance' => (float) $r['balance']], $receivables);
$methodsJson = array_map(fn ($m) => ['id' => (int) $m['id'], 'ref' => (bool) $m['requires_reference'], 'kind' => $m['kind']], $methods);
$saleCfg = null;
if ($sale && $sale['plans']) {
    $old = fn ($k, $d) => old($k, $d);
    $saleCfg = [
        'plans' => array_map(fn ($p) => ['id' => (int) $p['id'], 'name' => $p['name'], 'price' => (float) $p['price'], 'type' => $p['duration_type'],
            'days' => $p['duration_days'] ? (int) $p['duration_days'] : null], $sale['plans']),
        'on' => (bool) $old('sell', ($receivables ?? []) ? '' : '1'),
        'plan' => (int) $old('membership_plan_id', $sale['plan_id'] ?? ($sale['plans'][0]['id'] ?? 0)),
        'start' => (string) $old('starts_on', $sale['starts_on']), 'discount' => (string) $old('discount', ''),
    ];
}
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
  x-data="cobro(<?= e(json_encode(['recs' => $recJson, 'selected' => $pre, 'methods' => $methodsJson, 'sale' => $saleCfg])) ?>)">
  <?= csrf_field() ?>
  <input type="hidden" name="member_id" value="<?= (int) $member['id'] ?>">
  <input type="hidden" name="idempotency_key" value="<?= e($idempotency) ?>">
  <div class="space-y-6 lg:col-span-2">
  <section class="card p-0">
    <div class="flex items-center justify-between px-5 py-4">
      <div><p class="text-lg font-semibold">#<?= (int) $member['member_number'] ?> <?= e($member['first_name'] . ' ' . $member['last_name']) ?></p>
        <p class="text-sm text-slate-500">Debe <?= e(money($balance['owed'])) ?><?= $balance['credit'] > 0 ? ' · saldo a favor ' . e(money($balance['credit'])) : '' ?></p></div>
      <a class="btn btn-secondary btn-sm" href="<?= e(url('/app/payments/create')) ?>">Otro socio</a>
    </div>
    <?php if (!$receivables): ?>
      <p class="px-5 pb-5 text-sm text-slate-600">No tiene cuentas pendientes.<?= $saleCfg ? ' Elige abajo el plan que va a pagar, o lo que cobres quedará como <b>anticipo</b> (saldo a favor).' : ' Lo que cobres quedará como <b>anticipo</b> (saldo a favor).' ?></p>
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
  <?php if ($saleCfg): ?>
  <section class="card space-y-4" :class="sale.on ? 'ring-2 ring-brand-500' : ''">
    <label class="flex cursor-pointer items-center justify-between gap-3">
      <span><span class="card-title">Vender membresía</span>
        <span class="block text-sm text-slate-500"><?php if ($sale['current_end']): ?>Su membresía <?= $sale['current_status'] === 'expired' ? 'venció' : 'vence' ?> el <?= e(local_date($sale['current_end'])) ?>.<?php else: ?>No tiene membresía.<?php endif ?></span></span>
      <input type="checkbox" name="sell" value="1" class="checkbox h-5 w-5" x-model="sale.on">
    </label>
    <div class="grid gap-4 sm:grid-cols-2" x-show="sale.on" x-cloak>
      <div class="sm:col-span-2"><label class="label" for="membership_plan_id">Plan <span class="text-red-600">*</span></label>
        <select id="membership_plan_id" name="membership_plan_id" class="input" x-model.number="sale.plan" :disabled="!sale.on">
          <?php foreach ($saleCfg['plans'] as $p): ?><option value="<?= $p['id'] ?>"><?= e($p['name']) ?> · <?= e(money($p['price'])) ?></option><?php endforeach ?>
        </select>
        <?php if ($e = error('membership_plan_id')): ?><p class="error-text"><?= e($e) ?></p><?php endif ?></div>
      <div><label class="label" for="starts_on">Fecha de inicio <span class="text-red-600">*</span></label>
        <input id="starts_on" name="starts_on" type="date" class="input" x-model="sale.start" :disabled="!sale.on">
        <p class="help" x-show="saleEnd()">Vigente hasta el <b x-text="saleEnd()"></b></p>
        <?php if ($e = error('starts_on')): ?><p class="error-text"><?= e($e) ?></p><?php endif ?></div>
      <div><label class="label" for="discount">Descuento</label>
        <input id="discount" name="discount" type="number" step="0.01" min="0" class="input" x-model="sale.discount" inputmode="decimal" placeholder="0.00" :disabled="!sale.on">
        <?php if ($e = error('discount')): ?><p class="error-text"><?= e($e) ?></p><?php endif ?></div>
      <div class="sm:col-span-2" x-show="Number(sale.discount) > 0" x-cloak><?= ui_field('discount_reason', 'Motivo del descuento', (string) old('discount_reason', ''), ['maxlength' => 255, 'required' => false]) ?></div>
      <p class="sm:col-span-2 rounded-lg bg-slate-50 px-3 py-2 text-sm">Cargo de la membresía: <b x-text="fmt(saleTotal())"></b></p>
    </div>
  </section>
  <?php endif ?>
  </div>
  <section class="card h-fit space-y-4">
    <div><label class="label" for="amount">Importe recibido <span class="text-red-600">*</span></label>
      <input id="amount" name="amount" type="number" step="0.01" min="0.01" required class="input text-2xl font-semibold" x-model="amount" inputmode="decimal">
      <p class="help" x-show="dueTotal() > 0">A pagar: <span x-text="fmt(dueTotal())"></span><span x-show="saleTotal() > 0 && selectedTotal() > 0"> (incluye <span x-text="fmt(saleTotal())"></span> de la membresía)</span></p>
      <p class="help font-medium text-amber-700" x-show="amount > 0 && amount < dueTotal()" x-cloak>Pago parcial: quedará saldo pendiente.</p>
      <p class="help font-medium text-brand-700" x-show="amount > dueTotal() && dueTotal() > 0" x-cloak>El excedente queda como anticipo.</p>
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
    <button class="btn btn-primary w-full py-3 text-base" type="submit" <?= $session ? '' : 'disabled' ?>><span x-text="sale.on ? 'Vender y cobrar' : 'Registrar pago'">Registrar pago</span> <span x-show="amount > 0" x-text="fmt(amount)"></span></button>
  </section>
</form>
<?php endif ?>
