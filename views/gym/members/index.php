<?php
App\Core\View::extend('layouts/app', ['title' => 'Socios', 'breadcrumbs' => [['Socios', null]]]);
$pages = max(1, (int) ceil($total / $per));
$qs = fn (int $p) => url('/app/members?' . http_build_query(array_filter($filters) + ['page' => $p]));
?>
<div class="page-header">
  <div><h1 class="page-title">Socios</h1><p class="page-subtitle"><?= number_format($total) ?> resultado(s)</p></div>
  <div class="flex flex-wrap gap-2">
    <?php if (can('members.export')): ?><a href="<?= e(url('/app/members/export?' . http_build_query(array_filter(['branch_id' => $filters['branch_id'], 'status' => $filters['status']])))) ?>" class="btn btn-secondary"><?= icon('download', 'h-4 w-4') ?> Exportar</a><?php endif ?>
    <?php if (can('members.create')): ?>
      <a href="<?= e(url('/app/members/import')) ?>" class="btn btn-secondary">Importar</a>
      <a href="<?= e(url('/app/members/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Nuevo socio</a>
    <?php endif ?>
  </div>
</div>
<form method="get" class="card mb-4 grid gap-3 md:grid-cols-6">
  <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Nombre, número, teléfono o correo" class="input md:col-span-2" aria-label="Buscar" autofocus>
  <select name="status" class="input" aria-label="Estado"><option value="">Todos los estados</option>
    <?php foreach (app()->config('labels.member_status') as $k => $v): ?><option value="<?= $k ?>" <?= $filters['status'] === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach ?></select>
  <select name="branch_id" class="input" aria-label="Sucursal"><option value="">Todas las sucursales</option>
    <?php foreach ($branches as $b): ?><option value="<?= (int) $b['id'] ?>" <?= (string) $filters['branch_id'] === (string) $b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option><?php endforeach ?></select>
  <div class="flex flex-col justify-center gap-1 text-sm">
    <label class="flex items-center gap-2"><input type="checkbox" name="expiring" value="1" class="checkbox" <?= $filters['expiring'] ? 'checked' : '' ?>> Vencen en 7 días</label>
    <label class="flex items-center gap-2"><input type="checkbox" name="debt" value="1" class="checkbox" <?= $filters['debt'] ? 'checked' : '' ?>> Con saldo pendiente</label>
  </div>
  <button class="btn btn-secondary" type="submit">Filtrar</button>
</form>
<?php if (!$members): ?>
  <?= ui_empty($filters['q'] ? 'Sin resultados' : 'Aún no hay socios', $filters['q'] ? 'Prueba con otro nombre, número o teléfono.' : 'Registra a tu primer socio o importa tu lista desde Excel.',
      can('members.create') && !$filters['q'] ? '/app/members/create' : '', 'Nuevo socio') ?>
<?php else: ?>
<div class="table-wrap card p-0"><table class="table">
  <thead><tr><th>#</th><th>Socio</th><th>Teléfono</th><th>Sucursal</th><th>Vigencia</th><th>Saldo</th><th>Estado</th></tr></thead>
  <tbody>
  <?php foreach ($members as $m): ?>
    <tr>
      <td class="font-mono text-slate-500"><?= (int) $m['member_number'] ?></td>
      <td><a class="link" href="<?= e(url("/app/members/{$m['id']}")) ?>"><?= e($m['first_name'] . ' ' . $m['last_name']) ?></a><p class="text-xs text-slate-500"><?= e($m['email'] ?? '') ?></p></td>
      <td><?= e($m['phone'] ?: '—') ?></td>
      <td><?= e($m['branch_name']) ?></td>
      <td><?= e(local_date($m['ends_on'])) ?></td>
      <td class="<?= (float) $m['balance'] > 0 ? 'font-medium text-red-700' : '' ?>"><?= (float) $m['balance'] > 0 ? e(money($m['balance'])) : '—' ?></td>
      <td><?= ui_badge(label('member_status', $m['status']), status_tone($m['status'])) ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<?php if ($pages > 1): ?>
  <nav class="mt-4 flex items-center justify-between text-sm" aria-label="Paginación"><span class="text-slate-500">Página <?= $page ?> de <?= $pages ?></span>
    <span class="flex gap-2"><?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs($page - 1)) ?>">Anterior</a><?php endif ?>
      <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs($page + 1)) ?>">Siguiente</a><?php endif ?></span></nav>
<?php endif ?>
<?php endif ?>
