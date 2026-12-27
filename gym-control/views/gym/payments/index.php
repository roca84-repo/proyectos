<?php
App\Core\View::extend('layouts/app', ['title' => 'Pagos', 'breadcrumbs' => [['Pagos', null]]]);
$q = app()->request->query;
$link = fn (int $p) => url('/app/payments?' . http_build_query(array_merge($q, ['page' => $p])));
?>
<div class="page-header"><div><h1 class="page-title">Pagos</h1><p class="page-subtitle">Los pagos confirmados no se borran; se cancelan con un reverso autorizado.</p></div>
  <?php if (can('payments.create')): ?><a class="btn btn-primary" href="<?= e(url('/app/payments/create')) ?>"><?= icon('card', 'h-4 w-4') ?> Cobrar</a><?php endif ?></div>
<form method="get" class="card mb-4 grid gap-3 sm:grid-cols-4">
  <input name="q" value="<?= e($q['q'] ?? '') ?>" placeholder="Folio (P-000001) o socio" class="input sm:col-span-2" aria-label="Buscar">
  <select name="method_kind" class="input" aria-label="Método"><option value="">Todos los métodos</option>
    <?php foreach (App\Domain\Cash\CashService::KINDS as $k => $v): ?><option value="<?= $k ?>" <?= ($q['method_kind'] ?? '') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach ?></select>
  <div class="flex gap-2"><select name="status" class="input" aria-label="Estado"><option value="">Todos</option>
    <?php foreach (app()->config('labels.payment_status') as $k => $v): ?><option value="<?= $k ?>" <?= ($q['status'] ?? '') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach ?></select>
    <button class="btn btn-secondary">Filtrar</button></div>
</form>
<?php if (!$payments): ?><?= ui_empty('Sin pagos') ?><?php else: ?>
<div class="table-wrap card p-0"><table class="table">
  <thead><tr><th>Folio</th><th>Fecha</th><th>Socio</th><th>Método</th><th>Recibió</th><th class="text-right">Importe</th><th>Estado</th></tr></thead>
  <tbody>
  <?php foreach ($payments as $p): ?>
    <tr><td class="font-mono text-xs"><a class="link" href="<?= e(url("/app/payments/{$p['id']}")) ?>"><?= e($p['folio']) ?></a></td><td><?= e(local_dt($p['paid_at'])) ?></td>
      <td>#<?= (int) $p['member_number'] ?> <?= e($p['member_name']) ?></td><td><?= e($p['method_name']) ?><?= $p['reference'] ? '<p class="text-xs text-slate-500">' . e($p['reference']) . '</p>' : '' ?></td>
      <td><?= e($p['user_name']) ?></td><td class="text-right font-medium <?= $p['status'] === 'reversed' ? 'line-through text-slate-400' : '' ?>"><?= e(money($p['amount'])) ?></td>
      <td><?= ui_badge(label('payment_status', $p['status']), status_tone($p['status'])) ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<nav class="mt-4 flex justify-end gap-2"><?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($link($page - 1)) ?>">Anterior</a><?php endif ?>
  <?php if ($hasMore): ?><a class="btn btn-secondary btn-sm" href="<?= e($link($page + 1)) ?>">Siguiente</a><?php endif ?></nav>
<?php endif ?>
