<?php App\Core\View::extend('layouts/app', ['title' => 'Importar socios', 'breadcrumbs' => [['Socios', '/app/members'], ['Importar', null]]]); ?>
<div class="page-header"><h1 class="page-title">Importar socios desde Excel</h1></div>
<div class="grid gap-6 lg:grid-cols-2">
  <section class="card space-y-3 text-sm">
    <h2 class="card-title">Cómo preparar el archivo</h2>
    <ol class="list-decimal space-y-1 pl-5">
      <li>Descarga la <a class="link" href="<?= e(url('/app/members/import/template')) ?>">plantilla</a> y llena una fila por socio.</li>
      <li>Columnas: <code class="text-xs"><?= e(implode(', ', App\Domain\Members\MemberService::IMPORT_COLUMNS)) ?></code>. Solo nombre y apellidos son obligatorios.</li>
      <li>Fechas como <code>15/04/1990</code>. Teléfonos de 10 dígitos.</li>
      <li>En Excel: <b>Archivo → Guardar como → CSV UTF-8</b>.</li>
    </ol>
    <p class="text-slate-600">Las filas con errores o posibles duplicados se omiten y te decimos cuáles fueron. Los socios importados quedan como <b>Prospecto</b> hasta que les vendas una membresía.</p>
  </section>
  <form method="post" action="<?= e(url('/app/members/import')) ?>" enctype="multipart/form-data" class="card space-y-4" data-loading>
    <?= csrf_field() ?>
    <?= ui_select('branch_id', 'Sucursal de los socios', array_column($branches, 'name', 'id'), tenant()->branchId(), ['required' => true]) ?>
    <div><label class="label" for="csv">Archivo CSV (máx. 5 MB, 5,000 filas)</label>
      <input id="csv" type="file" name="file" accept=".csv,text/csv" required class="block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-brand-800"></div>
    <button class="btn btn-primary" type="submit">Importar</button>
  </form>
</div>
<?php if ($result): ?>
  <section class="card mt-6">
    <h2 class="card-title">Resultado</h2>
    <p class="mt-2 text-sm"><?= ui_badge($result['created'] . ' importados', 'green') ?> <?= ui_badge(count($result['skipped']) . ' omitidos', count($result['skipped']) ? 'yellow' : 'gray') ?></p>
    <?php if ($result['skipped']): ?>
      <div class="table-wrap mt-3"><table class="table text-xs"><thead><tr><th>Fila</th><th>Motivo</th></tr></thead><tbody>
        <?php foreach ($result['skipped'] as $line => $why): ?><tr><td><?= (int) $line ?></td><td><?= e($why) ?></td></tr><?php endforeach ?>
      </tbody></table></div>
    <?php endif ?>
  </section>
<?php endif ?>
