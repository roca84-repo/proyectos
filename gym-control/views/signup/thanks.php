<?php App\Core\View::extend('signup/frame', ['title' => 'Registro enviado', 'org' => $org, 'key' => $key]); ?>
<div class="card text-center">
  <div class="mx-auto grid h-14 w-14 place-items-center rounded-full bg-emerald-100 text-3xl text-emerald-700">✓</div>
  <h1 class="mt-3 text-lg font-semibold">¡Gracias! Recibimos tu registro</h1>
  <p class="mt-2 text-sm text-slate-600">En <?= e($org['name']) ?> revisaremos tus datos y te confirmaremos tu alta. Cuando llegues, solo dinos tu nombre en recepción.</p>
</div>
