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

Total de la fase: 57 pruebas, 355 verificaciones.

## Fase 3 — Terminada

| Funcionalidad | Estado | Pruebas |
|---|---|---|
| Credencial digital del socio (enlace personal, revocable, envío por WhatsApp) | ✅ | `testTamperedForeignAndRevokedCodes` |
| QR dinámico firmado (HMAC), sin datos personales, vence en 45 s, un solo uso | ✅ | `testGreenQrRegistersAttendanceAndCannotBeReused` |
| QR vencido → rojo | ✅ | `testScenario6ExpiredQrIsRed` (escenario 6) |
| Sucursal no incluida en el plan → rojo | ✅ | `testScenario7UnauthorizedBranchIsRed` (escenario 7) |
| QR alterado, de otra empresa o de credencial revocada → rojo | ✅ | `testTamperedForeignAndRevokedCodes` |
| Recepción: lector USB, cámara (BarcodeDetector / jsQR), búsqueda manual, semáforo con foto, plan, vigencia, visitas y saldo | ✅ | `testManualCheckinAndAuthorization`, captura de pantalla |
| Entrada repetida dentro del intervalo configurable: no descuenta otra visita | ✅ | `testGreenQrRegistersAttendanceAndCannotBeReused` |
| Paquetes por visitas: descuento exacto con bloqueo de fila | ✅ | `testVisitsAreConsumedOnlyOnce` |
| Autorización manual con permiso y motivo, auditada | ✅ | `testManualCheckinAndAuthorization` |
| Registro de todos los intentos, inmutable (triggers) | ✅ | `testAccessEventsAreImmutable` |
| Historial de asistencias con filtros y pestaña en el expediente | ✅ | `testPagesRenderAndExcel` |
| Dashboard: asistencias de hoy, rechazos, socios sin asistir 14 días, gráfica de 14 días | ✅ | `testPagesRenderAndExcel` |
| Reportes de asistencias e inactividad | ✅ | `testPagesRenderAndExcel` |
| API v1 con llaves por sucursal y permisos, OpenAPI 3 y Swagger UI en `/api/docs` | ✅ | `ApiTest` |
| Exportación .xlsx nativa (reemplaza CSV en todas las exportaciones) | ✅ | `testPagesRenderAndExcel` |
| Teléfono asociado: el número se escribe una sola vez; después basta con escanear (desvinculable por el socio o recepción) | ✅ | `testPhoneTypedOnceThenScanOnly` |
| Verificación en dos pasos configurable (por empresa y para superadministradores) | ✅ | `testRoleRequiringMfaForcesEnrollment`, `testSuperadminMfaIsConfigurable` |
| Pantalla de registro de entrada por sucursal (logo, fondo, color, textos), QR rotativo que el socio escanea con su celular o teclado de teléfono | ✅ | `KioskTest` |

Escenarios del prompt cubiertos en la fase: 1, 2, 4, 5, 6, 7, 8, 9 y 10.

Total: 73 pruebas, 550 verificaciones.

## Fase 4 — Terminada

| Funcionalidad | Estado | Pruebas |
|---|---|---|
| Actividades, instructores, horarios recurrentes y sesiones individuales | ✅ | `testScheduleGeneratesSessionsIdempotently`, `testClassPagesAndPermissions` |
| Generación automática de clases (3 semanas, idempotente; cambios de horario respetan reservas) | ✅ | `testScheduleGeneratesSessionsIdempotently` |
| Reservas sin sobrecupo (bloqueo de fila + CHECK en base de datos) | ✅ | `testScenario3LastSpotConcurrency` (**escenario 3**, dos procesos reales) |
| Lista de espera con promoción automática al cancelar o ampliar cupo | ✅ | `testBookingWaitlistAndPromotion` |
| Validación de membresía: vigencia, sucursal, horario, saldo, actividades incluidas, sesiones disponibles | ✅ | `testPlanActivitiesAndSessionLimit` |
| Reglas configurables: anticipación, cierre, cancelación tardía, penalizaciones, inasistencias, suspensión, límite de reservas | ✅ | `testNoShowPenaltyAndBlock`, `testPortalBookingRulesAndCsrf` |
| Reserva, asistencia y consumo como eventos separados; consumos inmutables | ✅ | `testAttendanceConsumptionAndRefund` |
| Asistencia automática al registrar la entrada al gimnasio | ✅ | `testCheckinMarksClassAttendance` |
| Portal del socio (PWA instalable): membresía, vencimiento, QR, clases, reservar/cancelar, pagos, recibos PDF, asistencias, datos de contacto | ✅ | `PortalTest` |
| QR de acceso del portal configurable (apagado por defecto) e instalación como app con el logotipo del gimnasio | ✅ | `testPortalEntryAndPages` |
| Reporte de ocupación de clases y clases de hoy en el dashboard | ✅ | `testClassPagesAndPermissions` |

Escenarios del prompt cubiertos: **1 a 10**.

Pendiente para la Fase 5 (sin botones falsos en el portal): recompensas y promociones del socio, avisos por WhatsApp (por ejemplo, al pasar de lista de espera a reservado).

Total: 84 pruebas, 654 verificaciones.

## Fase 5 — Terminada

| Funcionalidad | Estado | Pruebas |
|---|---|---|
| Productos con SKU, código de barras, categoría, costo, precio, existencia y mínimo por sucursal | ✅ | `testCatalogAndInitialStock` |
| Punto de venta con lector de código de barras, ticket térmico, descuento autorizado y cupones | ✅ | `testSaleMovesStockCashAndKardex`, `testDiscountNeedsPermissionAndReason`, `testCouponInPointOfSale` |
| Venta transaccional: partidas, kardex y caja en una sola transacción; reenvío idempotente | ✅ | `testSaleMovesStockCashAndKardex` |
| Sin ventas sin existencia (política configurable) y dos cajas vendiendo la última pieza a la vez | ✅ | `testNoSaleWithoutStockUnlessAllowed`, `testConcurrentLastUnit` (dos procesos reales) |
| Devoluciones parciales y totales (reembolso proporcional al descuento, regreso opcional al inventario) | ✅ | `testPartialAndFullReturn`, `testReturnRequiresPermission` |
| Compras con costo promedio y egreso opcional, entradas, salidas, ajustes autorizados, traspasos e inventario físico | ✅ | `testPurchaseAverageCostAndExpense`, `testTransferBetweenBranches`, `testPhysicalCount`, `testAdjustmentNeedsAuthorize` |
| Kardex, ventas y devoluciones inmutables (triggers) | ✅ | `testKardexAndSalesImmutable` |
| WhatsApp Business Platform (API oficial): credenciales cifradas por empresa, plantillas, consentimiento y preferencias | ✅ | `testCredentialsAreEncryptedAndVerified`, `testConsentRequired` |
| Registro de mensajes con estado, errores, reintentos con espera creciente y estados de entrega por webhook firmado | ✅ | `testDispatchRetriesAndDeliveryStatuses` |
| Recordatorios de vencimiento con liga de pago; cancelados automáticamente al pagar | ✅ | `testReminderWithPayLinkCancelledWhenPaid` |
| Liga de pago con opciones de plan y Mercado Pago (Checkout Pro): renovación automática, sin duplicados, importe verificado | ✅ | `testPayLinkCheckoutAndWebhook`, `testAmountMismatchGoesToReview` |
| Fidelización: puntos por pago, visita, renovación, referido, cumpleaños y antigüedad; recompensas y cupones sin duplicados | ✅ | `testPointsAreAwardedOnceAndReversed`, `testRedeemRewards`, `testReferralBirthdayAndSeniority` |
| Recuperación: clasificación por riesgo, tareas, contactos (fecha, responsable, medio, resultado, próxima acción) y efectividad | ✅ | `testRecoveryWorkflow` |

Corrección de fondo: los folios se generan con un incremento atómico (antes, dos cobros simultáneos podían bloquearse mutuamente).

Total: 113 pruebas, 862 verificaciones.

## Despliegue

| Ambiente | URL | Estado |
|---|---|---|
| Producción (Neubox, cuenta proaquat) | https://gym.rcsolucionesdigitales.com.mx | Instalado 18/12/2026: subdominio con raíz en `public/`, base `proaquat_gymcontrol`, cron cada 5 min |

Notas del hosting: PHP 8.2.36; la Terminal web de cPanel no conecta (WebSocket), la instalación se hizo con cron; los cron se ejecutan cada 5 minutos como mínimo; `php` en cron es CGI (usar `/usr/local/bin/php`).

## Pendiente

| Elemento | Fase |
|---|---|
| Prorrateo al cambiar de plan (hoy se cobra el plan nuevo completo, con descuento opcional) | 4 |
| Integración física con torniquetes (la API ya está lista; depende del modelo del cliente) | Por cliente |
| Activar WhatsApp y Mercado Pago con las cuentas de cada gimnasio (cuenta de WhatsApp Business verificada en Meta, plantillas aprobadas y credenciales de producción de Mercado Pago) | Por cliente |
| Cupones en la venta de membresías (hoy aplican en el punto de venta) | 6 |
| Competencias CrossFit, analítica avanzada | 6 |
| Manual del socio | 4 (cuando exista el portal) |

## Errores conocidos / limitaciones

| # | Descripción | Impacto | Plan |
|---|---|---|---|
| 1 | Si el hosting no concede el privilegio TRIGGER, la inmutabilidad de la bitácora queda solo en la aplicación + hash encadenado (el migrador avisa). | Bajo: la alteración se sigue detectando con `audit:verify`. | Verificar en Neubox al instalar. |
| 2 | El envío de correo de recuperación es síncrono; si el SMTP falla, el usuario ve el mensaje genérico y el error queda en `storage/logs`. | Bajo | Mover a la cola en Fase 2 con reintentos. |
| 3 | La importación de socios sigue siendo CSV (las exportaciones ya son .xlsx). | Bajo: Excel guarda en CSV. | Leer .xlsx en Fase 4. |
| 6 | El reporte «cobrado vs. devengado» no incluye paquetes de visitas sin fecha de caducidad (no tienen periodo para prorratear). | Bajo | Devengar por uso con las asistencias (Fase 4). |
| 7 | El cambio de plan no prorratea el saldo no usado del plan anterior. | Medio | Aplicar descuento manual autorizado; prorrateo automático en Fase 4. |
| 5 | `key:generate` no detectaba una `APP_KEY` vacía en archivos con saltos de línea de Windows (CRLF). | Corregido. | — |
| 4 | La interfaz se probó en Chrome de escritorio y móvil (390 px); falta probar Safari iOS. | Bajo | Antes del portal del socio. |
| 8 | La cámara del navegador solo funciona con HTTPS (en producción sí lo hay). En navegadores sin `BarcodeDetector` (Firefox, Safari antiguo) se usa jsQR, más lento. | Bajo | Recomendar un lector USB en recepción. |
| 9 | El horario permitido del plan se evalúa con la zona horaria de la empresa; una sucursal en otra zona usaría la de la empresa. | Bajo | Zona horaria por sucursal si un cliente la necesita. |
