<?php App\Core\View::extend('layouts/app', ['title' => 'Soporte', 'breadcrumbs' => [['Soporte', null]]]); ?>
<div class="page-header"><h1 class="page-title">Tickets de soporte</h1></div>
<form method="get" class="card mb-4 grid gap-3 sm:grid-cols-4">
  <?php foreach (['status' => 'ticket_status', 'priority' => 'ticket_priority', 'type' => 'ticket_type'] as $k => $grp): ?>
    <select name="<?= $k ?>" class="input" aria-label="<?= $k ?>"><option value="">Todos</option>
      <?php foreach (app()->config("labels.$grp") as $v => $t): ?><option value="<?= $v ?>" <?= ($filters[$k] ?? '') === $v ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach ?></select>
  <?php endforeach ?>
  <button class="btn btn-secondary" type="submit">Filtrar</button>
</form>
<?php if (!$tickets): ?><?= ui_empty('No hay tickets') ?><?php else: ?>
<div class="table-wrap card p-0"><table class="table">
  <thead><tr><th>Folio</th><th>Empresa</th><th>Asunto</th><th>Prioridad</th><th>Estado</th><th>Responsable</th><th>Actualizado</th></tr></thead>
  <tbody>
  <?php foreach ($tickets as $t): ?>
    <tr><td><a class="link font-mono" href="<?= e(url("/saas/tickets/{$t['id']}")) ?>"><?= e($t['folio']) ?></a></td><td><?= e($t['organization_name']) ?></td>
      <td><?= e($t['subject']) ?> <span class="text-xs text-slate-500"><?= e(label('ticket_type', $t['type'])) ?></span></td>
      <td><?= ui_badge(label('ticket_priority', $t['priority']), status_tone($t['priority'])) ?></td>
      <td><?= ui_badge(label('ticket_status', $t['status']), status_tone($t['status'])) ?></td>
      <td><?= e($t['assignee_name'] ?? 'Sin asignar') ?></td><td><?= e(local_dt($t['updated_at'])) ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<?php endif ?>
