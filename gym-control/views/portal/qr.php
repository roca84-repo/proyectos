<?php App\Core\View::extend('portal/layout', ['title' => 'Mi QR']); ?>
<section class="card text-center" x-data="credential(<?= e(json_encode(['codeUrl' => url('/portal/qr/code')], JSON_UNESCAPED_SLASHES)) ?>)">
  <p class="font-semibold"><?= e($l['member']['first_name']) ?> · #<?= (int) $l['member']['member_number'] ?></p>
  <div class="mx-auto mt-4 aspect-square w-full max-w-72 rounded-2xl bg-white p-2 ring-1 ring-slate-200" x-html="svg" role="img" aria-label="Código QR de acceso"></div>
  <p class="mt-3 text-sm text-slate-600" x-show="!error && left > 0">Se actualiza solo · <span x-text="left"></span> s</p>
  <p class="mt-3 text-sm font-medium text-red-700" x-show="error" x-cloak x-text="error"></p>
  <button type="button" class="btn btn-secondary mt-3" x-on:click="refresh()">Actualizar código</button>
  <p class="mt-4 text-xs text-slate-500">Muéstralo en recepción. Una captura no sirve: el código vence en segundos.</p>
</section>
