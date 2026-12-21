<?php
App\Core\View::extend('pay/frame', ['title' => 'Elige tu plan', 'l' => $l]);
$labels = ['daily' => 'día', 'weekly' => 'semana', 'biweekly' => 'quincena', 'monthly' => 'mes', 'quarterly' => 'trimestre', 'semiannual' => 'semestre', 'annual' => 'año'];
?>
<?php if (!$l): ?>
  <div class="card text-center"><h1 class="text-lg font-semibold">Liga no válida</h1>
    <p class="mt-2 text-sm text-slate-600">Esta liga de pago no existe o ya no está disponible. Pide una nueva a tu gimnasio.</p></div>
<?php elseif ($l['expired']): ?>
  <div class="card text-center"><h1 class="text-lg font-semibold"><?= $l['status'] === 'paid' ? '¡Gracias por tu pago!' : 'Liga vencida' ?></h1>
    <p class="mt-2 text-sm text-slate-600"><?= $l['status'] === 'paid' ? 'Esta liga ya se usó. Si necesitas pagar otra vez, pide una nueva liga a tu gimnasio.' : 'Esta liga ya venció. Pide una nueva a tu gimnasio.' ?></p></div>
<?php else: ?>
  <div class="card">
    <h1 class="text-lg font-semibold">Hola, <?= e($l['member']['first_name']) ?></h1>
    <?php if ($current): ?>
      <p class="mt-1 text-sm text-slate-600">Tu membresía <b><?= e($current['plan']) ?></b>
        <?php if ($current['ends_on']): ?><?= $current['ends_on'] < today_local($l['org']['timezone']) ? 'venció' : 'vence' ?> el <b><?= e(local_date($current['ends_on'])) ?></b><?php endif ?>.</p>
    <?php else: ?>
      <p class="mt-1 text-sm text-slate-600">Elige el plan que quieres contratar.</p>
    <?php endif ?>
    <?php if ($error): ?><div class="alert alert-error mt-4" role="alert"><?= e($error) ?></div><?php endif ?>
  </div>
  <?php if (!$options): ?>
    <div class="card mt-4 text-sm text-slate-600">Por ahora no hay planes para pagar en línea. Puedes pagar en recepción.</div>
  <?php elseif (!$mp): ?>
    <div class="card mt-4 text-sm text-slate-600">Este gimnasio todavía no recibe pagos en línea. Estos son sus planes; puedes pagar en recepción.</div>
  <?php endif ?>
  <?php if ($options): ?>
  <form method="post" action="<?= e(url('/pagar/' . $token)) ?>" class="mt-4 space-y-3" x-data="{ plan: '<?= (int) $options[0]['id'] ?>' }" data-loading>
    <input type="hidden" name="k" value="<?= e(App\Http\Controllers\Api\PayController::sig($token)) ?>">
    <?php foreach ($options as $p): ?>
      <label class="card flex cursor-pointer items-center gap-3 p-4 transition" :class="plan === '<?= (int) $p['id'] ?>' ? 'ring-2 ring-brand-500' : ''">
        <input type="radio" name="plan_id" value="<?= (int) $p['id'] ?>" class="h-5 w-5 accent-brand-600" x-model="plan" <?= $mp ? '' : 'disabled' ?>>
        <span class="flex-1"><span class="block font-semibold"><?= e($p['name']) ?></span>
          <?php if ($p['current']): ?><span class="text-xs font-medium text-emerald-700">Tu plan actual · renovar</span><?php endif ?>
          <?php if ($p['description']): ?><span class="block text-xs text-slate-500"><?= e($p['description']) ?></span><?php endif ?></span>
        <span class="text-right"><span class="block text-lg font-semibold"><?= e(money($p['price'])) ?></span>
          <?php if (isset($labels[$p['duration_type']])): ?><span class="text-xs text-slate-500">por <?= $labels[$p['duration_type']] ?></span><?php endif ?></span>
      </label>
    <?php endforeach ?>
    <?php if ($mp): ?><button class="btn btn-primary w-full py-3 text-base">Pagar con Mercado Pago</button>
      <p class="text-center text-xs text-slate-500">Tarjeta de crédito o débito, OXXO, transferencia o saldo en Mercado Pago.</p><?php endif ?>
  </form>
  <?php endif ?>
<?php endif ?>
