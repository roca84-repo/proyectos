# GYM CONTROL — Registro de avance

Última actualización: 18/12/2026 · Fase 1

## Fase 1 — Terminada

Cada punto tiene persistencia real, validación en servidor, permisos y pruebas automatizadas.

| Funcionalidad | Estado | Pruebas |
|---|---|---|
| Esquema de base de datos (24 tablas, FKs compuestas por empresa, CHECKs) | ✅ | Migración en limpio en cada corrida |
| Inicio de sesión, cierre, regeneración de sesión | ✅ | `AuthTest` |
| Protección contra fuerza bruta (5/min por correo+IP, bloqueo tras 10 fallos) | ✅ | `testBruteForceThrottleAndLockout` |
| Verificación en dos pasos TOTP con QR, códigos de recuperación, sin reutilización de códigos | ✅ | `testMfaChallengeRequiredAndRecoveryCode`, `testTotpRejectsReplay` |
| MFA obligatorio por rol (superadmin, propietario, gerente; configurable) | ✅ | `testRoleRequiringMfaForcesEnrollment` |
| Sesiones revocables (por dispositivo, todas, al cambiar contraseña, al desactivar usuario) | ✅ | `testRevokeSessionFromAccount`, `testPasswordChangeRevokesOtherSessions` |
| Recuperación de contraseña con token de un solo uso | ✅ | `testPasswordResetFlow` |
| CSRF en todo POST | ✅ | `testCsrfRequired` |
| Multiempresa: contexto desde la sesión, `TenantDb`, 404 entre empresas | ✅ | `TenancyTest` (escenario 1) |
| RBAC: 84 permisos módulo×acción, 8 roles plantilla, roles personalizados | ✅ | `PermissionTest` (escenario 2) |
| Anti-escalamiento: no se asignan roles ni permisos que el actor no tiene | ✅ | `testCannotEscalateOwnPrivileges` |
| Sucursales con horario y responsable | ✅ | `PlanLimitTest` |
| Usuarios del personal con varios roles y sucursales, exportación CSV | ✅ | `PagesTest`, `TenancyTest` |
| Selector de sucursal activa | ✅ | — |
| Límites de plan con bloqueo de fila (sin sobrepasar en concurrencia) | ✅ | `testBranchLimitOfBasicPlan`, `testConcurrentCreationRespectsLimit` (escenario 9) |
| Panel SaaS: dashboard (MRR/ARR, vencimientos, distribución, altas/bajas, uso) | ✅ | `testSaasPagesRender` |
| Empresas: alta completa (roles, propietario, sucursal, suscripción), edición, excepciones de límites | ✅ | `testCreateOrganizationFromPanel` |
| Planes configurables (precios, límites, módulos) sin valores fijos en código | ✅ | `testPlanEditValidatesAndAudits` |
| Suscripciones: alta, prueba, renovación, cambio de plan, suspensión, reactivación, cancelación, historial | ✅ | `testRenewalAndPlanChangeKeepHistory` |
| Vencimientos automáticos (tolerancia de 7 días → suspensión) | ✅ | `testExpirationSuspendsAndRestrictsAccess` |
| Precio pactado congelado ante cambios de precio del plan | ✅ | `testRenewalAndPlanChangeKeepHistory` |
| Soporte: tickets/incidencias, prioridad, estado, responsable, notas internas | ✅ | `testSupportTicketsAreIsolated` |
| Auditoría con hash encadenado + triggers que impiden UPDATE/DELETE | ✅ | `AuditTest` |
| Configuración de la empresa y logotipo (validación del tipo real del archivo) | ✅ | `testLogoUploadValidatesRealType` |
| Cron único: cola, vencimientos, limpieza, verificación de bitácora | ✅ | `testExpirationSuspendsAndRestrictsAccess` (servicio) |

Escenarios del prompt cubiertos en esta fase: **1, 2 y 9**. Los escenarios 3–8 y 10 corresponden a fases 2–4.

## Despliegue

| Ambiente | URL | Estado |
|---|---|---|
| Producción (Neubox, cuenta proaquat) | https://gym.rcsolucionesdigitales.com.mx | Instalado 18/12/2026: subdominio con raíz en `public/`, base `proaquat_gymcontrol`, cron cada 5 min |

Notas del hosting: PHP 8.2.36; la Terminal web de cPanel no conecta (WebSocket), la instalación se hizo con cron; los cron se ejecutan cada 5 minutos como mínimo; `php` en cron es CGI (usar `/usr/local/bin/php`).

## Pendiente

| Elemento | Fase |
|---|---|
| Socios, membresías, cobranza, pagos con idempotencia, reversos, caja y egresos | 2 |
| Recibos PDF ("no constituye CFDI") y exportación .xlsx | 2 |
| QR dinámico, recepción con semáforo, asistencias, dashboard operativo | 3 |
| API `/api/v1` + especificación OpenAPI | 3 |
| Clases, reservaciones, lista de espera; portal del socio (PWA) | 4 |
| WhatsApp Business Platform, POS, inventario, fidelización, recuperación | 5 |
| Competencias CrossFit, analítica avanzada | 6 |
| Manual de recepción y manual del socio | 3 y 4 (cuando existan esas pantallas) |

## Errores conocidos / limitaciones

| # | Descripción | Impacto | Plan |
|---|---|---|---|
| 1 | Si el hosting no concede el privilegio TRIGGER, la inmutabilidad de la bitácora queda solo en la aplicación + hash encadenado (el migrador avisa). | Bajo: la alteración se sigue detectando con `audit:verify`. | Verificar en Neubox al instalar. |
| 2 | El envío de correo de recuperación es síncrono; si el SMTP falla, el usuario ve el mensaje genérico y el error queda en `storage/logs`. | Bajo | Mover a la cola en Fase 2 con reintentos. |
| 3 | Las exportaciones son CSV (no .xlsx). | Bajo: Excel las abre correctamente. | .xlsx en Fase 2. |
| 5 | `key:generate` no detectaba una `APP_KEY` vacía en archivos con saltos de línea de Windows (CRLF). | Corregido. | — |
| 4 | La interfaz se probó en Chrome de escritorio y móvil (390 px); falta probar Safari iOS. | Bajo | Antes del portal del socio. |
