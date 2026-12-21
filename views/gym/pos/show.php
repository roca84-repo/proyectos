<?php
App\Core\View::extend('layouts/app', ['title' => 'Venta ' . $s['folio'], 'breadcrumbs' => [['Ventas', '/app/pos/sales'], [$s['folio'], null]]]);
$customer = $s['member_id'] ? '#' . (int) $s['member_number'] . ' ' . $s['member_name'] : ($s['customer_name'] ?: 'Público en general');
$pending = array_sum(array_map(fn ($i) => (int) $i['quantity'] - (int) $i['returned_qty'], $s['items']));
$canReturn = can('pos.cancel') && $pending > 0 && $session && (int) $session['branch_id'] === (int) $s['branch_id'];
?>
<div class="page-header">
  <div><h1 class="page-title">Venta <?= e($s['folio']) ?></h1>
    <p class="page-subtitle"><?php if ($s['member_id']): ?><a class="link" href="<?= e(url("/app/members/{$s['member_id']}")) ?>"><?= e($customer) ?></a><?php else: ?><?= e($customer) ?><?php endif ?>
      · <?= e(local_dt($s['created_at'])) ?></p></div>
  <div class="flex flex-wrap gap-2"><?= ui_badge(label('sale_status', $s['status']), $s['status'] === 'completed' ? 'green' : ($s['status'] === 'returned' ? 'red' : 'yellow')) ?>
    <a class="btn btn-secondary" href="<?= e(url("/app/pos/sales/{$s['id']}/ticket")) ?>" target="_blank" rel="noopener"><?= icon('receipt', 'h-4 w-4') ?> Ticket</a>
    <?php if (can('pos.create')): ?><a class="btn btn-primary" href="<?= e(url('/app/pos')) ?>"><?= icon('cart', 'h-4 w-4') ?> Nueva venta</a><?php endif ?></div>
</div>
<?php if ($isNew && (float) $s['received'] > 0 && (float) $s['received'] > (float) $s['total']): ?>
  <div class="mb-4 rounded-xl bg-emerald-50 p-4 text-emerald-900"><p class="text-sm">Cambio a entregar</p><p class="text-3xl font-semibold"><?= e(money((float) $s['received'] - (float) $s['total'])) ?></p></div>
<?php endif ?>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card lg:col-span-2">
    <div class="table-wrap -mx-5"><table class="table text-sm">
      <thead><tr><th>Producto</th><th class="text-right">Cant.</th><th class="text-right">Precio</th><th class="text-right">Importe</th></tr></thead>
      <tbody>
      <?php foreach ($s['items'] as $i): ?>
        <tr><td><?= e($i['description']) ?><p class="font-mono text-xs text-slate-500"><?= e($i['sku']) ?></p>
            <?php if ((int) $i['returned_qty'] > 0): ?><p class="text-xs text-red-700"><?= (int) $i['returned_qty'] ?> devuelta(s)</p><?php endif ?></td>
          <td class="text-right"><?= (int) $i['quantity'] ?></td><td class="text-right"><?= e(money($i['unit_price'])) ?></td><td class="text-right"><?= e(money($i['total'])) ?></td></tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
    <dl class="mt-4 ml-auto max-w-xs space-y-1 text-sm">
      <div class="flex justify-between"><dt class="text-slate-500">Subtotal</dt><dd><?= e(money($s['subtotal'])) ?></dd></div>
      <?php if ((float) $s['discount'] > 0): ?><div class="flex justify-between"><dt class="text-slate-500">Descuento</dt><dd>−<?= e(money($s['discount'])) ?></dd></div><?php endif ?>
      <div class="flex justify-between text-base font-semibold"><dt>Total</dt><dd><?= e(money($s['total'])) ?></dd></div>
      <?php if ((float) $s['refunded'] > 0): ?><div class="flex justify-between text-red-700"><dt>Devuelto</dt><dd>−<?= e(money($s['refunded'])) ?></dd></div><?php endif ?>
    </dl>
    <dl class="mt-6 grid gap-4 border-t border-slate-100 pt-4 text-sm sm:grid-cols-3">
      <div><dt class="text-slate-500">Método</dt><dd><?= e($s['method_name']) ?><?= $s['reference'] ? ' · ' . e($s['reference']) : '' ?></dd></div>
      <div><dt class="text-slate-500">Vendió</dt><dd><?= e($s['seller']) ?> · <?= e($s['branch_name']) ?></dd></div>
      <div><dt class="text-slate-500">Caja</dt><dd><?php if (can('cash.view')): ?><a class="link" href="<?= e(url("/app/cash/sessions/{$s['cash_session_id']}")) ?>"><?= e($s['session_folio']) ?></a><?php else: ?><?= e($s['session_folio']) ?><?php endif ?></dd></div>
      <?php if ((float) $s['discount'] > 0): ?><div class="sm:col-span-3"><dt class="text-slate-500">Descuento autorizado por</dt><dd><?= e($s['discount_by']) ?> · <?= e($s['discount_reason']) ?></dd></div><?php endif ?>
    </dl>
    <?php if ($s['returns']): ?>
      <h2 class="card-title mt-6">Devoluciones</h2>
      <ul class="mt-2 divide-y divide-slate-100 text-sm">
        <?php foreach ($s['returns'] as $rt): ?><li class="flex justify-between py-2"><span><span class="font-mono text-xs text-slate-500"><?= e($rt['folio']) ?></span> <?= e($rt['reason']) ?>
          <span class="text-xs text-slate-500">· <?= e($rt['user_name']) ?> · <?= e(local_dt($rt['created_at'])) ?></span></span><span class="text-red-700">−<?= e(money($rt['amount'])) ?></span></li><?php endforeach ?>
      </ul>
    <?php endif ?>
  </section>
  <section class="card h-fit">
    <?php if ($pending === 0): ?>
      <h2 class="card-title">Venta devuelta</h2><p class="mt-2 text-sm text-slate-600">Ya no quedan piezas por devolver.</p>
    <?php elseif ($canReturn): ?>
      <h2 class="card-title">Devolución</h2>
      <p class="card-subtitle">Se reembolsa con el mismo método de la venta, desde la caja abierta. Lo que regresa en buen estado vuelve al inventario.</p>
      <form method="post" action="<?= e(url("/app/pos/sales/{$s['id']}/return")) ?>" class="mt-4 space-y-3" data-confirm="¿Registrar la devolución? El reembolso sale de la caja y no se puede deshacer.">
        <?= csrf_field() ?>
        <?php foreach ($s['items'] as $i): $left = (int) $i['quantity'] - (int) $i['returned_qty']; if ($left <= 0) continue; ?>
          <div class="rounded-lg border border-slate-200 p-3 text-sm">
            <p class="font-medium"><?= e($i['description']) ?></p>
            <div class="mt-2 flex items-center gap-3">
              <label class="flex items-center gap-2">Devolver <input type="number" name="qty[<?= (int) $i['id'] ?>]" min="0" max="<?= $left ?>" value="0" class="input w-20"> de <?= $left ?></label>
            </div>
            <label class="mt-2 flex items-center gap-2"><input type="checkbox" class="checkbox" name="restock[<?= (int) $i['id'] ?>]" value="1" checked> Regresa al inventario</label>
          </div>
        <?php endforeach ?>
        <?= ui_field('reason', 'Motivo', '', ['required' => true, 'maxlength' => 255]) ?>
        <button class="btn btn-danger w-full">Registrar devolución</button>
      </form>
    <?php elseif (can('pos.cancel')): ?>
      <h2 class="card-title">Devolución</h2>
      <p class="mt-2 text-sm text-slate-600">Para devolver necesitas una caja abierta en la sucursal de la venta (<?= e($s['branch_name']) ?>).</p>
    <?php else: ?>
      <h2 class="card-title">¿Devolución?</h2>
      <p class="mt-2 text-sm text-slate-600">Pide a alguien con permiso de cancelar ventas que la registre con el folio <b><?= e($s['folio']) ?></b>.</p>
    <?php endif ?>
  </section>
</div>
