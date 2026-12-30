<?php
/** Ticket de venta para impresora térmica (58 u 80 mm). Página sin menú: se imprime al abrir. */
$customer = $s['member_id'] ? '#' . (int) $s['member_number'] . ' ' . $s['member_name'] : ($s['customer_name'] ?: 'Público en general');
$address = trim(implode(', ', array_filter([$org['street'] ?? null, $org['city'] ?? null, $org['state'] ?? null])));
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Ticket <?= e($s['folio']) ?></title>
<link rel="stylesheet" href="<?= asset('app.css') ?>">
<style>
  @page { size: 80mm auto; margin: 3mm; }
  body { background: #f1f5f9; }
  .ticket { width: 72mm; margin: 16px auto; background: #fff; padding: 4mm; font: 12px/1.35 ui-monospace, Menlo, Consolas, monospace; color: #000; }
  .ticket hr { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
  .row { display: flex; justify-content: space-between; gap: 8px; }
  @media print { body { background: #fff; } .ticket { margin: 0; width: auto; padding: 0; } .no-print { display: none !important; } }
</style>
</head>
<body data-autoprint>
<div class="no-print mx-auto mt-4 flex max-w-xs justify-center gap-2">
  <a class="btn btn-secondary" href="<?= e(url('/app/pos/sales/' . (int) $s['id'])) ?>" data-back>‹ Volver</a>
  <button type="button" class="btn btn-primary" data-print>Imprimir</button>
</div>
<div class="ticket">
  <p style="text-align:center;font-weight:700;font-size:14px"><?= e($org['name']) ?></p>
  <?php if (!empty($org['legal_name']) || !empty($org['rfc'])): ?><p style="text-align:center"><?= e(trim(($org['legal_name'] ?? '') . ' ' . (!empty($org['rfc']) ? 'RFC ' . $org['rfc'] : ''))) ?></p><?php endif ?>
  <?php if ($address): ?><p style="text-align:center"><?= e($address) ?></p><?php endif ?>
  <p style="text-align:center"><?= e($s['branch_name']) ?><?= !empty($org['phone']) ? ' · Tel. ' . e($org['phone']) : '' ?></p>
  <hr>
  <div class="row"><span>Ticket</span><span><?= e($s['folio']) ?></span></div>
  <div class="row"><span>Fecha</span><span><?= e(local_dt($s['created_at'])) ?></span></div>
  <div class="row"><span>Cliente</span><span style="text-align:right"><?= e($customer) ?></span></div>
  <div class="row"><span>Atendió</span><span><?= e($s['seller']) ?></span></div>
  <hr>
  <?php foreach ($s['items'] as $i): ?>
    <div><?= e($i['description']) ?></div>
    <div class="row"><span><?= (int) $i['quantity'] ?> x <?= e(money($i['unit_price'])) ?></span><span><?= e(money($i['total'])) ?></span></div>
  <?php endforeach ?>
  <hr>
  <div class="row"><span>Subtotal</span><span><?= e(money($s['subtotal'])) ?></span></div>
  <?php if ((float) $s['discount'] > 0): ?><div class="row"><span>Descuento</span><span>-<?= e(money($s['discount'])) ?></span></div><?php endif ?>
  <div class="row" style="font-weight:700;font-size:14px"><span>TOTAL</span><span><?= e(money($s['total'])) ?></span></div>
  <div class="row"><span><?= e($s['method_name']) ?></span><span><?= e(money($s['received'] !== null ? $s['received'] : $s['total'])) ?></span></div>
  <?php if ($s['received'] !== null && (float) $s['received'] > (float) $s['total']): ?><div class="row"><span>Cambio</span><span><?= e(money((float) $s['received'] - (float) $s['total'])) ?></span></div><?php endif ?>
  <?php if ($s['reference']): ?><div class="row"><span>Ref.</span><span><?= e($s['reference']) ?></span></div><?php endif ?>
  <?php if ((float) $s['refunded'] > 0): ?><hr><div class="row"><span>Devuelto</span><span>-<?= e(money($s['refunded'])) ?></span></div><?php endif ?>
  <hr>
  <p style="text-align:center">¡Gracias por tu compra!</p>
  <p style="text-align:center;font-size:10px">Este ticket no es un comprobante fiscal.</p>
</div>
<script src="<?= asset('app.js') ?>"></script>
</body>
</html>
