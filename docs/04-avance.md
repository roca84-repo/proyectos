# GYM CONTROL — Registro de avance

Última actualización: 19/12/2026 · Fase 2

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

## Fase 2 — Terminada

| Funcionalidad | Estado | Pruebas |
|---|---|---|
| Expediente de socios: alta, edición, foto, documentos, notas, historial, estados | ✅ | `MembersTest`, `Phase2PagesTest` |
| Detección de duplicados configurable (teléfono, correo, nombre + nacimiento) | ✅ | `testMemberNumbersAndDuplicates` |
| Importación CSV (Excel) con validación por fila y exportación | ✅ | `testImportCsv` |
| Planes de membresía configurables (10 tipos de vigencia, accesos, sesiones, horario, sucursales, congelamiento, renovación) | ✅ | `MembershipTest` |
| Venta, renovación, renovación anticipada, cambio de plan, congelamiento, reactivación, cancelación | ✅ | `testFreezeRenewAndChangePlan` |
| Precios y condiciones congelados al vender; vigencias históricas inmutables | ✅ | `testSellCreatesChargeAndKeepsHistoricalPrice` |
| Estado de membresía, estado de pago y derecho de acceso calculados por separado | ✅ | `testPartialPaymentsAndBalance` |
| Vencimientos automáticos y fin de congelamientos (cron) | ✅ | `testDailyMaintenanceExpiresMemberships` |
| Límite de socios activos del plan SaaS | ✅ | `testMemberLimitOfPlan` |
| Cuentas por cobrar, pagos completos, parciales, anticipos y saldo a favor | ✅ | `testPartialPaymentsAndBalance` (escenario 10) |
| Idempotencia de pagos | ✅ | `testSamePaymentSubmittedTwice` (escenario 4) |
| Reversos autorizados, sin borrar pagos | ✅ | `testConfirmedPaymentOnlyReversedWithAuthorization` (escenario 5) |
| Descuentos solo con permiso, con motivo y auditados | ✅ | `testDiscountRequiresPermission` |
| Recibo PDF interno con leyenda "no constituye CFDI" | ✅ | `testReceiptPdf` |
| Caja: apertura, entradas, retiros, arqueos, cierre con diferencias; métodos separados | ✅ | `testClosedCashSessionIsImmutable` (escenario 8) |
| Egresos con categorías, proveedores, comprobante y salida de caja | ✅ | `testExpensesFromCash` |
| Reportes: ingresos, cobrado vs. devengado, cartera, flujo, egresos, cortes, padrón, vencimientos, renovaciones, utilidad | ✅ | `testPagesAndReportsRender` |
| Dashboard con indicadores y gráficas reales | ✅ | `testPagesAndReportsRender` |
| Métodos de pago configurables | ✅ | `testPagesAndReportsRender` |

Escenarios del prompt cubiertos: **1, 2, 4, 5, 8, 9 y 10**. Pendientes: 3 (Fase 4), 6 y 7 (Fase 3).

Total: 57 pruebas, 355 verificaciones.

## Despliegue

| Ambiente | URL | Estado |
|---|---|---|
| Producción (Neubox, cuenta proaquat) | https://gym.rcsolucionesdigitales.com.mx | Instalado 18/12/2026: subdominio con raíz en `public/`, base `proaquat_gymcontrol`, cron cada 5 min |

Notas del hosting: PHP 8.2.36; la Terminal web de cPanel no conecta (WebSocket), la instalación se hizo con cron; los cron se ejecutan cada 5 minutos como mínimo; `php` en cron es CGI (usar `/usr/local/bin/php`).

## Pendiente

| Elemento | Fase |
|---|---|
| Exportación .xlsx nativa (hoy CSV que abre en Excel) | 3 |
| Prorrateo al cambiar de plan (hoy se cobra el plan nuevo completo, con descuento opcional) | 3 |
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
| 3 | Las exportaciones e importaciones son CSV (no .xlsx). | Bajo: Excel las abre y guarda correctamente. | .xlsx en Fase 3. |
| 6 | El reporte «cobrado vs. devengado» no incluye paquetes de visitas sin fecha de caducidad (no tienen periodo para prorratear). | Bajo | Devengar por uso cuando existan asistencias (Fase 3). |
| 7 | El cambio de plan no prorratea el saldo no usado del plan anterior. | Medio | Aplicar descuento manual autorizado; prorrateo automático en Fase 3. |
| 5 | `key:generate` no detectaba una `APP_KEY` vacía en archivos con saltos de línea de Windows (CRLF). | Corregido. | — |
| 4 | La interfaz se probó en Chrome de escritorio y móvil (390 px); falta probar Safari iOS. | Bajo | Antes del portal del socio. |
