# GYM CONTROL — Plan de implementación

Cada fase termina con: migraciones ejecutadas en limpio, relaciones verificadas, pruebas en verde, permisos y aislamiento verificados, documentación de módulos y actualización de `docs/04-avance.md`.

## Fase 1 — Núcleo ✅ (entregada 18/12/2026)

| Entregable | Criterio de aceptación |
|---|---|
| Repositorio modular PHP 8.2 | `migrate`, `seed` y `php tests/run.php` corren en limpio |
| Esquema de base de datos | Tablas del diccionario con FKs compuestas por empresa |
| Autenticación | Login, logout, bloqueo por intentos, recuperación de contraseña |
| MFA TOTP | Activación con QR, verificación, códigos de recuperación; obligatorio para superadmin/propietario/gerente |
| Sesiones revocables | Listado de dispositivos, cerrar uno o todos |
| RBAC | Catálogo de permisos, roles plantilla por empresa, edición de roles, varios roles y sucursales por usuario |
| Multiempresa | Contexto desde sesión, alcance global, 404 entre empresas, pruebas de aislamiento |
| Sucursales | CRUD con horarios y responsable, respetando el límite del plan |
| Usuarios del gimnasio | Alta, edición, desactivación, roles y sucursales, límite del plan |
| Panel SaaS | Dashboard (empresas, MRR/ARR, vencimientos, planes), empresas, planes configurables, suscripciones con historial, tickets |
| Auditoría | Bitácora encadenada, consulta en SaaS y en gimnasio, comando `audit:verify` |
| Cron | Expiración de suscripciones y limpieza diaria |

Escenarios del prompt cubiertos en Fase 1: **1** (dos empresas), **2** (recepcionista vs. funciones administrativas), **9** (límite del plan SaaS).

## Fase 2 — Socios, membresías, cobranza y caja ✅ (entregada 19/12/2026)
Socios (expediente, fotos, documentos, duplicados, importación/exportación Excel), planes de membresía, ventas/renovaciones/congelamientos con periodos históricos, cuentas por cobrar, pagos parciales y anticipos, idempotencia, reversos autorizados, recibo PDF ("no constituye CFDI"), cajas con apertura/arqueo/cierre inmutable, egresos.
Escenarios: 4, 5, 8, 10.

## Fase 3 — Acceso QR, recepción, asistencias y dashboard ✅ (entregada 19/12/2026)
QR dinámico firmado de corta vigencia y un solo uso, pantalla de recepción con semáforo, registro de todos los intentos, historial de asistencias, dashboard con Chart.js, API `/api/v1` con OpenAPI, exportación .xlsx nativa.
Escenarios: 6, 7.

## Fase 4 — Clases, reservaciones y portal del socio ✅ (entregada 19/12/2026)
Actividades, horarios recurrentes, sesiones, cupos con bloqueo transaccional, lista de espera, reglas de cancelación y penalización, PWA del socio.
Escenario: 3.

## Fase 5 — WhatsApp, POS, inventario, fidelización, recuperación ✅ (entregada 21/12/2026)
WhatsApp Business Platform (API oficial de Meta) con plantillas, consentimiento y cancelación de recordatorios al pagar; liga de pago con Mercado Pago que renueva la membresía sola; POS transaccional con kardex; puntos, recompensas y cupones sin duplicados; tareas de recuperación con reporte de efectividad.

## Fase 6 — Competencias CrossFit, analítica, optimización
Eventos, categorías, WODs, captura por jueces desde móvil, desempates, marcador (polling; WebSockets si se migra a VPS).

## Riesgos

| Riesgo | Mitigación |
|---|---|
| PHP < 8.2 en la cuenta de Neubox | Verificar en cPanel antes de subir; pedir cambio a soporte |
| Hosting sin SSH | Migraciones con el Terminal de cPanel o importando el SQL desde phpMyAdmin |
| Cron limitado a 15 min | Tareas idempotentes que toleran menor frecuencia |
| Crecimiento de clientes | Migrar el mismo código a VPS de Neubox |
| Triggers de MySQL no permitidos | Protección por aplicación + hash encadenado |
