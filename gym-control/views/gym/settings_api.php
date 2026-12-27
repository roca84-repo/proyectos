<?php
App\Core\View::extend('layouts/app', ['title' => 'API y dispositivos', 'breadcrumbs' => [['Configuración', '/app/settings'], ['API y dispositivos', null]]]);
$abilities = App\Domain\Access\ApiTokenService::ABILITIES;
?>
<div class="page-header"><div><h1 class="page-title">API y dispositivos</h1>
  <p class="page-subtitle">Llaves para torniquetes, lectores y otros sistemas. <a class="link" href="<?= e(url('/api/docs')) ?>" target="_blank" rel="noopener">Ver documentación de la API</a></p></div></div>

<?php if ($new_token): ?>
<div class="alert alert-success mb-6">
  <p class="font-medium">Copia esta llave ahora. Por seguridad no se vuelve a mostrar.</p>
  <label class="sr-only" for="new-token">Llave nueva</label>
  <input id="new-token" class="input mt-2 font-mono text-xs" readonly value="<?= e($new_token) ?>">
  <p class="mt-2 text-xs">Configúrala en el dispositivo como encabezado <code>Authorization: Bearer …</code></p>
</div>
<?php endif ?>

<div class="grid gap-6 lg:grid-cols-3">
  <section class="card">
    <h2 class="card-title">Nueva llave</h2>
    <form method="post" action="<?= e(url('/app/settings/api')) ?>" class="mt-3 space-y-4"><?= csrf_field() ?>
      <?= ui_field('name', 'Nombre del dispositivo', '', ['required' => true, 'maxlength' => 100, 'placeholder' => 'Ej. Torniquete entrada principal']) ?>
      <?= ui_select('branch_id', 'Sucursal', array_column($branches, 'name', 'id'), tenant()->branchId(), ['required' => true]) ?>
      <?= ui_checks('abilities', 'Permisos', $abilities, ['access.validate']) ?>
      <button class="btn btn-primary" type="submit">Crear llave</button>
    </form>
  </section>
  <section class="card p-0 lg:col-span-2">
    <h2 class="card-title px-5 pt-5">Llaves</h2>
    <div class="table-wrap"><table class="table text-sm">
      <thead><tr><th>Dispositivo</th><th>Sucursal</th><th>Permisos</th><th>Último uso</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($tokens as $t): ?>
        <tr class="<?= $t['revoked_at'] ? 'opacity-60' : '' ?>"><td class="font-medium"><?= e($t['name']) ?><p class="text-xs text-slate-500">Creada <?= e(local_dt($t['created_at'])) ?></p></td>
          <td><?= e($t['branch_name']) ?></td>
          <td class="text-xs"><?= e(implode(', ', array_map(fn ($a) => $abilities[$a] ?? $a, json_decode((string) $t['abilities'], true) ?: []))) ?></td>
          <td><?= e(local_dt($t['last_used_at'])) ?></td>
          <td class="text-right"><?php if ($t['revoked_at']): ?><?= ui_badge('Revocada', 'gray') ?><?php else: ?>
            <?= ui_post_button("/app/settings/api/{$t['id']}/revoke", 'Revocar', 'El dispositivo dejará de funcionar de inmediato. ¿Revocar la llave?', 'btn btn-danger-soft btn-sm') ?><?php endif ?></td></tr>
      <?php endforeach ?>
      <?php if (!$tokens): ?><tr><td colspan="5" class="py-6 text-center text-slate-500">Aún no hay llaves.</td></tr><?php endif ?>
      </tbody></table></div>
  </section>
</div>
