<?php App\Core\View::extend('layouts/app', ['title' => 'Sucursales', 'breadcrumbs' => [['Sucursales', null]]]); ?>
<div class="page-header">
  <div><h1 class="page-title">Sucursales</h1><p class="page-subtitle"><?= count($branches) ?> registrada(s)</p></div>
  <?php if (can('branches.create')): ?><a href="<?= e(url('/app/branches/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Nueva sucursal</a><?php endif ?>
</div>
<?php if (!$branches): ?>
  <?= ui_empty('Aún no hay sucursales') ?>
<?php else: ?>
<div class="table-wrap card p-0">
  <table class="table">
    <thead><tr><th>Nombre</th><th>Ubicación</th><th>Teléfono</th><th>Responsable</th><th>Usuarios</th><th>Estado</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($branches as $b): ?>
      <tr>
        <td class="font-medium"><?= e($b['name']) ?></td>
        <td><?= e(trim(($b['city'] ?? '') . ', ' . ($b['state'] ?? ''), ', ') ?: '—') ?></td>
        <td><?= e($b['phone'] ?: '—') ?></td>
        <td><?= e($b['manager_name'] ?? '—') ?></td>
        <td><?= (int) $b['users_count'] ?></td>
        <td><?= ui_badge(label('branch_status', $b['status']), status_tone($b['status'])) ?></td>
        <td class="whitespace-nowrap text-right">
          <?php if (can('branches.update')): ?><a class="btn btn-secondary btn-sm" href="<?= e(url("/app/branches/{$b['id']}/edit")) ?>">Editar</a><?php endif ?>
          <?php if (can('branches.delete') && $b['status'] === 'active'): ?>
            <?= ui_post_button("/app/branches/{$b['id']}/deactivate", 'Desactivar', "¿Desactivar la sucursal «{$b['name']}»? Sus usuarios ya no podrán operar en ella.", 'btn btn-danger-soft btn-sm') ?>
          <?php endif ?>
        </td>
      </tr>
    <?php endforeach ?>
    </tbody>
  </table>
</div>
<?php endif ?>
