<?php App\Core\View::extend('layouts/app', ['title' => 'Roles y permisos', 'breadcrumbs' => [['Roles y permisos', null]]]); ?>
<div class="page-header">
  <div><h1 class="page-title">Roles y permisos</h1><p class="page-subtitle">Los roles del sistema se pueden ajustar; el de Propietario siempre tiene acceso total.</p></div>
  <?php if (can('roles.create')): ?><a href="<?= e(url('/app/roles/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Nuevo rol</a><?php endif ?>
</div>
<div class="table-wrap card p-0">
  <table class="table">
    <thead><tr><th>Rol</th><th>Descripción</th><th>Permisos</th><th>Usuarios</th><th>Dos pasos</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($roles as $r): ?>
      <tr>
        <td class="font-medium"><?= e($r['name']) ?> <?= $r['is_locked'] ? ui_badge('Total', 'blue') : ($r['is_system'] ? ui_badge('Sistema', 'gray') : '') ?></td>
        <td class="text-slate-600"><?= e($r['description'] ?? '') ?></td>
        <td><?= $r['is_locked'] ? 'Todos' : (int) $r['perms_count'] ?></td>
        <td><?= (int) $r['users_count'] ?></td>
        <td><?= $r['requires_mfa'] ? ui_badge('Si la empresa la exige', 'yellow') : '—' ?></td>
        <td class="whitespace-nowrap text-right">
          <a class="btn btn-secondary btn-sm" href="<?= e(url("/app/roles/{$r['id']}/edit")) ?>"><?= $r['is_locked'] || !can('roles.update') ? 'Ver' : 'Editar' ?></a>
          <?php if (!$r['is_system'] && can('roles.delete')): ?>
            <?= ui_post_button("/app/roles/{$r['id']}/delete", 'Eliminar', "¿Eliminar el rol «{$r['name']}»?", 'btn btn-danger-soft btn-sm') ?>
          <?php endif ?>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>
