<?php
$editing = $member !== null;
App\Core\View::extend('layouts/app', ['title' => $editing ? 'Editar socio' : 'Nuevo socio',
    'breadcrumbs' => [['Socios', '/app/members'], [$editing ? $member['first_name'] . ' ' . $member['last_name'] : 'Nuevo', $editing ? "/app/members/{$member['id']}" : null]]]);
?>
<div class="page-header"><h1 class="page-title"><?= $editing ? 'Editar socio #' . (int) $member['member_number'] : 'Nuevo socio' ?></h1></div>
<?php if ($duplicates): ?>
  <div class="alert alert-warning mb-6">
    <p class="font-medium">Encontramos socios con datos parecidos:</p>
    <ul class="mt-2 list-disc pl-5">
      <?php foreach ($duplicates as $d): ?><li><a class="link" href="<?= e(url("/app/members/{$d['id']}")) ?>">#<?= (int) $d['member_number'] ?> <?= e($d['first_name'] . ' ' . $d['last_name']) ?></a> · <?= e($d['phone'] ?? '') ?> <?= e($d['email'] ?? '') ?></li><?php endforeach ?>
    </ul>
    <p class="mt-2">Si es una persona distinta, marca la casilla al final y guarda de nuevo.</p>
  </div>
<?php endif ?>
<form method="post" action="<?= e(url($editing ? "/app/members/{$member['id']}" : '/app/members')) ?>" class="space-y-6" data-loading>
  <?= csrf_field() ?>
  <section class="card grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
    <?= ui_field('first_name', 'Nombre(s)', $member['first_name'] ?? '', ['required' => true, 'maxlength' => 100, 'autofocus' => !$editing]) ?>
    <?= ui_field('last_name', 'Apellidos', $member['last_name'] ?? '', ['required' => true, 'maxlength' => 150]) ?>
    <?= ui_field('birth_date', 'Fecha de nacimiento', $member['birth_date'] ?? '', ['type' => 'date', 'max' => today_local()]) ?>
    <?= ui_field('phone', 'Teléfono', $member['phone'] ?? '', ['type' => 'tel', 'inputmode' => 'numeric', 'placeholder' => '10 dígitos']) ?>
    <?= ui_field('whatsapp', 'WhatsApp', $member['whatsapp'] ?? '', ['type' => 'tel', 'inputmode' => 'numeric']) ?>
    <?= ui_field('email', 'Correo', $member['email'] ?? '', ['type' => 'email']) ?>
    <?= ui_field('address', 'Dirección', $member['address'] ?? '', ['wrap' => 'sm:col-span-2']) ?>
    <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), $member['branch_id'] ?? tenant()->branchId(), ['required' => true]) ?>
    <?= ui_field('emergency_name', 'Contacto de emergencia', $member['emergency_name'] ?? '') ?>
    <?= ui_field('emergency_phone', 'Teléfono de emergencia', $member['emergency_phone'] ?? '', ['type' => 'tel', 'inputmode' => 'numeric']) ?>
    <?= ui_field('notes', 'Observaciones', $member['notes'] ?? '', ['type' => 'textarea', 'rows' => 3, 'wrap' => 'sm:col-span-2 lg:col-span-3']) ?>
    <?php if (!$editing): ?>
    <label class="flex items-start gap-2 text-sm sm:col-span-2 lg:col-span-3"><input type="checkbox" name="whatsapp_opt_in" value="1" class="checkbox mt-0.5" <?= old('whatsapp_opt_in') ? 'checked' : '' ?>>
      <span>El socio acepta recibir avisos por WhatsApp (vencimientos, pagos, clases)<span class="help block">Pregúntale antes de marcarlo. Puede cambiarlo después desde su expediente o su app.</span></span></label>
    <?php endif ?>
  </section>
  <?php if ($duplicates): ?>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="allow_duplicate" value="1" class="checkbox"> Confirmo que es una persona distinta</label>
  <?php endif ?>
  <div class="flex gap-3"><button class="btn btn-primary" type="submit">Guardar</button>
    <a href="<?= e(url($editing ? "/app/members/{$member['id']}" : '/app/members')) ?>" class="btn btn-secondary">Cancelar</a></div>
</form>
