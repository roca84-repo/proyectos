<?php
$cfg = $kinds[$kind];
$back = $kind === 'product_categories' ? ['Productos', '/app/products'] : ['Egresos', '/app/expenses'];
App\Core\View::extend('layouts/app', ['title' => 'Importar ' . mb_strtolower($cfg['title']), 'breadcrumbs' => [$back, ['Importar ' . mb_strtolower($cfg['title']), null]]]);
$isSup = $kind === 'suppliers';
?>
<div class="page-header"><h1 class="page-title">Importar desde Excel</h1></div>
<nav class="mb-4 flex flex-wrap gap-2" aria-label="Catálogo a importar">
  <?php if (can('inventory.create')): ?><a class="btn btn-secondary btn-sm" href="<?= e(url('/app/products/import')) ?>">Productos</a><?php endif ?>
  <?php foreach ($kinds as $k => $c): ?>
    <a class="btn btn-sm <?= $k === $kind ? 'btn-primary' : 'btn-secondary' ?>" href="<?= e(url('/app/catalogs/import?kind=' . $k)) ?>" <?= $k === $kind ? 'aria-current="page"' : '' ?>><?= e($c['title']) ?></a>
  <?php endforeach ?>
</nav>
<div class="grid gap-6 lg:grid-cols-2">
  <section class="card space-y-3 text-sm">
    <h2 class="card-title"><?= e($cfg['title']) ?>: cómo preparar el archivo</h2>
    <ol class="list-decimal space-y-1 pl-5">
      <li>Descarga la <a class="link" href="<?= e(url('/app/catalogs/import/template?kind=' . $kind)) ?>">plantilla de Excel</a> y llena una fila por <?= $isSup ? 'proveedor' : 'categoría' ?>.</li>
      <li>Columnas: <code class="text-xs"><?= e(implode(', ', $cfg['columns'])) ?></code>.<?= $isSup ? ' Solo <b>Proveedor</b> es obligatoria.' : '' ?></li>
      <?php if ($isSup): ?>
        <li><b>RFC</b>: 12 o 13 caracteres (persona moral o física). <b>Teléfono</b>: 10 dígitos; se aceptan espacios, guiones y el prefijo 52.</li>
      <?php endif ?>
      <li>Los nombres que ya existen no se duplican (no importan mayúsculas ni espacios de más).</li>
    </ol>
    <p class="text-slate-600">Puedes subir el Excel tal cual (.xlsx, primera hoja) o un CSV. Las filas con errores se omiten y te decimos cuáles fueron.</p>
  </section>
  <form method="post" action="<?= e(url('/app/catalogs/import?kind=' . $kind)) ?>" enctype="multipart/form-data" class="card space-y-4" data-loading>
    <?= csrf_field() ?>
    <div><label class="label" for="file">Archivo de Excel o CSV (máx. 5 MB, <?= number_format(App\Domain\Catalogs\CatalogImportService::MAX_ROWS) ?> filas)</label>
      <input id="file" type="file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-brand-800"></div>
    <?php if ($isSup): ?>
      <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="update" value="1" class="checkbox mt-0.5">
        <span>Actualizar existentes <span class="block text-xs text-slate-500">Si el proveedor ya existe, cambia su RFC y teléfono con lo del archivo (las celdas vacías no borran nada).</span></span></label>
    <?php endif ?>
    <button class="btn btn-primary" type="submit"><?= icon('upload', 'h-4 w-4') ?> Importar <?= e(mb_strtolower($cfg['title'])) ?></button>
  </form>
</div>
<?php if ($result): ?>
  <section class="card mt-6">
    <h2 class="card-title">Resultado</h2>
    <p class="mt-2 flex flex-wrap gap-2 text-sm"><?= ui_badge($result['created'] . ' nuevos', 'green') ?>
      <?php if ($isSup): ?><?= ui_badge($result['updated'] . ' actualizados', $result['updated'] ? 'blue' : 'gray') ?><?php endif ?>
      <?= ui_badge($result['existing'] . ' ya existían', 'gray') ?>
      <?= ui_badge(count($result['skipped']) . ' omitidos', count($result['skipped']) ? 'yellow' : 'gray') ?></p>
    <?php if ($result['skipped']): ?>
      <div class="table-wrap mt-3"><table class="table text-xs"><thead><tr><th>Fila</th><th>Motivo</th></tr></thead><tbody>
        <?php foreach ($result['skipped'] as $line => $why): ?><tr><td><?= (int) $line ?></td><td><?= e($why) ?></td></tr><?php endforeach ?>
      </tbody></table></div>
    <?php endif ?>
    <p class="mt-3"><a class="link text-sm" href="<?= e(url($back[1])) ?>">Ir a <?= e(mb_strtolower($back[0])) ?></a></p>
  </section>
<?php endif ?>
