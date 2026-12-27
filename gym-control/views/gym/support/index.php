<?php App\Core\View::extend('layouts/app', ['title' => 'Soporte', 'breadcrumbs' => [['Soporte', null]]]); ?>
<div class="page-header">
  <div><h1 class="page-title">Soporte</h1><p class="page-subtitle">Tickets e incidencias con el equipo de GYM CONTROL.</p></div>
  <?php if (can('support.create')): ?><a href="<?= e(url('/app/support/create')) ?>" class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Nuevo ticket</a><?php endif ?>
</div>
<?php if (!$tickets): ?>
  <?= ui_empty('No tienes tickets', '¿Necesitas ayuda? Abre un ticket y te responderemos aquí.') ?>
<?php else: ?>
<div class="table-wrap card p-0"><table class="table">
  <thead><tr><th>Folio</th><th>Asunto</th><th>Tipo</th><th>Prioridad</th><th>Estado</th><th>Actualizado</th></tr></thead>
  <tbody>
  <?php foreach ($tickets as $t): ?>
    <tr><td><a class="link font-mono" href="<?= e(url("/app/support/{$t['id']}")) ?>"><?= e($t['folio']) ?></a></td><td><?= e($t['subject']) ?></td>
      <td><?= e(label('ticket_type', $t['type'])) ?></td><td><?= ui_badge(label('ticket_priority', $t['priority']), status_tone($t['priority'])) ?></td>
      <td><?= ui_badge(label('ticket_status', $t['status']), status_tone($t['status'])) ?></td><td><?= e(local_dt($t['updated_at'])) ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<?php endif ?>
