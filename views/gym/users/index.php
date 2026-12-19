<?php
App\Core\View::extend('layouts/app', ['title' => 'Usuarios', 'breadcrumbs' => [['Usuarios', null]]]);
$pages = max(1, (int) ceil($total / $per));
$qs = fn (int $p) => url('/app/users?' . http_build_query(array_filter($filters) + ['page' => $p]));
?>
<div class="page-header">
  <div><h1 class="page-title">Usuarios del personal</h1><p class="page-subtitle"><?= $total ?> usuario(s)</p></div>
  <div class="flex gap-2">
    <?php if (can('users.export')): ?><a href="<?= e(url('/app/users/export')) ?>" class="btn btn-secondary"><?= icon('download', 'h-4 w-4') ?> Exportar</a><?php endif ?>
    <?php if (can('users.create')): ?><a href="<?= e(url('/app/users/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Nuevo usuario</a><?php endif ?>
  </div>
</div>
<form method="get" class="card mb-4 grid gap-3 sm:grid-cols-4">
  <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Nombre o correo" class="input sm:col-span-2" aria-label="Buscar">
  <select name="status" class="input" aria-label="Estado"><option value="">Todos los estados</option>
    <?php foreach (app()->config('labels.user_status') as $k => $v): ?><option value="<?= $k ?>" <?= $filters['status'] === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach ?></select>
  <div class="flex gap-2">
    <select name="branch_id" class="input" aria-label="Sucursal"><option value="">Todas las sucursales</option>
      <?php foreach ($branches as $b): ?><option value="<?= (int) $b['id'] ?>" <?= (string) $filters['branch_id'] === (string) $b['id'] ? 'selected' : '' ?>><?= e($b['name']) ?></option><?php endforeach ?></select>
    <button class="btn btn-secondary" type="submit">Filtrar</button>
  </div>
</form>
<?php if (!$users): ?>
  <?= ui_empty('No hay usuarios con esos filtros') ?>
<?php else: ?>
<div class="table-wrap card p-0">
  <table class="table">
    <thead><tr><th>Nombre</th><th>Roles</th><th>Sucursales</th><th>Dos pasos</th><th>Último acceso</th><th>Estado</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr>
        <td><p class="font-medium"><?= e($u['name']) ?></p><p class="text-xs text-slate-500"><?= e($u['email']) ?></p></td>
        <td class="max-w-[14rem]"><?= e($u['roles'] ?? '—') ?></td>
        <td class="max-w-[14rem]"><?= e($u['branches'] ?? '—') ?></td>
        <td><?= $u['mfa_enabled_at'] ? ui_badge('Activa', 'green') : ui_badge('No', 'gray') ?></td>
        <td><?= e(local_dt($u['last_login_at'])) ?></td>
        <td><?= ui_badge(label('user_status', $u['status']), status_tone($u['status'])) ?>
          <?php if ($u['locked_until'] && strtotime($u['locked_until'] . ' UTC') > time()): ?><?= ui_badge('Bloqueado', 'red') ?><?php endif ?></td>
        <td class="text-right"><?php if (can('users.update')): ?><a class="btn btn-secondary btn-sm" href="<?= e(url("/app/users/{$u['id']}/edit")) ?>">Editar</a><?php endif ?></td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>
<?php if ($pages > 1): ?>
  <nav class="mt-4 flex items-center justify-between text-sm" aria-label="Paginación">
    <span class="text-slate-500">Página <?= $page ?> de <?= $pages ?></span>
    <span class="flex gap-2">
      <?php if ($page > 1): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs($page - 1)) ?>">Anterior</a><?php endif ?>
      <?php if ($page < $pages): ?><a class="btn btn-secondary btn-sm" href="<?= e($qs($page + 1)) ?>">Siguiente</a><?php endif ?>
    </span>
  </nav>
<?php endif ?>
<?php endif ?>
