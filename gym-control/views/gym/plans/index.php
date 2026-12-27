<?php
App\Core\View::extend('layouts/app', ['title' => 'Planes de membresía', 'breadcrumbs' => [['Planes de membresía', null]]]);
$types = App\Domain\Memberships\MembershipService::TYPES;
?>
<div class="page-header">
  <div><h1 class="page-title">Planes de membresía</h1><p class="page-subtitle">Lo que vendes a tus socios. Cambiar un precio no afecta membresías ya vendidas.</p></div>
  <?php if (can('memberships.update')): ?><a href="<?= e(url('/app/membership-plans/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Nuevo plan</a><?php endif ?>
</div>
<?php if (!$plans): ?>
  <?= ui_empty('Aún no hay planes', 'Crea tu primer plan: mensual, por visitas, anual…', can('memberships.update') ? '/app/membership-plans/create' : '', 'Nuevo plan') ?>
<?php else: ?>
<div class="table-wrap card p-0"><table class="table">
  <thead><tr><th>Plan</th><th>Tipo</th><th>Precio</th><th>Condiciones</th><th>Socios activos</th><th>Estado</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($plans as $p): $fp = json_decode((string) $p['freeze_policy'], true) ?: []; $sr = json_decode((string) $p['schedule_rules'], true) ?: []; ?>
    <tr>
      <td class="font-medium"><?= e($p['name']) ?><p class="text-xs font-normal text-slate-500"><?= e($p['description'] ?? '') ?></p></td>
      <td><?= e($types[$p['duration_type']]) ?><?= $p['duration_days'] ? ' · ' . (int) $p['duration_days'] . ' días' : '' ?></td>
      <td class="font-medium"><?= e(money($p['price'])) ?></td>
      <td class="text-xs text-slate-600">
        <?= $p['access_limit'] ? (int) $p['access_limit'] . ' visitas · ' : '' ?><?= $p['session_limit'] ? (int) $p['session_limit'] . ' sesiones · ' : '' ?>
        <?= !empty($sr['from']) ? e($sr['from'] . '–' . $sr['to']) . ' · ' : '' ?><?= !empty($fp['allowed']) ? 'Congelable · ' : '' ?><?= $p['all_branches'] ? 'Todas las sucursales' : 'Sucursales específicas' ?>
      </td>
      <td><?= (int) $p['active_count'] ?></td>
      <td><?= ui_badge($p['status'] === 'active' ? 'Activo' : 'Inactivo', $p['status'] === 'active' ? 'green' : 'gray') ?></td>
      <td class="text-right"><?php if (can('memberships.update')): ?><a class="btn btn-secondary btn-sm" href="<?= e(url("/app/membership-plans/{$p['id']}/edit")) ?>">Editar</a><?php endif ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<?php endif ?>
