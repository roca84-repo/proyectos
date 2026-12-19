<!DOCTYPE html>
<html lang="es-MX">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>API v1 · <?= e(app()->config('name')) ?></title>
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('vendor/swagger-ui.css') ?>">
<script defer src="<?= asset('vendor/swagger-ui-bundle.js') ?>"></script>
<script defer src="<?= asset('vendor/apidocs.js') ?>"></script>
</head>
<body>
<div id="swagger" data-spec="<?= e(url('/api/v1/openapi')) ?>"></div>
</body>
</html>
