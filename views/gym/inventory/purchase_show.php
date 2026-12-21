<?php
App\Core\View::extend('layouts/app', ['title' => 'Compra ' . $p['folio'], 'breadcrumbs' => [['Inventario', '/app/inventory'], [$p['folio'], null]]]);
?>
<div class="page-header">
  <div><h1 class="page-title">Compra <?= e($p['folio']) ?></h1>
    <p class="page-subtitle"><?= e($p['supplier'] ?? 'Sin proveedor') ?><?= $p['supplier_invoice'] ? ' · factura ' . e($p['supplier_invoice']) : '' ?> · <?= e(local_dt($p['created_at'])) ?> · <?= e($p['branch']) ?> · <?= e($p['user_name']) ?></p></div>
</div>
<section class="card max-w-3xl">
  <div class="table-wrap -mx-5"><table class="table text-sm">
    <thead><tr><th>Producto</th><th class="text-right">Cantidad</th><th class="text-right">Costo unitario</th><th class="text-right">Importe</th></tr></thead>
    <tbody><?php foreach ($p['items'] as $i): ?>
      <tr><td><a class="link" href="<?= e(url("/app/products/{$i['product_id']}")) ?>"><?= e($i['name']) ?></a><p class="font-mono text-xs text-slate-500"><?= e($i['sku']) ?></p></td>
        <td class="text-right"><?= (int) $i['quantity'] ?></td><td class="text-right"><?= e(money($i['unit_cost'])) ?></td><td class="text-right"><?= e(money($i['total'])) ?></td></tr>
    <?php endforeach ?></tbody>
  </table></div>
  <p class="mt-4 text-right text-lg font-semibold">Total <?= e(money($p['total'])) ?></p>
  <?php if ($p['expense_id']): ?><p class="mt-2 text-sm text-slate-600">El pago quedó registrado como egreso<?= can('expenses.view') ? ' (<a class="link" href="' . e(url('/app/expenses')) . '">ver egresos</a>)' : '' ?>.</p><?php endif ?>
  <?php if ($p['notes']): ?><p class="mt-2 text-sm text-slate-600">Notas: <?= e($p['notes']) ?></p><?php endif ?>
</section>
