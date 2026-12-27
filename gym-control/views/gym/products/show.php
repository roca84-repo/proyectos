<?php
App\Core\View::extend('layouts/app', ['title' => $p['name'], 'breadcrumbs' => [['Productos', '/app/products'], [$p['name'], null]]]);
$types = App\Domain\Inventory\InventoryService::TYPES;
$branchName = '';
foreach ($branches as $b) {
    if ((int) $b['id'] === $branch) {
        $branchName = $b['name'];
    }
}
$here = null;
foreach ($p['stocks'] as $st) {
    if ((int) $st['branch_id'] === $branch) {
        $here = $st;
    }
}
?>
<div class="page-header">
  <div><h1 class="page-title"><?= e($p['name']) ?></h1>
    <p class="page-subtitle"><span class="font-mono"><?= e($p['sku']) ?></span><?= $p['barcode'] ? ' · ' . e($p['barcode']) : '' ?> · <?= e($p['category'] ?? 'Sin categoría') ?></p></div>
  <div class="flex gap-2"><?= ui_badge($p['status'] === 'active' ? 'Activo' : 'Inactivo', status_tone($p['status'])) ?>
    <?php if (can('inventory.update')): ?><a class="btn btn-secondary" href="<?= e(url("/app/products/{$p['id']}/edit")) ?>">Editar</a><?php endif ?></div>
</div>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="space-y-6 lg:col-span-2">
    <section class="card">
      <dl class="grid gap-4 text-sm sm:grid-cols-4">
        <div><dt class="text-slate-500">Precio</dt><dd class="text-xl font-semibold"><?= e(money($p['price'])) ?></dd></div>
        <div><dt class="text-slate-500">Costo promedio</dt><dd class="text-xl"><?= e(money($p['cost'])) ?></dd></div>
        <div><dt class="text-slate-500">Margen</dt><dd class="text-xl"><?= (float) $p['price'] > 0 ? round((1 - (float) $p['cost'] / (float) $p['price']) * 100) . '%' : '—' ?></dd></div>
        <div><dt class="text-slate-500">Existencia total</dt><dd class="text-xl"><?= $p['track_stock'] ? array_sum(array_map('intval', array_column($p['stocks'], 'quantity'))) : 'Sin control' ?></dd></div>
      </dl>
      <?php if ($p['description']): ?><p class="mt-4 text-sm text-slate-600"><?= e($p['description']) ?></p><?php endif ?>
    </section>
    <?php if ($p['track_stock']): ?>
    <section class="card">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="card-title">Kardex<?= $branchName ? ' · ' . e($branchName) : '' ?></h2>
        <?php if (count($branches) > 1): ?>
        <form method="get" class="flex items-center gap-2" data-autosubmit><label class="sr-only" for="kb">Sucursal</label>
          <select id="kb" name="branch" class="input"><?php foreach ($branches as $b): ?><option value="<?= (int) $b['id'] ?>" <?= (int) $b['id'] === $branch ? 'selected' : '' ?>><?= e($b['name']) ?></option><?php endforeach ?></select></form>
        <?php endif ?>
      </div>
      <?php if (!$kardex): ?><p class="mt-3 text-sm text-slate-500">Sin movimientos en esta sucursal.</p><?php else: ?>
      <div class="table-wrap -mx-5 mt-3"><table class="table text-sm">
        <thead><tr><th>Fecha</th><th>Movimiento</th><th>Documento</th><th class="text-right">Entrada</th><th class="text-right">Salida</th><th class="text-right">Saldo</th></tr></thead>
        <tbody>
        <?php foreach ($kardex as $m): ?>
          <tr><td class="whitespace-nowrap"><?= e(local_dt($m['created_at'])) ?></td>
            <td><?= e($types[$m['type']] ?? $m['type']) ?><p class="text-xs text-slate-500"><?= e($m['user_name']) ?><?= $m['reason'] ? ' · ' . e($m['reason']) : '' ?></p></td>
            <td class="font-mono text-xs"><?php if ($m['doc_type'] === 'sale' && can('pos.view')): ?><a class="link" href="<?= e(url("/app/pos/sales/{$m['doc_id']}")) ?>"><?= e($m['folio']) ?></a>
              <?php elseif ($m['doc_type'] === 'purchase'): ?><a class="link" href="<?= e(url("/app/inventory/purchases/{$m['doc_id']}")) ?>"><?= e($m['folio']) ?></a>
              <?php elseif ($m['doc_type'] === 'inventory_count'): ?><a class="link" href="<?= e(url("/app/inventory/counts/{$m['doc_id']}")) ?>"><?= e($m['folio']) ?></a>
              <?php else: ?><?= e($m['folio'] ?? '') ?><?php endif ?></td>
            <td class="text-right text-emerald-700"><?= (int) $m['quantity'] > 0 ? (int) $m['quantity'] : '' ?></td>
            <td class="text-right text-red-700"><?= (int) $m['quantity'] < 0 ? -(int) $m['quantity'] : '' ?></td>
            <td class="text-right font-medium"><?= (int) $m['balance_after'] ?></td></tr>
        <?php endforeach ?>
        </tbody>
      </table></div>
      <?php endif ?>
    </section>
    <?php endif ?>
  </div>
  <aside class="space-y-6">
    <?php if ($p['track_stock']): ?>
    <section class="card">
      <h2 class="card-title">Existencia por sucursal</h2>
      <ul class="mt-2 divide-y divide-slate-100 text-sm">
        <?php foreach ($p['stocks'] as $st): $low = (int) $st['min_stock'] > 0 && (int) $st['quantity'] <= (int) $st['min_stock']; ?>
          <li class="flex justify-between py-2"><span><?= e($st['branch']) ?><span class="text-xs text-slate-500"> · mín. <?= (int) $st['min_stock'] ?></span></span>
            <span class="<?= (int) $st['quantity'] <= 0 ? 'font-semibold text-red-600' : ($low ? 'font-semibold text-amber-700' : 'font-medium') ?>"><?= (int) $st['quantity'] ?></span></li>
        <?php endforeach ?>
      </ul>
      <?php if (can('inventory.update') && $here): ?>
      <form method="post" action="<?= e(url("/app/products/{$p['id']}/branch-min")) ?>" class="mt-3 flex items-end gap-2"><?= csrf_field() ?>
        <input type="hidden" name="branch_id" value="<?= $branch ?>">
        <?= ui_field('min_stock', 'Mínimo en ' . $branchName, $here['min_stock'], ['type' => 'number', 'min' => 0]) ?>
        <button class="btn btn-secondary">Guardar</button></form>
      <?php endif ?>
    </section>
    <?php if (can('inventory.create') && $branch === (int) tenant()->branchId()): ?>
    <section class="card" x-data="{ type: 'in' }">
      <h2 class="card-title">Movimiento manual</h2>
      <p class="card-subtitle">Para mercancía que entra o sale sin compra ni venta (muestras, merma, regalo). Las compras y traspasos van en Inventario.</p>
      <form method="post" action="<?= e(url("/app/products/{$p['id']}/movement")) ?>" class="mt-3 space-y-3" data-loading><?= csrf_field() ?>
        <div><label class="label" for="mv_type">Tipo</label>
          <select id="mv_type" name="type" class="input" x-model="type"><option value="in">Entrada</option><option value="out">Salida</option>
            <?php if (can('inventory.authorize')): ?><option value="adjustment">Ajuste (+ o −)</option><?php endif ?></select></div>
        <?= ui_field('quantity', 'Cantidad', '', ['type' => 'number', 'required' => true]) ?>
        <p class="help -mt-2" x-show="type === 'adjustment'" x-cloak>Usa negativo para restar. Queda en la auditoría.</p>
        <?= ui_field('reason', 'Motivo', '', ['required' => true, 'maxlength' => 255]) ?>
        <button class="btn btn-secondary w-full">Registrar</button>
      </form>
    </section>
    <?php endif ?>
    <?php endif ?>
  </aside>
</div>
