<?php App\Core\View::extend('layouts/app', ['title' => 'Ajustes', 'breadcrumbs' => [['Ajustes', null]]]); ?>
<div class="page-header"><div><h1 class="page-title">Ajustes de la plataforma</h1></div></div>
<form method="post" action="<?= e(url('/saas/settings')) ?>" class="card max-w-2xl space-y-4"><?= csrf_field() ?>
  <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="superadmin_mfa" value="1" class="checkbox mt-0.5" <?= $superadmin_mfa ? 'checked' : '' ?>>
    <span><span class="font-medium">Exigir verificación en dos pasos a los superadministradores</span>
      <span class="help block">El superadministrador puede ver y modificar todas las empresas. Si se desactiva, cada superadministrador decide si la usa desde «Mi cuenta».</span></span></label>
  <p class="text-sm text-slate-600">La verificación del personal de cada gimnasio la decide cada empresa en su Configuración.</p>
  <button class="btn btn-primary" type="submit">Guardar</button>
</form>
