<?php App\Core\View::extend('portal/layout', ['title' => 'Portal del socio']); ?>
<section class="card">
  <?php if (!empty($error)): ?><p class="alert alert-error mb-4"><?= e($error) ?></p><?php endif ?>
  <h2 class="text-lg font-semibold">Bienvenido</h2>
  <p class="mt-2 text-slate-600">Para entrar a tu portal abre el enlace personal que te envió tu gimnasio por WhatsApp. Si no lo tienes, pídelo en recepción.</p>
  <p class="mt-3 text-sm text-slate-500">Después puedes agregar el portal a tu pantalla de inicio para abrirlo como una app.</p>
</section>
