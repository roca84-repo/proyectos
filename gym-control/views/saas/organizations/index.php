<?php
App\Core\View::extend('layouts/app', ['title' => 'Empresas', 'breadcrumbs' => [['Empresas', null]]]);
$q = app()->request->query;
?>
<div class="page-header"><div><h1 class="page-title">Empresas</h1><p class="page-subtitle"><?= count($orgs) ?> resultado(s)</p></div>
  <a href="<?= e(url('/saas/organizations/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Registrar empresa</a></div>
<form method="get" class="card mb-4 grid gap-3 sm:grid-cols-4">
  <input type="search" name="q" value="<?= e($q['q'] ?? '') ?>" placeholder="Nombre, razón social, RFC o correo" class="input sm:col-span-2" aria-label="Buscar">
  <select name="status" class="input" aria-label="Estado"><option value="">Todos los estados</option>
    <?php foreach (app()->config('labels.org_status') as $k => $v): ?><option value="<?= $k ?>" <?= ($q['status'] ?? '') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach ?></select>
  <div class="flex gap-2"><select name="plan_id" class="input" aria-label="Plan"><option value="">Todos los planes</option>
    <?php foreach ($plans as $p): ?><option value="<?= (int) $p['id'] ?>" <?= (string) ($q['plan_id'] ?? '') === (string) $p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach ?></select>
    <button class="btn btn-secondary" type="submit">Filtrar</button></div>
</form>
<?php if (!$orgs): ?>
  <?= ui_empty('No hay empresas', 'Registra la primera empresa cliente.', '/saas/organizations/create', 'Registrar empresa') ?>
<?php else: ?>
<div class="table-wrap card p-0"><table class="table">
  <thead><tr><th>Empresa</th><th>Tipo</th><th>Plan</th><th>Vence</th><th>Sucursales</th><th>Usuarios</th><th>Estado</th></tr></thead>
  <tbody>
  <?php foreach ($orgs as $o): ?>
    <tr>
      <td><a class="link font-medium" href="<?= e(url("/saas/organizations/{$o['id']}")) ?>"><?= e($o['name']) ?></a><p class="text-xs text-slate-500"><?= e($o['rfc'] ?? '') ?></p></td>
      <td><?= e(label('business_type', $o['business_type'])) ?></td>
      <td><?= e($o['plan_name'] ?? '—') ?> <?= $o['billing_cycle'] ? '<span class="text-xs text-slate-500">' . e(label('cycle', $o['billing_cycle'])) . '</span>' : '' ?></td>
      <td><?= e(local_date($o['ends_on'])) ?> <?= $o['sub_status'] ? ui_badge(label('sub_status', $o['sub_status']), status_tone($o['sub_status'])) : '' ?></td>
      <td><?= (int) $o['branches_count'] ?></td><td><?= (int) $o['users_count'] ?></td>
      <td><?= ui_badge(label('org_status', $o['status']), status_tone($o['status'])) ?></td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<?php endif ?>
