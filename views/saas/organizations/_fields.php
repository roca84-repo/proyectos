<?php $tz = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, 'MX'); ?>
<?= ui_field('name', 'Nombre comercial', $org['name'] ?? '', ['required' => true, 'maxlength' => 150]) ?>
<?= ui_select('business_type', 'Tipo de negocio', app()->config('labels.business_type'), $org['business_type'] ?? 'gym', ['required' => true]) ?>
<?= ui_field('legal_name', 'Razón social', $org['legal_name'] ?? '', ['help' => 'Opcional']) ?>
<?= ui_field('rfc', 'RFC', $org['rfc'] ?? '', ['maxlength' => 13, 'help' => 'Opcional']) ?>
<?= ui_field('email', 'Correo de contacto', $org['email'] ?? '', ['type' => 'email']) ?>
<?= ui_field('phone', 'Teléfono', $org['phone'] ?? '', ['type' => 'tel', 'inputmode' => 'numeric']) ?>
<?= ui_field('street', 'Calle y número', $org['street'] ?? '', ['wrap' => 'sm:col-span-2']) ?>
<?= ui_field('city', 'Ciudad', $org['city'] ?? '') ?>
<?= ui_field('state', 'Estado', $org['state'] ?? '') ?>
<?= ui_field('postal_code', 'Código postal', $org['postal_code'] ?? '', ['inputmode' => 'numeric', 'maxlength' => 5]) ?>
<?= ui_select('timezone', 'Zona horaria', array_combine($tz, $tz), $org['timezone'] ?? 'America/Mexico_City', ['required' => true]) ?>
<?= ui_select('currency', 'Moneda', ['MXN' => 'MXN · Peso mexicano', 'USD' => 'USD · Dólar'], $org['currency'] ?? 'MXN', ['required' => true]) ?>
