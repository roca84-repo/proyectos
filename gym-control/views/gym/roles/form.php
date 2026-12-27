<?php
$editing = $role !== null;
$readonly = $editing && ($role['is_locked'] || !can('roles.update'));
App\Core\View::extend('layouts/app', ['title' => $editing ? $role['name'] : 'Nuevo rol',
    'breadcrumbs' => [['Roles y permisos', '/app/roles'], [$editing ? $role['name'] : 'Nuevo', null]]]);
$selected = old('permissions', $selected) ?: [];
$all = $editing && $role['is_locked'];
?>
<div class="page-header"><h1 class="page-title"><?= $editing ? e($role['name']) : 'Nuevo rol' ?></h1></div>
<?php if ($role && $role['is_locked']): ?><div class="alert alert-info mb-6">El rol de Propietario tiene todos los permisos y no se puede modificar.</div><?php endif ?>
<form method="post" action="<?= e(url($editing ? "/app/roles/{$role['id']}" : '/app/roles')) ?>" class="space-y-6" data-loading x-data>
  <?= csrf_field() ?>
  <fieldset class="card grid gap-4 sm:grid-cols-2" <?= $readonly ? 'disabled' : '' ?>>
    <?= ui_field('name', 'Nombre del rol', $role['name'] ?? '', ['required' => true, 'maxlength' => 100]) ?>
    <?= ui_field('description', 'Descripción', $role['description'] ?? '', ['maxlength' => 255]) ?>
    <label class="flex items-center gap-2 text-sm sm:col-span-2">
      <input type="checkbox" name="requires_mfa" value="1" class="checkbox" <?= old('requires_mfa', $role['requires_mfa'] ?? 0) ? 'checked' : '' ?>>
      Exigir verificación en dos pasos a quien tenga este rol (solo si la empresa la activa en Configuración)
    </label>
  </fieldset>
  <fieldset class="card p-0" <?= $readonly ? 'disabled' : '' ?>>
    <div class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
      <div><h2 class="card-title">Permisos</h2><p class="card-subtitle">Marca lo que este rol puede hacer en cada módulo. Los módulos de fases futuras ya quedan configurados.</p></div>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Módulo</th><?php foreach ($catalog['actions'] as $a => $label): ?><th class="text-center"><?= e($label) ?></th><?php endforeach ?></tr></thead>
        <tbody>
        <?php foreach ($catalog['modules'] as $module => [$name, $actions, $phase]): ?>
          <tr>
            <td><span class="font-medium"><?= e($name) ?></span><?= $phase > 1 ? ' ' . ui_badge("Fase $phase", 'gray') : '' ?></td>
            <?php foreach (array_keys($catalog['actions']) as $a): $key = "$module.$a"; ?>
              <td class="text-center">
                <?php if (in_array($a, $actions, true)): ?>
                  <input type="checkbox" name="permissions[]" value="<?= e($key) ?>" class="checkbox" aria-label="<?= e($name . ': ' . $catalog['actions'][$a]) ?>"
                    <?= $all || in_array($key, $selected, true) ? 'checked' : '' ?>>
                <?php endif ?>
              </td>
            <?php endforeach ?>
          </tr>
        <?php endforeach ?>
        </tbody>
      </table>
    </div>
  </fieldset>
  <?php if (!$readonly): ?>
    <div class="flex gap-3"><button class="btn btn-primary" type="submit">Guardar</button><a href="<?= e(url('/app/roles')) ?>" class="btn btn-secondary">Cancelar</a></div>
  <?php endif ?>
</form>
