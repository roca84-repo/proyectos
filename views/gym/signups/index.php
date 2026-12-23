<?php
App\Core\View::extend('layouts/app', ['title' => 'Pre-registros', 'breadcrumbs' => [['Socios', '/app/members'], ['Pre-registros', null]]]);
$url = $link['key'] ? rtrim(url('/'), '/') . '/alta/' . $link['key'] : null;
$tabs = ['pending' => 'Por revisar', 'approved' => 'Aprobados', 'rejected' => 'Rechazados'];
$howF = App\Domain\Members\SignupService::HOW_FOUND;
?>
<div class="page-header"><div><h1 class="page-title">Pre-registros</h1>
  <p class="page-subtitle">Solicitudes que llegan desde la liga de registro. Revisa los datos y aprueba para darlos de alta como socios.</p></div></div>
<div class="grid gap-6 xl:grid-cols-3">
  <div class="xl:col-span-2">
    <nav class="mb-4 flex flex-wrap gap-2" aria-label="Estado">
      <?php foreach ($tabs as $k => $label): $on = $tab === $k; ?>
        <a href="<?= e(url('/app/signups' . ($k === 'pending' ? '' : '?estado=' . $k))) ?>" <?= $on ? 'aria-current="page"' : '' ?>
           class="inline-flex items-center gap-1.5 rounded-full border px-4 py-1.5 text-sm font-semibold <?= $on ? 'border-slate-800 bg-slate-800 text-white' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50' ?>">
          <?= e($label) ?><?php if ($k === 'pending'): ?> <span class="<?= $on ? '' : 'text-slate-500' ?>"><?= $pending ?></span><?php endif ?></a>
      <?php endforeach ?>
    </nav>
    <?php if (!$rows): ?>
      <?= ui_empty($tab === 'pending' ? 'No hay solicitudes por revisar' : 'Sin solicitudes', $tab === 'pending' ? 'Comparte tu liga de registro y aquí aparecerán las personas que se registren.' : '') ?>
    <?php else: ?>
    <div class="table-wrap card p-0"><table class="table text-sm">
      <thead><tr><th>Solicitante</th><th>Teléfono</th><th>Por qué entró</th><th>Recibido</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $s): ?>
        <tr>
          <td><p class="font-semibold"><?= e($s['first_name'] . ' ' . $s['last_name']) ?></p>
            <p class="text-xs text-slate-500"><?= e($s['email'] ?? '') ?><?= count($rows) && $s['how_found'] ? ($s['email'] ? ' · ' : '') . e($howF[$s['how_found']] ?? '') : '' ?></p>
            <?php if (!empty($s['has_injury'])): ?><p class="mt-1"><?= ui_badge('Lesión o secuela', 'yellow') ?></p><?php endif ?>
            <?php if ($s['photo_path'] || $s['id_doc_path']): ?><p class="mt-1 flex gap-1"><?= $s['photo_path'] ? ui_badge('Con foto', 'blue') : '' ?><?= $s['id_doc_path'] ? ui_badge(\App\Domain\Members\SignupService::DOC_TYPES[$s['id_doc_type']] ?? 'Identificación', 'blue') : '' ?></p><?php endif ?>
            <?php if ($s['status'] === 'rejected'): ?><p class="text-xs text-red-700">Rechazado: <?= e($s['reject_reason']) ?></p><?php endif ?></td>
          <td><?= e($s['phone']) ?></td>
          <td class="max-w-[14rem] text-xs"><?= e($s['join_reasons'] ? \App\Domain\Members\SignupService::reasonsText($s['join_reasons']) : ($s['plan_name'] ?? '—')) ?></td>
          <td class="whitespace-nowrap"><?= e(local_dt($s['created_at'])) ?></td>
          <td class="text-right"><div class="flex items-center justify-end gap-2">
            <?php if ($s['status'] === 'pending'): ?><a class="btn btn-primary btn-sm" href="<?= e(url('/app/signups/' . $s['id'])) ?>">Revisar</a>
            <?php else: ?><a class="btn btn-secondary btn-sm" href="<?= e(url('/app/signups/' . $s['id'])) ?>">Ver</a><?php endif ?>
            <?php if (can('members.delete')): ?>
              <form method="post" action="<?= e(url('/app/signups/' . $s['id'] . '/delete')) ?>" data-loading
                    data-confirm="¿Eliminar el pre-registro de <?= e($s['first_name'] . ' ' . $s['last_name']) ?>? No se puede deshacer."><?= csrf_field() ?>
                <button class="btn btn-sm text-red-700 hover:bg-red-50" title="Eliminar" aria-label="Eliminar pre-registro de <?= e($s['first_name']) ?>">
                  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14M10 11v6M14 11v6"/></svg></button></form>
            <?php endif ?></div></td>
        </tr>
      <?php endforeach ?>
      </tbody>
    </table></div>
    <?php endif ?>
  </div>

  <aside class="space-y-6">
    <section class="card space-y-4">
      <div class="flex items-start justify-between gap-2"><div><h2 class="card-title">Liga de registro</h2>
        <p class="card-subtitle">Compártela por WhatsApp o redes, o imprime el código QR para recepción.</p></div>
        <?= ui_badge($link['enabled'] ? 'Activa' : 'Desactivada', $link['enabled'] ? 'green' : 'gray') ?></div>
      <?php if ($link['enabled'] && $url): ?>
        <div class="flex gap-2"><input id="signup-url" class="input font-mono text-xs" readonly value="<?= e($url) ?>"><button type="button" class="btn btn-secondary" data-copy="#signup-url">Copiar</button></div>
        <div class="flex flex-wrap gap-2">
          <a class="btn btn-secondary btn-sm" target="_blank" rel="noopener" href="<?= e('https://wa.me/?text=' . rawurlencode('Regístrate en ' . tenant()->organization()['name'] . ' aquí: ' . $url)) ?>">Compartir por WhatsApp</a>
          <a class="btn btn-secondary btn-sm" target="_blank" rel="noopener" href="<?= e($url) ?>">Abrir formulario</a>
        </div>
        <div class="mx-auto h-48 w-48 rounded-lg bg-white p-2 ring-1 ring-slate-200" data-qr="<?= e($url) ?>" aria-label="Código QR de la liga de registro"></div>
        <p class="text-center text-xs text-slate-500">Para imprimirlo, haz captura de pantalla o usa Imprimir del navegador.</p>
      <?php endif ?>
      <?php if (can('settings.update')): ?>
        <form method="post" action="<?= e(url('/app/signups/settings')) ?>" class="space-y-3" data-loading><?= csrf_field() ?>
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" class="checkbox" <?= $link['enabled'] ? 'checked' : '' ?>> Recibir registros en línea</label>
          <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="id_scan" value="1" class="checkbox mt-0.5" <?= !empty($link['id_scan']) ? 'checked' : '' ?>>
            <span>Pedir foto de la identificación <span class="block text-xs text-slate-500">INE o credencial de estudiante; se leen sus datos para llenar el formulario.</span></span></label>
          <?php if ($link['key']): ?><label class="flex items-start gap-2 text-sm"><input type="checkbox" name="new_link" value="1" class="checkbox mt-0.5">
            <span>Generar liga nueva <span class="block text-xs text-slate-500">La liga y el QR anteriores dejan de funcionar.</span></span></label><?php endif ?>
          <button class="btn btn-primary w-full">Guardar</button>
        </form>
      <?php endif ?>
    </section>
  </aside>
</div>
