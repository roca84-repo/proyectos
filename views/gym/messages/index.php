<?php
App\Core\View::extend('layouts/app', ['title' => 'Mensajes', 'breadcrumbs' => [['Mensajes', null]]]);
use App\Domain\Messaging\MessageService as M;
$tones = ['queued' => 'blue', 'sending' => 'blue', 'sent' => 'green', 'delivered' => 'green', 'read' => 'green', 'failed' => 'red', 'cancelled' => 'gray'];
?>
<div class="page-header">
  <div><h1 class="page-title">Mensajes de WhatsApp</h1><p class="page-subtitle">Registro de cada aviso: cuándo se programó, su estado y, si falló, por qué.</p></div>
  <?php if (can('settings.update')): ?><a class="btn btn-secondary" href="<?= e(url('/app/settings/integrations')) ?>">Configurar WhatsApp</a><?php endif ?>
</div>
<?php if (!$enabled): ?>
  <div class="alert alert-warning mb-4">WhatsApp no está activo: no se están enviando avisos. <?php if (can('settings.update')): ?><a class="link" href="<?= e(url('/app/settings/integrations')) ?>">Configúralo aquí</a>.<?php endif ?></div>
<?php endif ?>
<div class="mb-4 grid gap-3 sm:grid-cols-4">
  <?php foreach (['sent' => 'Enviados', 'delivered' => 'Entregados', 'read' => 'Leídos', 'failed' => 'Fallidos'] as $k => $t): ?>
    <a class="stat" href="<?= e(url('/app/messages?status=' . $k)) ?>"><p class="stat-label"><?= $t ?> (30 días)</p><p class="stat-value <?= $k === 'failed' && !empty($counts[$k]) ? 'text-red-600' : '' ?>"><?= (int) ($counts[$k] ?? 0) ?></p></a>
  <?php endforeach ?>
</div>
<form method="get" class="card mb-4 flex flex-wrap items-end gap-3">
  <?= ui_select('status', 'Estado', M::STATUS, $f['status'] ?: null, ['placeholder' => 'Todos']) ?>
  <?= ui_select('template', 'Tipo', array_map(fn ($t) => $t[0], M::TEMPLATES), $f['template'] ?: null, ['placeholder' => 'Todos']) ?>
  <?php if ($f['member']): ?><input type="hidden" name="member" value="<?= (int) $f['member'] ?>"><?php endif ?>
  <button class="btn btn-secondary">Filtrar</button>
  <?php if ($f['member']): ?><a class="link text-sm" href="<?= e(url('/app/messages')) ?>">Quitar filtro de socio</a><?php endif ?>
</form>
<?php if (!$rows): ?><?= ui_empty('Sin mensajes', 'Aquí aparecerán los avisos en cuanto WhatsApp esté activo y haya socios que aceptaron recibirlos.') ?><?php else: ?>
<div class="table-wrap card p-0"><table class="table text-sm">
  <thead><tr><th>Programado</th><th>Socio</th><th>Mensaje</th><th>Estado</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $m): ?>
    <tr class="align-top"><td class="whitespace-nowrap"><?= e(local_dt($m['scheduled_for'])) ?><?php if ($m['sent_at']): ?><p class="text-xs text-slate-500">enviado <?= e(local_dt($m['sent_at'], 'H:i')) ?></p><?php endif ?></td>
      <td><?php if ($m['member_id']): ?><a class="link" href="<?= e(url("/app/members/{$m['member_id']}")) ?>">#<?= (int) $m['member_number'] ?> <?= e($m['member_name']) ?></a><?php endif ?>
        <p class="font-mono text-xs text-slate-500">+<?= e($m['to_phone']) ?></p></td>
      <td class="max-w-md"><p class="font-medium"><?= e(M::TEMPLATES[$m['template_key']][0] ?? $m['template_key']) ?></p><p class="text-slate-600"><?= e($m['preview']) ?></p></td>
      <td><?= ui_badge(M::STATUS[$m['status']] ?? $m['status'], $tones[$m['status']] ?? 'gray') ?>
        <?php if ($m['error']): ?><p class="mt-1 text-xs text-red-700"><?= e($m['error']) ?></p><?php endif ?>
        <?php if ($m['cancel_reason']): ?><p class="mt-1 text-xs text-slate-500"><?= e($m['cancel_reason']) ?></p><?php endif ?>
        <?php if ((int) $m['attempts'] > 1): ?><p class="mt-1 text-xs text-slate-500"><?= (int) $m['attempts'] ?> intentos</p><?php endif ?></td>
      <td class="whitespace-nowrap text-right"><?php if (can('communications.update')): ?>
        <?php if ($m['status'] === 'failed'): ?><?= ui_post_button("/app/messages/{$m['id']}/retry", 'Reintentar', '', 'btn btn-secondary btn-sm') ?><?php endif ?>
        <?php if ($m['status'] === 'queued'): ?><?= ui_post_button("/app/messages/{$m['id']}/cancel", 'Cancelar', '¿Cancelar este mensaje?', 'btn btn-danger-soft btn-sm') ?><?php endif ?>
      <?php endif ?></td></tr>
  <?php endforeach ?>
  </tbody>
</table></div>
<?php endif ?>
