<?php
App\Core\View::extend('portal/layout', ['title' => 'Recibo ' . $p['folio']]);
$pdf = url("/portal/pagos/{$p['id']}/recibo.pdf");
$file = 'recibo-' . $p['folio'] . '.pdf';
?>
<div x-data="shareFile(<?= e(json_encode(['url' => $pdf, 'name' => $file], JSON_UNESCAPED_SLASHES)) ?>)">
  <?= App\Core\View::partial('partials/doc_toolbar', ['back' => url('/portal/pagos'), 'pdf' => $pdf, 'file' => $file]) ?>
  <?= App\Core\View::partial('partials/receipt_card', ['p' => $p, 'org' => $org]) ?>
</div>
