<?php App\Core\View::extend('portal/layout', ['title' => 'Pagos']); ?>
<?php if ($pending): ?>
<section class="card"><h2 class="font-semibold">Saldo pendiente</h2>
  <ul class="mt-2 divide-y divide-slate-100 text-sm"><?php foreach ($pending as $p): ?>
    <li class="flex justify-between gap-2 py-2"><span><?= e($p['description']) ?><span class="block text-xs text-slate-500">Vence <?= e(local_date($p['due_on'])) ?></span></span><span class="font-semibold"><?= e(money($p['balance'])) ?></span></li>
  <?php endforeach ?></ul>
  <p class="mt-2 text-xs text-slate-500">Paga en recepción.</p></section>
<?php endif ?>
<section class="card p-0"><h2 class="px-4 pt-4 font-semibold">Mis pagos</h2>
  <ul class="mt-2 divide-y divide-slate-100 text-sm">
    <?php foreach ($payments as $p): ?>
      <li class="flex items-center justify-between gap-2 px-4 py-3"><span><span class="block font-medium"><?= e(money($p['amount'])) ?><?= $p['status'] === 'reversed' ? ' · reversado' : '' ?></span>
        <span class="text-xs text-slate-500"><?= e(local_dt($p['paid_at'], 'd/m/Y')) ?> · <?= e($p['method']) ?> · <?= e($p['folio']) ?></span></span>
        <a class="btn btn-secondary btn-sm" href="<?= e(url("/portal/pagos/{$p['id']}/recibo")) ?>">Recibo</a></li>
    <?php endforeach ?>
    <?php if (!$payments): ?><li class="px-4 py-6 text-center text-slate-500">Aún no hay pagos.</li><?php endif ?>
  </ul></section>
