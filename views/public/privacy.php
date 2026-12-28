<?php /** @var string $updated */ $mail = 'roca84@gmail.com'; ?>
<!DOCTYPE html>
<html lang="es-MX">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Aviso de privacidad · GYM CONTROL</title>
<link rel="icon" href="<?= e(url('favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('app.css') ?>">
</head>
<body class="bg-slate-50 text-slate-800">
<main class="mx-auto max-w-3xl px-4 py-10">
  <article class="card space-y-4 leading-relaxed">
    <header>
      <p class="text-sm font-semibold uppercase tracking-wide text-brand-700">GYM CONTROL</p>
      <h1 class="text-2xl font-bold text-slate-900">Aviso de privacidad</h1>
      <p class="text-sm text-slate-500">Última actualización: <?= e($updated) ?></p>
    </header>

    <section><h2 class="text-lg font-semibold">1. Quién es responsable</h2>
      <p>GYM CONTROL es una plataforma para administrar gimnasios operada por RC Soluciones Digitales (Roberto Carlos Dominguez Dominguez), en México. Cada gimnasio que usa GYM CONTROL es responsable de los datos de sus socios; RC Soluciones Digitales los trata por cuenta del gimnasio para darle el servicio. Contacto: <a class="text-brand-700 underline" href="mailto:<?= e($mail) ?>"><?= e($mail) ?></a>.</p></section>

    <section><h2 class="text-lg font-semibold">2. Datos que tratamos</h2>
      <ul class="list-disc space-y-1 pl-6">
        <li>De los socios: nombre, teléfono y WhatsApp, correo, fecha de nacimiento, contacto de emergencia, membresías, pagos, asistencias y reservas de clases; y, si el socio los proporciona, datos de salud relevantes para entrenar (por ejemplo, lesiones) y la foto de su identificación al pre-registrarse.</li>
        <li>Del personal del gimnasio: nombre, correo, puesto y registro de actividad en el sistema.</li>
        <li>Datos técnicos: dirección IP, navegador y registros de seguridad.</li>
      </ul></section>

    <section><h2 class="text-lg font-semibold">3. Para qué los usamos</h2>
      <ul class="list-disc space-y-1 pl-6">
        <li>Registrar al socio, controlar su acceso, membresías, pagos y clases.</li>
        <li>Enviarle por WhatsApp avisos sobre su membresía, pagos y clases, solo si dio su consentimiento. Puede dejar de recibirlos en cualquier momento pidiéndolo en recepción o respondiendo al mensaje.</li>
        <li>Cobrar en línea con su liga de pago.</li>
        <li>Mantener la seguridad del sistema y cumplir obligaciones legales.</li>
      </ul>
      <p>No vendemos datos personales ni los usamos para publicidad de terceros.</p></section>

    <section><h2 class="text-lg font-semibold">4. Con quién se comparten</h2>
      <p>Solo con los proveedores necesarios para el servicio: Meta Platforms (WhatsApp Business) para enviar los avisos; Mercado Pago para procesar pagos en línea; y el proveedor de alojamiento del sistema (servidores en México). Cada uno los trata conforme a sus propias políticas y solo para ese fin.</p></section>

    <section><h2 class="text-lg font-semibold">5. Cómo los protegemos y cuánto tiempo</h2>
      <p>Conexión cifrada (HTTPS), contraseñas cifradas, verificación en dos pasos para el personal, permisos por puesto y separación de datos entre gimnasios. Los datos se conservan mientras el socio tenga relación con el gimnasio y el tiempo que exijan las leyes fiscales; después se eliminan.</p></section>

    <section><h2 class="text-lg font-semibold">6. Tus derechos (ARCO) y eliminación de datos</h2>
      <p>Puedes pedir acceder, corregir o cancelar tus datos, oponerte a su uso o retirar tu consentimiento. Pídelo en la recepción de tu gimnasio o escribe a <a class="text-brand-700 underline" href="mailto:<?= e($mail) ?>"><?= e($mail) ?></a> indicando tu nombre, tu gimnasio y lo que solicitas. Responderemos en un máximo de 20 días hábiles.</p></section>

    <section><h2 class="text-lg font-semibold">7. Cambios a este aviso</h2>
      <p>Si cambia, publicaremos la nueva versión en esta misma página con su fecha de actualización.</p></section>
  </article>
</main>
</body>
</html>
