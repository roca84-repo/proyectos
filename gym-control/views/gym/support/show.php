<?php App\Core\View::extend('layouts/app', ['title' => $ticket['folio'], 'breadcrumbs' => [['Soporte', '/app/support'], [$ticket['folio'], null]]]); ?>
<div class="page-header">
  <div><h1 class="page-title"><?= e($ticket['subject']) ?></h1>
    <p class="page-subtitle font-mono"><?= e($ticket['folio']) ?> · <?= e(label('ticket_type', $ticket['type'])) ?></p></div>
  <div class="flex gap-2"><?= ui_badge(label('ticket_priority', $ticket['priority']), status_tone($ticket['priority'])) ?><?= ui_badge(label('ticket_status', $ticket['status']), status_tone($ticket['status'])) ?></div>
</div>
<div class="max-w-3xl">
  <?= App\Core\View::partial('partials/ticket_thread', ['ticket' => $ticket]) ?>
  <?php if ($ticket['status'] !== 'cerrado' && can('support.create')): ?>
    <form method="post" action="<?= e(url("/app/support/{$ticket['id']}/reply")) ?>" class="card mt-6 space-y-3" data-loading>
      <?= csrf_field() ?>
      <?= ui_field('body', 'Responder', '', ['type' => 'textarea', 'rows' => 4, 'required' => true]) ?>
      <button class="btn btn-primary" type="submit">Enviar respuesta</button>
    </form>
  <?php endif ?>
</div>
