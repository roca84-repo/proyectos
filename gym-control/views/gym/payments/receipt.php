<?php
App\Core\View::extend('layouts/app', ['title' => 'Recibo ' . $p['folio'], 'breadcrumbs' => [['Pagos', '/app/payments'], [$p['folio'], '/app/payments/' . $p['id']], ['Recibo', null]]]);
$pdf = url("/app/payments/{$p['id']}/receipt");
$file = 'recibo-' . $p['folio'] . '.pdf';
?>
<div x-data="shareFile(<?= e(json_encode(['url' => $pdf, 'name' => $file], JSON_UNESCAPED_SLASHES)) ?>)" class="mx-auto max-w-md">
  <?= App\Core\View::partial('partials/doc_toolbar', ['back' => url('/app/payments/' . (int) $p['id']), 'pdf' => $pdf, 'file' => $file]) ?>
  <?= App\Core\View::partial('partials/receipt_card', ['p' => $p, 'org' => $org]) ?>
</div>
