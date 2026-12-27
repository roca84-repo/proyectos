<?php
App\Core\View::extend('layouts/app', ['title' => 'Suscripciones', 'breadcrumbs' => [['Suscripciones', null]]]);
$q = app()->request->query;
$view = $q['view'] ?? 'current';
?>
<div class="page-header"><div><h1 class="page-title">Suscripciones</h1><p class="page-subtitle">Independientes de las membresías de los socios de cada gimnasio.</p></div></div>
<form method="get" class="card mb-4 grid gap-3 sm:grid-cols-4">
  <select name="view" class="input" aria-label="Vista"><option value="current" <?= $view === 'current' ? 'selected' : '' ?>>Solo vigentes</option><option value="all" <?= $view === 'all' ? 'selected' : '' ?>>Todos los periodos</option></select>
  <select name="status" class="input" aria-label="Estado"><option value="">Todos los estados</option>
    <?php foreach (app()->config('labels.sub_status') as $k => $v): ?><option value="<?= $k ?>" <?= ($q['status'] ?? '') === $k ? 'selected' : '' ?>><?= e($v) ?></option><?php endforeach ?></select>
  <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="expiring" value="1" class="checkbox" <?= !empty($q['expiring']) ? 'checked' : '' ?>> Próximas a vencer</label>
  <button class="btn btn-secondary" type="submit">Filtrar</button>
</form>
<?php if (!$subs): ?><?= ui_empty('Sin suscripciones con esos filtros') ?><?php else: ?>
<div class="table-wrap card p-0"><table class="table">
  <thead><tr><th>Empresa</th><th>Plan</th><th>Periodicidad</th><th>Precio</th><th>Inicio</th><th>Vence</th><th>Estado</th></tr></thead>
  <tbody>
  <?php foreach ($subs as $s): ?>
    <tr><td><a class="link" href="<?= e(url("/saas/organizations/{$s['organization_id']}")) ?>"><?= e($s['org_name']) ?></a><?= !$s['is_current'] ? ' <span class="text-xs text-slate-400">(histórico)</span>' : '' ?></td>
      <td><?= e($s['plan_name']) ?></td><td><?= e(label('cycle', $s['billing_cycle'])) ?></td><td><?= e(money($s['price'], $s['currency'])) ?></td>
      <td><?= e(local_date($s['starts_on'])) ?></td><td><?= e(local_date($s['ends_on'])) ?></td>
      <td><?= ui_badge(label('sub_status', $s['status']), status_tone($s['status'])) ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<?php endif ?>
