# GYM CONTROL — Documento de arquitectura técnica

Versión 0.2 · Fase 1 · Diciembre 2026

## 1. Contexto y restricción principal

GYM CONTROL se desplegará en un **hosting compartido Linux de Neubox (cPanel)**. Ese entorno determina la arquitectura:

| Capacidad | Hosting compartido Neubox | Consecuencia |
|---|---|---|
| Lenguaje | PHP (selector MultiPHP de cPanel) | Backend en PHP 8.2+ sin dependencias externas |
| Base de datos | MySQL/MariaDB ilimitadas | MySQL 8 / MariaDB 10.6+ en lugar de PostgreSQL |
| Procesos permanentes | No (sin Node, sin Redis, sin workers) | Colas y tareas programadas vía cron de cPanel |
| Docker | No | Despliegue por Git/FTP de un paquete ya construido |
| Memoria | ~1 GB por cuenta, límite de procesos | Aplicación monolítica ligera, sin SSR de Node |
| Cron | Sí, desde cPanel | `schedule:run` cada minuto |
| SSL | Let's Encrypt incluido | HTTPS obligatorio |

> Requisito a confirmar en el cPanel de Neubox: versión de PHP ≥ 8.2 con extensiones `pdo_mysql`, `mbstring`, `openssl`, `intl`, `gd`, `zip`, `bcmath`, `fileinfo`. Si la cuenta no ofrece PHP 8.2, hay que pedirlo a soporte o subir a un plan superior.

## 2. Diferencias con el prompt maestro

El prompt maestro permite adaptar el stack si el entorno lo impone, siempre que se mantengan los principios. Estas son las sustituciones:

> **Actualización (ADR 008):** el entorno de construcción no tiene acceso a Packagist (Composer), así que se descartó Laravel y se construyó un **núcleo PHP 8 propio, sin dependencias externas**. Ventaja adicional en Neubox: se sube por FTP, sin Composer ni Node en el servidor. El núcleo es pequeño (≈1,200 líneas en `src/Core`) y replica las piezas que daría un framework: enrutador con middleware, validación, sesiones en base de datos, CSRF, cifrado, migraciones, cola y scheduler.

| Prompt maestro | GYM CONTROL en Neubox | Principio que se conserva |
|---|---|---|
| Next.js + React + TypeScript | Plantillas PHP + Alpine.js + Tailwind 4 (compilado antes de subir) | Interfaz SaaS moderna y responsive; PWA para socios en Fase 4 |
| shadcn/ui | Componentes propios (`src/Support/ui.php`, `resources/css/app.css`) | Consistencia de componentes |
| NestJS | Núcleo PHP 8.2 modular por dominios (`src/Domain/*`) | Arquitectura modular, servicios, middleware, validación en servidor |
| API REST + Swagger | API `/api/v1` con tokens + especificación OpenAPI 3 en el repositorio (desde Fase 3) | API documentada para portal, escáner QR e integraciones |
| PostgreSQL + RLS | MySQL 8 / MariaDB + aislamiento en 3 capas (ver §5) | Ninguna empresa puede ver datos de otra |
| Prisma | PDO con consultas parametrizadas + `TenantDb` + migraciones SQL versionadas | Esquema versionado, migraciones reproducibles |
| Redis + BullMQ | Cola en tabla `jobs` + `bin/console schedule:run` desde el cron de cPanel | Procesos programados con reintentos exponenciales |
| Almacenamiento S3 | Disco privado `storage/app/private`, servido solo por rutas autenticadas | Archivos privados, nunca servidos directo |
| Recharts | Chart.js | Gráficas del dashboard |
| PDF / Excel | Exportación CSV compatible con Excel (Fase 1); PDF de recibos en Fase 2 | Reportes exportables |
| Docker | Carpeta lista para subir por FTP/Git; `npm run build` solo en desarrollo | Despliegue reproducible |

**Cuándo migrar a VPS:** al superar ~30–50 gimnasios activos, o cuando se necesite WhatsApp con alto volumen o marcador en vivo de competencias con WebSockets. La arquitectura monolítica modular permite mover el mismo código a un VPS de Neubox sin reescribir.

## 3. Estilo arquitectónico

**Monolito modular** (sin microservicios). Cada módulo de negocio vive en su propio espacio:

```
public/            index.php (controlador frontal), .htaccess, assets compilados
src/
  Core/            App, Router, Request/Response, Database, Session, Validator, Crypto, Totp,
                   RateLimiter, Mailer, Queue, Migrator, View
  Domain/
    Tenancy/       TenantContext, TenantDb, OrganizationService, StaffService (sucursales, usuarios, roles)
    Identity/      Auth, Gate (RBAC), AccountService (contraseña, MFA, sesiones, recuperación)
    Saas/          PlanLimits, SubscriptionService, SupportService, SaasMetrics
    Audit/         AuditLogger (hash encadenado)
  Http/
    Controllers/   AuthController, AccountController, Gym/*, Saas/*  (Portal/* en Fase 4)
    Middleware/    VerifyCsrf, Authenticate, EnsureMfa, ResolveTenant, SuperAdmin, Authorize
  Console/         Seeder
config/            app.php, permissions.php (catálogo y plantillas de roles), saas.php (características de planes)
database/          migrations/*.sql, demo.php
views/             plantillas por área (auth, account, gym, saas, audit)
bin/console        comandos (migrate, seed, schedule:run, audit:verify…)
tests/             pruebas automatizadas
```

Reglas:
- Los controladores solo validan entrada (Form Requests), autorizan (Policies) y delegan a **servicios de dominio**.
- Toda operación que toca más de una tabla se ejecuta en `DB::transaction()`.
- Las reglas de negocio viven en servicios, no en vistas ni en controladores.
- Cada módulo registra sus permisos en un catálogo central (`config/permissions.php`).

## 4. Diagrama de módulos

```mermaid
flowchart TB
  subgraph Interfaces
    SA[Panel SaaS<br/>/saas]
    GY[Panel del gimnasio<br/>/app]
    PO[Portal del socio PWA<br/>/portal · Fase 4]
    API[API REST /api/v1<br/>Fase 3]
  end

  subgraph Núcleo[Núcleo · Fase 1]
    ID[Identity<br/>usuarios · roles · permisos · MFA · sesiones]
    TN[Tenancy<br/>empresas · sucursales · contexto]
    SS[Saas<br/>planes · suscripciones · límites · tickets]
    AU[Audit<br/>bitácora inmutable]
  end

  subgraph Operación
    ME[Socios · F2]
    MB[Membresías · F2]
    BI[Cobranza y pagos · F2]
    CA[Caja y finanzas · F2]
    AC[Acceso QR y recepción · F3]
    DB[Dashboard · F3]
    CL[Clases y reservaciones · F4]
    POS[POS e inventario · F5]
    LO[Fidelización · F5]
    RE[Recuperación · F5]
    WA[WhatsApp · F5]
    CO[Competencias CrossFit · F6]
    RP[Reportes · transversal]
  end

  SA --> SS & TN & ID & AU
  GY --> ID & TN & ME & MB & BI & CA & AC & CL & POS & RP
  PO --> ME & MB & BI & AC & CL & LO
  API --> AC & CL & ME

  ME --> TN
  MB --> ME
  BI --> MB & CA
  AC --> MB
  CL --> MB
  POS --> CA & BI
  LO --> BI & AC
  RE --> AC & BI
  WA --> BI & CL
  SS -. límites .-> ME & TN & ID
  ID & TN & BI & CA & AC & POS -. eventos .-> AU
```

## 5. Multiempresa (multi-tenant)

**Modelo:** una sola base de datos, tablas compartidas, columna `organization_id` en toda entidad operativa.

Como MySQL no tiene Row Level Security, el aislamiento se garantiza en tres capas:

1. **Contexto de servidor.** El middleware `ResolveTenant` toma la organización **del usuario autenticado** (nunca de parámetros, cabeceras ni formularios) y la fija en el servicio `TenantContext`. Si la organización está suspendida o sin suscripción vigente, se bloquea el acceso operativo.
2. **Capa de acceso obligatoria.** Todo acceso a tablas de empresa pasa por `TenantDb`, que exige el filtro `:org` en cada consulta, lo llena desde el contexto (y rechaza que el código lo sobrescriba), asigna `organization_id` al insertar y lo agrega al `WHERE` al actualizar o borrar. Sin contexto de empresa, la consulta **falla** (nunca regresa todo). Un registro de otra empresa no existe para el usuario: responde 404.
3. **Integridad en la base de datos.** Las tablas hijas usan llaves foráneas compuestas `(organization_id, branch_id) → branches(organization_id, id)`, de modo que la base rechaza que una sucursal, rol o usuario se asocie con otra empresa aunque el código fallara.

El superadministrador opera en `/saas` con su propio middleware; solo ahí se permite desactivar el alcance, de forma explícita (`withoutGlobalScope`), y cada acceso queda auditado.

Pruebas automáticas obligatorias: lectura cruzada, edición cruzada, asignación cruzada de sucursal/rol y manipulación del `organization_id` en formularios.

## 6. Identidad, autenticación y permisos

- **Contraseñas:** bcrypt (cost 12) o Argon2id si el servidor lo soporta; mínimo 10 caracteres, verificación contra contraseñas comprometidas en Fase 2 (opcional, requiere red).
- **Fuerza bruta:** límite de 5 intentos por minuto por correo+IP, y bloqueo temporal de la cuenta (15 min) tras 10 fallos consecutivos. Todos los intentos quedan registrados.
- **MFA:** TOTP (RFC 6238, apps como Google Authenticator o Authy) con 8 códigos de recuperación de un solo uso guardados con hash. Obligatorio para superadministrador, propietario y gerente; configurable para otros roles.
- **Sesiones:** guardadas en base de datos; el usuario ve sus dispositivos activos y puede cerrarlos; un administrador puede revocar todas las sesiones de un usuario; el cambio de contraseña cierra las demás sesiones.
- **Recuperación de contraseña:** token de un solo uso con hash, vigencia de 60 minutos, respuesta idéntica exista o no el correo.
- **RBAC:** permisos con forma `modulo.accion` (ej. `branches.create`). Roles por empresa, creados a partir de plantillas del sistema y editables. Un usuario puede tener varios roles y varias sucursales. El rol Propietario tiene todos los permisos y no se puede editar ni dejar sin titular.
- **Validación en servidor:** cada ruta declara su permiso con el middleware `can:` y cada modelo tiene su Policy. La interfaz oculta botones sin permiso, pero eso es solo comodidad: la autorización real es en servidor.

Roles plantilla: Propietario, Gerente, Administrador de sucursal, Recepcionista, Cajero, Instructor, Contador, Juez. El **Superadministrador** no pertenece a ninguna empresa. El **Socio** se autentica en el portal con su propia tabla de cuentas (Fase 4), separada del personal.

## 7. Planes SaaS y límites

Nada está codificado: los planes y sus características viven en `saas_plans` y `saas_plan_features`. Cada característica tiene una clave (`max_members`, `max_branches`, `max_users`, `module.pos`, …) y un valor (número o sí/no). Una empresa puede tener **excepciones** propias (`organization_feature_overrides`) para el plan Corporativo.

El servicio `PlanLimits` calcula el límite efectivo (excepción > plan) y lo verifica **dentro de la misma transacción** que crea el registro, con bloqueo de fila sobre la organización, para que dos altas simultáneas no superen el límite.

La **suscripción SaaS** (`saas_subscriptions`) es totalmente independiente de las membresías de socios. Cada cambio (alta, renovación, cambio de plan, suspensión, reactivación) se guarda en `saas_subscription_events`; los periodos anteriores nunca se sobrescriben.

## 8. Auditoría

Tabla `audit_logs`, solo inserción:
- Guarda usuario, empresa, sucursal, fecha/hora UTC, acción, entidad, identificador, valores anteriores y nuevos, IP, agente y origen (`web`, `api`, `cron`, `saas`).
- Cada registro incluye un **hash encadenado** con el anterior: cualquier alteración posterior rompe la cadena y el comando `audit:verify` la detecta.
- El modelo bloquea `update` y `delete`; además, la migración intenta crear *triggers* de MySQL que rechazan `UPDATE`/`DELETE`. Si el hosting no permite triggers, queda documentado y se conserva la protección por aplicación + hash.

## 9. Tareas programadas y colas

Un solo cron en cPanel:

```
* * * * * cd ~/gymcontrol && php artisan schedule:run >> /dev/null 2>&1
```

El scheduler ejecuta `queue:work --stop-when-empty --max-time=50` cada minuto (cola en base de datos, con reintentos y tabla `failed_jobs`) y las tareas diarias: vencimiento de suscripciones, limpieza de sesiones y tokens, verificación de auditoría y, en fases siguientes, recordatorios.

## 10. Seguridad (resumen)

| Amenaza | Control |
|---|---|
| Acceso entre empresas | 3 capas de §5 + pruebas |
| CSRF | Token CSRF por sesión, verificado en todo POST (respuesta 419 si falta) |
| XSS | Escape automático de Blade; CSP básica |
| Inyección SQL | Consultas parametrizadas del ORM; sin SQL crudo con datos del usuario |
| Fuerza bruta | Rate limiting + bloqueo + MFA |
| Robo de sesión | Cookies `Secure`, `HttpOnly`, `SameSite=Lax`; regeneración al iniciar sesión; CSP sin scripts en línea |
| Archivos maliciosos | Validación de tipo MIME real y tamaño; almacenamiento fuera de `public/` |
| Escalamiento de privilegios | Permisos validados en servidor; un usuario no puede darse permisos que no tiene |
| Alteración financiera | Sin borrado de operaciones confirmadas; reversos autorizados; auditoría encadenada (Fase 2) |
| Pérdida de datos | Respaldo diario (cPanel + `mysqldump` comprimido vía cron), retención 30 días, copia fuera del servidor |

## 11. Convenciones

- Zona horaria: se guarda en UTC; se muestra en la zona de la empresa (por defecto `America/Mexico_City`).
- Moneda: `DECIMAL(12,2)`, moneda por empresa (MXN por defecto). Nunca `float`.
- Idioma de la interfaz: español de México.
- Fechas de negocio (vigencias) como `DATE`; eventos como `TIMESTAMP` UTC.
- Borrado: `soft delete` solo en catálogos; las operaciones financieras nunca se borran.

## 12. Decisiones registradas (ADR)

| # | Decisión | Motivo |
|---|---|---|
| 001 | PHP + MySQL en lugar de NestJS + PostgreSQL | El hosting compartido de Neubox no ejecuta Node ni ofrece PostgreSQL de forma garantizada |
| 002 | Monolito modular | Lo pide el prompt y es lo único viable en hosting compartido |
| 003 | Base compartida con `organization_id` | Una sola base por cuenta de hosting; aislamiento en 3 capas |
| 004 | Email de usuario del personal único en todo el sistema | Inicio de sesión sin selector de empresa |
| 005 | Socios con autenticación separada (Fase 4) | Evita mezclar permisos administrativos con el portal |
| 006 | Auditoría con hash encadenado | Compensa la ausencia de RLS y de privilegios de superusuario en MySQL compartido |
| 007 | Frontend sin compilación en el servidor | No hay Node en Neubox; el CSS se compila antes de subir |
| 008 | Núcleo PHP propio sin Composer | Packagist bloqueado en el entorno de construcción; despliegue más simple en hosting compartido |
| 009 | CSV en lugar de .xlsx en Fase 1 | Sin dependencias; Excel abre el CSV con acentos (BOM UTF-8) y se neutraliza la inyección de fórmulas |
| 010 | Límites del plan verificados con bloqueo de fila | Dos altas simultáneas no pueden rebasar el límite (probado con procesos concurrentes) |
