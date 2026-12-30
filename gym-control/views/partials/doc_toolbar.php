<?php
/** Barra para documentos dentro de la app: Volver, Compartir (celular) y PDF. Espera $back, $pdf y $file; va dentro de x-data="shareFile(...)". */
?>
  <div class="sticky top-0 z-10 -mx-1 mb-4 flex flex-wrap items-center gap-2 bg-slate-50/95 px-1 py-2 backdrop-blur">
    <a href="<?= e($back) ?>" @click="back($event)" class="btn btn-secondary">‹ Volver</a>
    <span class="flex-1"></span>
    <button type="button" class="btn btn-primary" x-show="canShare" x-cloak @click="share()" :disabled="busy">Compartir</button>
    <a href="<?= e($pdf) ?>" download="<?= e($file) ?>" class="btn btn-secondary"><?= icon('download', 'h-4 w-4') ?> PDF</a>
  </div>
  <p class="mb-3 text-sm text-red-700" x-show="err" x-text="err" role="alert"></p>

