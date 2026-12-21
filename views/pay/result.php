<?php
App\Core\View::extend('pay/frame', ['title' => 'Resultado del pago', 'l' => $l]);
$state = $c['status'] ?? null;
$st = in_array($state, ['approved', 'rejected', 'cancelled'], true) ? $state : ($mpStatus === 'approved' ? 'processing' : ($mpStatus === 'rejected' || $mpStatus === 'failure' ? 'rejected' : 'pending'));
?>
<div class="card text-center">
  <?php if ($st === 'approved'): ?>
    <p class="text-4xl">✅</p><h1 class="mt-2 text-lg font-semibold">¡Pago recibido!</h1>
    <p class="mt-2 text-sm text-slate-600">Tu pago de <b><?= e(money($c['amount'])) ?></b> por <b><?= e($c['plan']) ?></b> quedó registrado. ¡Nos vemos en el gimnasio!</p>
  <?php elseif ($st === 'processing'): ?>
    <p class="text-4xl">⏳</p><h1 class="mt-2 text-lg font-semibold">Pago aprobado, registrándolo…</h1>
    <p class="mt-2 text-sm text-slate-600">Mercado Pago aprobó tu pago. En unos minutos quedará registrado en tu membresía; si tienes avisos por WhatsApp, te llegará la confirmación.</p>
  <?php elseif ($st === 'rejected' || $st === 'cancelled'): ?>
    <p class="text-4xl">⚠️</p><h1 class="mt-2 text-lg font-semibold">El pago no se completó</h1>
    <p class="mt-2 text-sm text-slate-600">No se hizo ningún cargo. Puedes intentarlo de nuevo con otro método.</p>
    <a class="btn btn-primary mt-4 w-full" href="<?= e(url('/pagar/' . $token)) ?>">Intentar de nuevo</a>
  <?php else: ?>
    <p class="text-4xl">🕒</p><h1 class="mt-2 text-lg font-semibold">Pago pendiente</h1>
    <p class="mt-2 text-sm text-slate-600">Si pagaste en OXXO o por transferencia, tu membresía se renovará sola cuando Mercado Pago confirme el pago (puede tardar unas horas).</p>
  <?php endif ?>
</div>
