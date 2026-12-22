<?php App\Core\View::extend('layouts/app', ['title' => 'Importar productos', 'breadcrumbs' => [['Productos', '/app/products'], ['Importar', null]]]); ?>
<div class="page-header"><h1 class="page-title">Importar productos desde Excel</h1></div>
<?php $catKinds = array_filter(App\Domain\Catalogs\CatalogImportService::KINDS, fn ($k) => can($k['perm'])); ?>
<nav class="mb-4 flex flex-wrap gap-2" aria-label="Catálogo a importar">
  <a class="btn btn-primary btn-sm" href="<?= e(url('/app/products/import')) ?>" aria-current="page">Productos</a>
  <?php foreach ($catKinds as $k => $c): ?><a class="btn btn-secondary btn-sm" href="<?= e(url('/app/catalogs/import?kind=' . $k)) ?>"><?= e($c['title']) ?></a><?php endforeach ?>
</nav>
<div class="grid gap-6 lg:grid-cols-2">
  <section class="card space-y-3 text-sm">
    <h2 class="card-title">Cómo preparar el archivo</h2>
    <ol class="list-decimal space-y-1 pl-5">
      <li>Descarga la <a class="link" href="<?= e(url('/app/products/import/template')) ?>">plantilla de Excel</a> y llena una fila por producto. También sirve el archivo que descargas con el botón <b>Excel</b> del listado.</li>
      <li>Columnas: <code class="text-xs"><?= e(implode(', ', App\Domain\Inventory\InventoryService::IMPORT_COLUMNS)) ?></code>. Solo <b>Producto</b> y <b>Precio</b> son obligatorias.</li>
      <li>Sin SKU, el sistema asigna uno (PRD-00001…). La <b>Categoría</b> se crea si no existe.</li>
      <li><b>Controlar inventario</b>: SÍ o NO (vacío = SÍ). Usa NO para servicios como renta de toalla.</li>
      <li><b>Existencia</b> carga la existencia inicial de los productos nuevos en la sucursal activa<?= $branch ? '' : ' (elige una sucursal arriba)' ?>. En productos que ya existen no cambia la existencia: para eso usa Inventario.</li>
    </ol>
    <p class="text-slate-600">Puedes subir el Excel tal cual (.xlsx, primera hoja) o un CSV. Las filas con errores se omiten y te decimos cuáles fueron.</p>
  </section>
  <form method="post" action="<?= e(url('/app/products/import')) ?>" enctype="multipart/form-data" class="card space-y-4" data-loading>
    <?= csrf_field() ?>
    <div><label class="label" for="file">Archivo de Excel o CSV (máx. 5 MB, 5,000 productos)</label>
      <input id="file" type="file" name="file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" required class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-brand-800"></div>
    <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="update" value="1" class="checkbox mt-0.5">
      <span>Actualizar existentes <span class="block text-xs text-slate-500">Si el SKU ya existe, cambia nombre, precio, costo, categoría, código y mínimo con lo del archivo. Sin marcar, esas filas se omiten.</span></span></label>
    <button class="btn btn-primary" type="submit"><?= icon('upload', 'h-4 w-4') ?> Importar</button>
  </form>
</div>
<?php if ($result): ?>
  <section class="card mt-6">
    <h2 class="card-title">Resultado</h2>
    <p class="mt-2 flex flex-wrap gap-2 text-sm"><?= ui_badge($result['created'] . ' nuevos', 'green') ?> <?= ui_badge($result['updated'] . ' actualizados', $result['updated'] ? 'blue' : 'gray') ?>
      <?= ui_badge(count($result['skipped']) . ' omitidos', count($result['skipped']) ? 'yellow' : 'gray') ?>
      <?php if ($result['categories']): ?><?= ui_badge($result['categories'] . ' categorías nuevas', 'gray') ?><?php endif ?></p>
    <?php if ($result['skipped']): ?>
      <div class="table-wrap mt-3"><table class="table text-xs"><thead><tr><th>Fila</th><th>Motivo</th></tr></thead><tbody>
        <?php foreach ($result['skipped'] as $line => $why): ?><tr><td><?= (int) $line ?></td><td><?= e($why) ?></td></tr><?php endforeach ?>
      </tbody></table></div>
    <?php endif ?>
    <p class="mt-3"><a class="link text-sm" href="<?= e(url('/app/products')) ?>">Ver productos</a></p>
  </section>
<?php endif ?>
