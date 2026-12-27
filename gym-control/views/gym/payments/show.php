<?php
App\Core\View::extend('layouts/app', ['title' => 'Pago ' . $p['folio'], 'breadcrumbs' => [['Pagos', '/app/payments'], [$p['folio'], null]]]);
$advance = round((float) $p['amount'] - (float) $p['applied_amount'], 2);
?>
<div class="page-header">
  <div><h1 class="page-title">Pago <?= e($p['folio']) ?></h1>
    <p class="page-subtitle"><a class="link" href="<?= e(url("/app/members/{$p['member_id']}?tab=cuentas")) ?>">#<?= (int) $p['member_number'] ?> <?= e($p['member_name']) ?></a> · <?= e(local_dt($p['paid_at'])) ?></p></div>
  <div class="flex gap-2"><?= ui_badge(label('payment_status', $p['status']), status_tone($p['status'])) ?>
    <a class="btn btn-primary" href="<?= e(url("/app/payments/{$p['id']}/receipt")) ?>" target="_blank" rel="noopener"><?= icon('download', 'h-4 w-4') ?> Recibo PDF</a></div>
</div>
<div class="grid gap-6 lg:grid-cols-3">
  <section class="card lg:col-span-2">
    <dl class="grid gap-4 text-sm sm:grid-cols-3">
      <div><dt class="text-slate-500">Importe</dt><dd class="text-2xl font-semibold"><?= e(money($p['amount'])) ?></dd></div>
      <div><dt class="text-slate-500">Método</dt><dd><?= e($p['method_name']) ?><?= $p['reference'] ? ' · ' . e($p['reference']) : '' ?></dd></div>
      <div><dt class="text-slate-500">Recibió</dt><dd><?= e($p['received_by_name']) ?> · <?= e($p['branch_name']) ?></dd></div>
      <div><dt class="text-slate-500">Caja</dt><dd><?php if ($p['cash_session_id']): ?><a class="link" href="<?= e(url("/app/cash/sessions/{$p['cash_session_id']}")) ?>"><?= e($p['session_folio']) ?></a><?php else: ?>Pago en línea (fuera de caja)<?php endif ?></dd></div>
      <div><dt class="text-slate-500">Aplicado a cuentas</dt><dd><?= e(money($p['applied_amount'])) ?></dd></div>
      <div><dt class="text-slate-500">Anticipo sin aplicar</dt><dd><?= e(money($advance)) ?></dd></div>
    </dl>
    <h2 class="card-title mt-6">Conceptos pagados</h2>
    <ul class="mt-2 divide-y divide-slate-100 text-sm">
      <?php foreach ($p['applications'] as $a): ?><li class="flex justify-between py-2"><span><span class="font-mono text-xs text-slate-500"><?= e($a['folio']) ?></span> <?= e($a['description']) ?></span><span><?= e(money($a['amount'])) ?></span></li><?php endforeach ?>
      <?php if (!$p['applications']): ?><li class="py-2 text-slate-500">Todo el pago quedó como anticipo.</li><?php endif ?>
    </ul>
    <?php if ($p['notes']): ?><p class="mt-4 text-sm text-slate-600">Nota: <?= e($p['notes']) ?></p><?php endif ?>
  </section>
  <section class="card h-fit">
    <?php if ($p['reversal']): ?>
      <h2 class="card-title text-red-700">Pago reversado</h2>
      <p class="mt-2 text-sm"><?= e($p['reversal']['reason']) ?></p>
      <p class="mt-2 text-xs text-slate-500">Autorizó <?= e($p['reversal']['authorized_name']) ?> · <?= e(local_dt($p['reversal']['created_at'])) ?></p>
    <?php elseif (can('payments.authorize')): ?>
      <h2 class="card-title">Reversar pago</h2>
      <p class="card-subtitle">El pago no se borra: queda marcado como reversado, las cuentas recuperan su saldo y se registra la salida en la caja abierta.</p>
      <?php if (!$session && ($p['channel'] ?? 'desk') !== 'online'): ?><p class="mt-3 text-sm text-amber-700">Necesitas una caja abierta en esta sucursal para registrar la devolución.</p><?php else: ?>
      <?php if (($p['channel'] ?? 'desk') === 'online'): ?><p class="mt-3 text-sm text-slate-600">Es un pago en línea: haz el reembolso en Mercado Pago; aquí solo se cancela su aplicación.</p><?php endif ?>
      <form method="post" action="<?= e(url("/app/payments/{$p['id']}/reverse")) ?>" class="mt-4 space-y-3" data-confirm="¿Reversar el pago <?= e($p['folio']) ?> por <?= e(money($p['amount'])) ?>? Esta acción queda auditada y no se puede deshacer.">
        <?= csrf_field() ?><?= ui_field('reason', 'Motivo', '', ['required' => true, 'maxlength' => 255]) ?>
        <button class="btn btn-danger w-full">Reversar</button>
      </form><?php endif ?>
    <?php else: ?>
      <h2 class="card-title">¿Hay un error en este pago?</h2>
      <p class="mt-2 text-sm text-slate-600">Solo un supervisor con permiso de autorizar puede reversarlo. Pídeselo indicando el folio <b><?= e($p['folio']) ?></b>.</p>
    <?php endif ?>
  </section>
</div>
