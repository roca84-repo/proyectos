<?php App\Core\View::extend('layouts/app', ['title' => $ticket['folio'], 'breadcrumbs' => [['Soporte', '/saas/tickets'], [$ticket['folio'], null]]]); ?>
<div class="page-header"><div><h1 class="page-title"><?= e($ticket['subject']) ?></h1>
  <p class="page-subtitle"><span class="font-mono"><?= e($ticket['folio']) ?></span> · <a class="link" href="<?= e(url("/saas/organizations/{$ticket['organization_id']}")) ?>"><?= e($ticket['organization_name']) ?></a></p></div></div>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="lg:col-span-2">
    <?= App\Core\View::partial('partials/ticket_thread', ['ticket' => $ticket]) ?>
    <?php if ($ticket['status'] !== 'cerrado'): ?>
    <form method="post" action="<?= e(url("/saas/tickets/{$ticket['id']}/reply")) ?>" class="card mt-6 space-y-3" data-loading>
      <?= csrf_field() ?>
      <?= ui_field('body', 'Responder', '', ['type' => 'textarea', 'rows' => 4, 'required' => true]) ?>
      <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="is_internal" value="1" class="checkbox"> Nota interna (el cliente no la ve)</label>
      <button class="btn btn-primary" type="submit">Enviar</button>
    </form>
    <?php endif ?>
  </div>
  <form method="post" action="<?= e(url("/saas/tickets/{$ticket['id']}/manage")) ?>" class="card h-fit space-y-4" data-loading>
    <?= csrf_field() ?>
    <h2 class="card-title">Gestión</h2>
    <?= ui_select('status', 'Estado', app()->config('labels.ticket_status'), $ticket['status'], ['required' => true]) ?>
    <?= ui_select('priority', 'Prioridad', app()->config('labels.ticket_priority'), $ticket['priority'], ['required' => true]) ?>
    <?= ui_select('assigned_to', 'Responsable', array_column($admins, 'name', 'id'), $ticket['assigned_to'], ['placeholder' => 'Sin asignar']) ?>
    <p class="text-xs text-slate-500">Abierto <?= e(local_dt($ticket['created_at'])) ?><?= $ticket['closed_at'] ? ' · Cerrado ' . e(local_dt($ticket['closed_at'])) : '' ?></p>
    <button class="btn btn-primary w-full" type="submit">Actualizar</button>
  </form>
</div>
