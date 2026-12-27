<?php
$saas = $area === 'saas';
App\Core\View::extend('layouts/app', ['title' => 'Auditoría', 'breadcrumbs' => [['Auditoría', null]]]);
$q = app()->request->query;
$link = fn (int $p) => url(($saas ? '/saas/audit?' : '/app/audit?') . http_build_query(array_merge($q, ['page' => $p])));
?>
<div class="page-header">
  <div><h1 class="page-title">Bitácora de auditoría</h1><p class="page-subtitle">Registro inalterable de las operaciones relevantes.</p></div>
  <?php if (!$saas && can('audit.export')): ?><a class="btn btn-secondary" href="<?= e(url('/app/audit/export?' . http_build_query($q))) ?>"><?= icon('download', 'h-4 w-4') ?> Exportar</a><?php endif ?>
</div>
<?php if ($saas): ?>
  <div class="alert <?= $integrity['ok'] ? 'alert-success' : 'alert-error' ?> mb-4">
    <?= $integrity['ok'] ? 'Integridad verificada: ' . (int) $integrity['checked'] . ' registros sin alteraciones.' : 'ALERTA: la cadena de auditoría está alterada a partir del registro #' . (int) $integrity['broken_at'] . '.' ?>
  </div>
<?php endif ?>
<form method="get" class="card mb-4 grid gap-3 sm:grid-cols-5">
  <input name="action" value="<?= e($q['action'] ?? '') ?>" placeholder="Acción (ej. user., branch.)" class="input" aria-label="Acción">
  <?php if ($saas): ?>
    <select name="organization_id" class="input sm:col-span-2" aria-label="Empresa"><option value="">Todas las empresas</option>
      <?php foreach ($orgs as $o): ?><option value="<?= (int) $o['id'] ?>" <?= (string) ($q['organization_id'] ?? '') === (string) $o['id'] ? 'selected' : '' ?>><?= e($o['name']) ?></option><?php endforeach ?></select>
  <?php else: ?>
    <select name="user_id" class="input" aria-label="Usuario"><option value="">Todos los usuarios</option>
      <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= (string) ($q['user_id'] ?? '') === (string) $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach ?></select>
    <input type="date" name="from" value="<?= e($q['from'] ?? '') ?>" class="input" aria-label="Desde">
    <input type="date" name="to" value="<?= e($q['to'] ?? '') ?>" class="input" aria-label="Hasta">
  <?php endif ?>
  <button class="btn btn-secondary" type="submit">Filtrar</button>
</form>
<?php if (!$rows): ?>
  <?= ui_empty('Sin registros con esos filtros') ?>
<?php else: ?>
<div class="table-wrap card p-0"><table class="table text-xs">
  <thead><tr><th>Fecha</th><?php if ($saas): ?><th>Empresa</th><?php endif ?><th>Usuario</th><th>Sucursal</th><th>Acción</th><th>Entidad</th><th>Cambios</th><th>IP / Origen</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $a): ?>
    <tr>
      <td class="whitespace-nowrap"><?= e(local_dt($a['created_at'], 'd/m/Y H:i:s')) ?></td>
      <?php if ($saas): ?><td><?= e($a['org_name'] ?? '—') ?></td><?php endif ?>
      <td><?= e($a['user_name'] ?? 'Sistema') ?></td>
      <td><?= e($a['branch_name'] ?? '—') ?></td>
      <td class="font-mono"><?= e($a['action']) ?></td>
      <td><?= e(trim(($a['entity_type'] ?? '') . ' #' . ($a['entity_id'] ?? ''), ' #') ?: '—') ?></td>
      <td class="max-w-md">
        <?php if ($a['old_values']): ?><div class="truncate text-red-700" title="<?= e($a['old_values']) ?>">− <?= e($a['old_values']) ?></div><?php endif ?>
        <?php if ($a['new_values']): ?><div class="truncate text-green-700" title="<?= e($a['new_values']) ?>">+ <?= e($a['new_values']) ?></div><?php endif ?>
      </td>
      <td class="whitespace-nowrap"><?= e($a['ip'] ?? '') ?> · <?= e($a['origin']) ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<nav class="mt-4 flex justify-end gap-2 text-sm" aria-label="Paginación">
  <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($link($page - 1)) ?>">Anterior</a><?php endif ?>
  <?php if ($hasMore): ?><a class="btn btn-secondary btn-sm" href="<?= e($link($page + 1)) ?>">Siguiente</a><?php endif ?>
</nav>
<?php endif ?>
