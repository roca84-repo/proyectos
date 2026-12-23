<?php
App\Core\View::extend('layouts/app', ['title' => 'Revisar pre-registro', 'breadcrumbs' => [['Socios', '/app/members'], ['Pre-registros', '/app/signups'], [$s['first_name'] . ' ' . $s['last_name'], null]]]);
$howF = App\Domain\Members\SignupService::HOW_FOUND;
$pending = $s['status'] === 'pending';
$backUrl = url('/app/signups' . ($pending ? '' : '?estado=' . $s['status']));
?>
<a href="<?= e($backUrl) ?>" class="mb-3 inline-flex items-center gap-1 text-sm font-medium text-slate-600 hover:text-slate-900">
  <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg> Regresar a pre-registros</a>
<div class="page-header"><div><h1 class="page-title"><?= e($s['first_name'] . ' ' . $s['last_name']) ?></h1>
  <p class="page-subtitle">Pre-registro recibido el <?= e(local_dt($s['created_at'])) ?> · <?= e($s['branch_name']) ?></p></div>
  <?= ui_badge(['pending' => 'Por revisar', 'approved' => 'Aprobado', 'rejected' => 'Rechazado'][$s['status']], ['pending' => 'yellow', 'approved' => 'green', 'rejected' => 'red'][$s['status']]) ?></div>

<?php if ($duplicates): ?>
  <div class="alert alert-warning mb-4 text-sm" role="alert"><p class="font-semibold">Puede que esta persona ya sea socia:</p>
    <ul class="mt-1 list-disc pl-5"><?php foreach ($duplicates as $d): ?><li><a class="link" href="<?= e(url("/app/members/{$d['id']}")) ?>">#<?= (int) $d['member_number'] ?> <?= e($d['first_name'] . ' ' . $d['last_name']) ?></a> · <?= e($d['phone'] ?? '') ?> <?= e($d['email'] ?? '') ?></li><?php endforeach ?></ul>
    <p class="mt-1">Si es la misma persona, rechaza la solicitud. Si es otra, marca «Es otra persona» antes de aprobar.</p></div>
<?php endif ?>

<div class="grid gap-6 lg:grid-cols-3">
  <form method="post" action="<?= e(url('/app/signups/' . $s['id'] . '/approve')) ?>" class="card space-y-4 lg:col-span-2" data-loading>
    <?= csrf_field() ?>
    <div><h2 class="card-title">Datos del socio</h2><p class="card-subtitle">Corrige lo que haga falta antes de aprobar.</p></div>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= ui_field('first_name', 'Nombre(s)', $s['first_name'], ['required' => true]) ?>
      <?= ui_field('last_name', 'Apellidos', $s['last_name'], ['required' => true]) ?>
      <?= ui_field('phone', 'Teléfono', $s['phone'], ['type' => 'tel']) ?>
      <?= ui_field('whatsapp', 'WhatsApp', $s['whatsapp'], ['type' => 'tel']) ?>
      <?= ui_field('email', 'Correo', $s['email'], ['type' => 'email']) ?>
      <?= ui_field('birth_date', 'Fecha de nacimiento', $s['birth_date'], ['type' => 'date']) ?>
      <?= ui_field('address', 'Dirección', $s['address'], ['wrap' => 'sm:col-span-2']) ?>
      <?= ui_field('emergency_name', 'Contacto de emergencia', $s['emergency_name']) ?>
      <?= ui_field('emergency_phone', 'Teléfono de emergencia', $s['emergency_phone'], ['type' => 'tel']) ?>
      <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), $s['branch_id'], ['required' => true]) ?>
      <?= ui_field('notes', 'Observaciones', '', ['type' => 'textarea', 'rows' => 2, 'wrap' => 'sm:col-span-2',
          'help' => 'Se agregan solas: fecha del pre-registro, por qué entró, cómo nos conoció, lesiones y lo que escribió sobre su salud.']) ?>
    </div>
    <?php if ($pending): ?>
      <?php if ($duplicates): ?><label class="flex items-center gap-2 text-sm"><input type="checkbox" name="allow_duplicate" value="1" class="checkbox"> Es otra persona: darla de alta de todas formas</label><?php endif ?>
      <button class="btn btn-primary"><?= icon('plus', 'h-4 w-4') ?> Aprobar y dar de alta</button>
    <?php endif ?>
  </form>

  <div class="space-y-6">
    <?php $ocr = json_decode((string) ($s['ocr_fields'] ?? ''), true) ?: []; ?>
    <?php if ($s['photo_path'] || $s['id_doc_path']): ?>
    <section class="card space-y-3 text-sm">
      <h2 class="card-title">Foto e identificación</h2>
      <div class="grid grid-cols-3 gap-3">
        <?php if ($s['photo_path']): ?>
          <a href="<?= e(url('/app/signups/' . $s['id'] . '/archivo?tipo=foto')) ?>" target="_blank" rel="noopener" class="col-span-1">
            <img src="<?= e(url('/app/signups/' . $s['id'] . '/archivo?tipo=foto')) ?>" alt="Foto de <?= e($s['first_name']) ?>" class="aspect-square w-full rounded-lg object-cover"></a>
        <?php endif ?>
        <?php if ($s['id_doc_path']): ?>
          <a href="<?= e(url('/app/signups/' . $s['id'] . '/archivo?tipo=id')) ?>" target="_blank" rel="noopener" class="<?= $s['photo_path'] ? 'col-span-2' : 'col-span-3' ?>">
            <img src="<?= e(url('/app/signups/' . $s['id'] . '/archivo?tipo=id')) ?>" alt="Identificación" class="w-full rounded-lg border border-slate-200 object-contain"></a>
        <?php endif ?>
      </div>
      <?php if ($s['id_doc_path']): ?><p class="text-xs text-slate-500"><?= e(App\Domain\Members\SignupService::DOC_TYPES[$s['id_doc_type']] ?? 'Identificación') ?> · toca la imagen para verla completa. Compara el nombre y la fecha de nacimiento con los datos.</p><?php endif ?>
      <?php if ($ocr): ?>
        <div class="rounded-lg bg-slate-50 p-2 text-xs text-slate-600"><p class="font-medium text-slate-700">Leído automáticamente de la credencial</p>
          <?php foreach (['first_name' => 'Nombre(s)', 'last_name' => 'Apellidos', 'birth_date' => 'Nacimiento', 'curp' => 'CURP', 'address' => 'Domicilio'] as $k => $lbl): if (empty($ocr[$k])) { continue; } ?>
            <p><?= $lbl ?>: <?= e($k === 'birth_date' ? local_date($ocr[$k]) : $ocr[$k]) ?><?= isset($s[$k]) && $s[$k] !== null && mb_strtolower((string) $s[$k]) !== mb_strtolower((string) $ocr[$k]) ? ' <span class="text-amber-700">(lo cambió)</span>' : '' ?></p>
          <?php endforeach ?></div>
      <?php endif ?>
      <p class="text-xs text-slate-500">Al aprobar, la foto queda como foto del socio y la identificación en su pestaña Documentos. Si rechazas, ambas se borran.</p>
    </section>
    <?php endif ?>
    <section class="card space-y-2 text-sm">
      <h2 class="card-title">Lo que nos dijo</h2>
      <?php if ($s['plan_name']): ?><p><span class="text-slate-500">Plan de interés:</span> <?= e($s['plan_name']) ?></p><?php endif ?>
      <p><span class="text-slate-500">Por qué entró:</span> <?= e($s['join_reasons'] ? App\Domain\Members\SignupService::reasonsText($s['join_reasons']) : '—') ?></p>
      <?php if ($s['has_injury'] !== null): ?>
        <p class="<?= $s['has_injury'] ? 'rounded-lg bg-amber-50 p-2 text-amber-900' : '' ?>"><span class="<?= $s['has_injury'] ? 'font-semibold' : 'text-slate-500' ?>">Lesión o secuela que afecta su movilidad:</span>
          <?= $s['has_injury'] ? 'Sí — ' . e($s['injury_notes']) : 'No' ?></p>
      <?php endif ?>
      <p><span class="text-slate-500">Nos conoció por:</span> <?= e($s['how_found'] ? ($howF[$s['how_found']] ?? $s['how_found']) : '—') ?></p>
      <p><span class="text-slate-500">Enfermedad o indicación médica:</span> <?= e($s['health_notes'] ?: 'Nada que reportar') ?></p>
      <?php if ($s['curp']): ?><p><span class="text-slate-500">CURP:</span> <span class="font-mono"><?= e($s['curp']) ?></span></p><?php endif ?>
      <p><span class="text-slate-500">Avisos por WhatsApp:</span> <?= (int) $s['whatsapp_opt_in'] ? 'Sí acepta' : 'No' ?></p>
      <p class="text-xs text-slate-500">Aceptó el aviso de privacidad el <?= e(local_dt($s['privacy_accepted_at'])) ?>.</p>
    </section>
    <?php if ($pending): ?>
    <form method="post" action="<?= e(url('/app/signups/' . $s['id'] . '/reject')) ?>" class="card space-y-3" data-loading data-confirm="¿Rechazar esta solicitud?">
      <?= csrf_field() ?><h2 class="card-title">Rechazar</h2>
      <?= ui_field('reason', 'Motivo', '', ['required' => true, 'placeholder' => 'Ej. ya es socio, registro de prueba…']) ?>
      <button class="btn btn-danger-soft w-full">Rechazar solicitud</button>
    </form>
    <?php elseif ($s['member_id']): ?>
      <a class="btn btn-secondary w-full" href="<?= e(url('/app/members/' . $s['member_id'])) ?>">Ver socio</a>
    <?php endif ?>
    <?php if (can('members.delete')): ?>
    <form method="post" action="<?= e(url('/app/signups/' . $s['id'] . '/delete')) ?>" class="card space-y-2" data-loading
          data-confirm="¿Eliminar el pre-registro de <?= e($s['first_name'] . ' ' . $s['last_name']) ?>? Se borran sus datos, foto e identificación. No se puede deshacer.">
      <?= csrf_field() ?><h2 class="card-title">Eliminar</h2>
      <p class="text-sm text-slate-500"><?= $s['member_id'] ? 'Se borra solo la solicitud; el socio dado de alta no cambia.' : 'Para registros de prueba, duplicados o spam. Se borra por completo.' ?></p>
      <button class="btn btn-danger-soft w-full">Eliminar pre-registro</button>
    </form>
    <?php endif ?>
    <a class="btn btn-secondary w-full" href="<?= e($backUrl) ?>">Regresar</a>
  </div>
</div>
