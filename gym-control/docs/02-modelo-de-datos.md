# GYM CONTROL — Modelo entidad-relación y diccionario de datos

## 1. Modelo de Fase 1 (implementado)

```mermaid
erDiagram
  organizations ||--o{ branches : tiene
  organizations ||--o{ users : emplea
  organizations ||--o{ roles : define
  organizations ||--o{ saas_subscriptions : contrata
  organizations ||--o{ organization_feature_overrides : excepciones
  organizations ||--o{ support_tickets : abre
  organizations |o--o| saas_subscriptions : "suscripción vigente"
  saas_plans ||--o{ saas_plan_features : incluye
  saas_plans ||--o{ saas_subscriptions : "se contrata como"
  saas_subscriptions ||--o{ saas_subscription_events : historial
  roles }o--o{ permissions : "permission_role"
  users }o--o{ roles : "role_user"
  users }o--o{ branches : "branch_user"
  branches }o--o| users : responsable
  support_tickets ||--o{ support_ticket_messages : conversación
  users ||--o{ audit_logs : genera
  users ||--o{ login_attempts : intentos

  organizations {
    bigint id PK
    string name "nombre comercial"
    string legal_name "razón social, opcional"
    string rfc "opcional"
    string timezone
    char currency
    string status "active|suspended|cancelled"
    bigint current_subscription_id FK
    json settings
  }
  branches {
    bigint id PK
    bigint organization_id FK
    string name
    string status "active|inactive"
    bigint manager_user_id FK
    json opening_hours
    json settings
  }
  users {
    bigint id PK
    bigint organization_id FK "NULL = superadmin"
    string email UK
    string password
    bool is_superadmin
    string status "active|disabled"
    text mfa_secret "cifrado"
    timestamp mfa_enabled_at
    int failed_login_count
    timestamp locked_until
  }
  roles {
    bigint id PK
    bigint organization_id FK
    string key
    string name
    bool is_system
    bool is_locked
  }
  permissions {
    bigint id PK
    string key UK "modulo.accion"
    string module
    string action
  }
  saas_plans {
    bigint id PK
    string key UK
    string name
    decimal price_monthly
    decimal price_yearly
    int trial_days
    bool is_active
  }
  saas_plan_features {
    bigint id PK
    bigint saas_plan_id FK
    string feature_key
    string value
  }
  saas_subscriptions {
    bigint id PK
    bigint organization_id FK
    bigint saas_plan_id FK
    string billing_cycle "monthly|yearly"
    string status "trial|active|past_due|suspended|cancelled|expired"
    decimal price "precio pactado, congelado"
    date starts_on
    date ends_on
    date trial_ends_on
  }
  saas_subscription_events {
    bigint id PK
    bigint saas_subscription_id FK
    string type
    string from_status
    string to_status
    json data
    bigint user_id FK
  }
  support_tickets {
    bigint id PK
    bigint organization_id FK
    string folio UK
    string type "ticket|incidencia"
    string priority "baja|media|alta|critica"
    string status "abierto|en_proceso|esperando_cliente|resuelto|cerrado"
    bigint assigned_to FK
  }
  audit_logs {
    bigint id PK
    bigint organization_id
    bigint branch_id
    bigint user_id
    string action
    string entity_type
    string entity_id
    json old_values
    json new_values
    string origin
    char hash "SHA-256 encadenado"
  }
```

### Integridad entre empresas en la base de datos

`branches`, `users` y `roles` tienen un índice único `(organization_id, id)`. Las tablas que los relacionan referencian **ambas columnas**:

```
branch_user (organization_id, branch_id) → branches (organization_id, id)
branch_user (organization_id, user_id)   → users    (organization_id, id)
role_user   (organization_id, role_id)   → roles    (organization_id, id)
role_user   (organization_id, user_id)   → users    (organization_id, id)
branches    (organization_id, manager_user_id) → users (organization_id, id)
```

Con esto MySQL rechaza, por sí mismo, asignar un usuario de la empresa A a una sucursal o rol de la empresa B. Todas las tablas de fases siguientes seguirán el mismo patrón.

## 2. Diccionario de datos — Fase 1

### organizations — empresas cliente del SaaS
| Campo | Tipo | Nulo | Descripción |
|---|---|---|---|
| id | BIGINT UNSIGNED | No | Identificador |
| name | VARCHAR(150) | No | Nombre comercial |
| legal_name | VARCHAR(200) | Sí | Razón social |
| rfc | VARCHAR(13) | Sí | RFC (12 o 13 caracteres, validado por formato) |
| business_type | VARCHAR(20) | No | `gym`, `studio`, `crossfit` |
| logo_path | VARCHAR(255) | Sí | Ruta en disco privado |
| email, phone | VARCHAR | Sí | Contacto |
| street, city, state, postal_code | VARCHAR | Sí | Dirección |
| country | CHAR(2) | No | `MX` por defecto |
| timezone | VARCHAR(64) | No | `America/Mexico_City` por defecto |
| currency | CHAR(3) | No | `MXN` por defecto |
| status | VARCHAR(20) | No | `active`, `suspended`, `cancelled` |
| current_subscription_id | BIGINT | Sí | Suscripción SaaS vigente |
| settings | JSON | Sí | Configuración general |
| created_at, updated_at | TIMESTAMP | | |

### branches — sucursales
| Campo | Tipo | Nulo | Descripción |
|---|---|---|---|
| id | BIGINT | No | |
| organization_id | BIGINT | No | Empresa dueña |
| name | VARCHAR(120) | No | Único dentro de la empresa |
| street, city, state, postal_code | VARCHAR | Sí | Dirección |
| phone | VARCHAR(20) | Sí | |
| manager_user_id | BIGINT | Sí | Responsable (usuario de la misma empresa) |
| opening_hours | JSON | Sí | `{"mon":[["06:00","22:00"]], ...}` |
| status | VARCHAR(20) | No | `active`, `inactive` |
| settings | JSON | Sí | Configuración operativa |
| deleted_at | TIMESTAMP | Sí | Baja lógica |

### users — personal y superadministradores
| Campo | Tipo | Nulo | Descripción |
|---|---|---|---|
| organization_id | BIGINT | Sí | NULL solo para superadministradores |
| name | VARCHAR(150) | No | |
| email | VARCHAR(190) | No | Único global |
| password | VARCHAR(255) | No | Hash bcrypt |
| is_superadmin | BOOLEAN | No | Acceso al panel SaaS |
| status | VARCHAR(20) | No | `active`, `disabled` |
| mfa_secret | TEXT | Sí | Secreto TOTP cifrado con la llave de la app |
| mfa_recovery_codes | TEXT | Sí | Hashes de códigos de recuperación, cifrados |
| mfa_enabled_at | TIMESTAMP | Sí | |
| failed_login_count | INT | No | Fallos consecutivos |
| locked_until | TIMESTAMP | Sí | Bloqueo temporal |
| last_login_at, last_login_ip | | Sí | |
| password_changed_at | TIMESTAMP | Sí | |

### roles, permissions, permission_role, role_user, branch_user
| Tabla | Campos clave | Notas |
|---|---|---|
| roles | organization_id, key, name, description, is_system, is_locked | `is_locked` = Propietario (no editable) |
| permissions | key (`modulo.accion`), module, action, description | Catálogo global sembrado desde `config/permissions.php` |
| permission_role | role_id, permission_id | |
| role_user | organization_id, role_id, user_id | FKs compuestas |
| branch_user | organization_id, branch_id, user_id | FKs compuestas |

### saas_plans / saas_plan_features / organization_feature_overrides
| Campo | Descripción |
|---|---|
| saas_plans.key | Identificador (`basico`, `profesional`, `empresarial`, `corporativo`) |
| price_monthly, price_yearly | DECIMAL(12,2) en MXN |
| trial_days | Días de prueba |
| is_active / is_public | Contratable / visible |
| saas_plan_features.feature_key | Clave del catálogo `config/saas_features.php` |
| saas_plan_features.value | Número (`-1` = ilimitado) o `1`/`0` |
| organization_feature_overrides | Excepción por empresa, con motivo y autor |

### saas_subscriptions / saas_subscription_events
| Campo | Descripción |
|---|---|
| billing_cycle | `monthly`, `yearly` |
| status | `trial`, `active`, `past_due`, `suspended`, `cancelled`, `expired` |
| price | Precio pactado al contratar; un cambio de precio del plan no lo altera |
| starts_on / ends_on / trial_ends_on | Vigencia |
| previous_subscription_id | Periodo anterior (renovación o cambio de plan) |
| events.type | `created`, `renewed`, `plan_changed`, `suspended`, `reactivated`, `cancelled`, `expired` |

### support_tickets / support_ticket_messages
Folio `TCK-000001`, tipo (ticket/incidencia), prioridad, estado, responsable (superadmin), creador, historial de mensajes con notas internas.

### audit_logs
Solo inserción. `hash = SHA256(prev_hash || datos canónicos)`. Origen: `web`, `api`, `cron`, `saas`, `console`.

### login_attempts
Correo, IP, usuario si existe, éxito, motivo (`bad_password`, `locked`, `disabled`, `mfa_failed`), fecha.

## 3. Modelo de Fase 2 (implementado)

```mermaid
erDiagram
  members ||--o{ member_memberships : contrata
  members ||--o{ member_notes : notas
  members ||--o{ member_documents : documentos
  members ||--o{ receivables : "cuentas por cobrar"
  members ||--o{ payments : paga
  membership_plans ||--o{ member_memberships : "se vende como"
  membership_plans ||--o{ membership_plan_branches : "válido en"
  member_memberships ||--o{ membership_periods : "vigencias (inmutables)"
  member_memberships ||--o{ membership_freezes : congelamientos
  membership_periods }o--o| receivables : cargo
  payments ||--o{ payment_applications : aplica
  receivables ||--o{ payment_applications : "se liquida con"
  payments ||--o| payment_reversals : "reverso autorizado"
  payment_methods ||--o{ payments : método
  cash_registers ||--o{ cash_sessions : turnos
  cash_sessions ||--o{ cash_movements : movimientos
  cash_sessions ||--o{ cash_counts : arqueos
  cash_sessions ||--o{ payments : recibe
  expense_categories ||--o{ expenses : clasifica
  suppliers ||--o{ expenses : provee
```

| Tabla | Propósito | Reglas clave |
|---|---|---|
| sequences | Folios por empresa (socio, C-, P-, CT-) | Incremento con bloqueo de fila |
| members | Expediente del socio | Número único por empresa; estado: prospecto, activo, vencido, suspendido, inactivo, baja |
| member_notes / member_documents | Notas internas y archivos | Archivos fuera de `public/`, tipo real validado |
| membership_plans (+ _branches) | Catálogo de planes | Precio, vigencia, accesos, sesiones, horario, sucursales, congelamiento, renovación |
| member_memberships | Membresía vendida | `plan_snapshot` copia precio y condiciones al vender; estado: activa, congelada, vencida, cancelada, sustituida |
| membership_periods | Cada venta, renovación o extensión | **Trigger:** no se modifica ni elimina |
| membership_freezes | Congelamientos | Política del plan (máx. días y veces) |
| receivables | Cuentas por cobrar | **CHECK:** total = importe − descuento; pagado ≤ total; saldo = total − pagado; no "pagada" con saldo |
| payment_methods | Métodos configurables por empresa | Tipo para el corte: efectivo, transferencia, tarjeta, terminal, otro |
| payments | Pagos | Folio e `idempotency_key` únicos por empresa; **triggers:** no se borran ni cambian importe/fecha/socio/caja |
| payment_applications | Qué cuenta liquida cada pago | No se borran; el excedente queda como anticipo |
| payment_reversals | Reverso autorizado (uno por pago) | Requiere permiso `payments.authorize` y caja abierta |
| cash_registers / cash_sessions | Cajas y turnos | Un turno abierto por caja (índice único); **trigger:** corte cerrado no se modifica |
| cash_movements / cash_counts | Movimientos y arqueos | **Triggers:** inmutables; no se insertan en cortes cerrados |
| expense_categories / suppliers / expenses | Egresos | Cancelación con motivo; si salió de caja abierta, se devuelve con un movimiento nuevo |

## 3b. Modelo de Fase 3 (implementado)

```mermaid
erDiagram
  members ||--o{ member_access_links : "credencial digital"
  members ||--o{ access_events : intenta
  branches ||--o{ access_events : "ocurre en"
  member_memberships ||--o{ access_events : "consume visita"
  users ||--o{ access_events : registra
  branches ||--o{ api_tokens : "dispositivo de"
  api_tokens ||--o{ access_events : registra
  member_access_links ||--o{ qr_token_uses : "QR usados"
```

| Tabla | Propósito | Reglas en base de datos |
|---|---|---|
| member_access_links | Enlace personal de la credencial (solo hash SHA-256 del secreto) | Único por hash; revocar = `revoked_at` |
| qr_token_uses | Identificador (jti) de cada QR aceptado o rechazado por reutilización | PK en `jti`: un QR no se usa dos veces aunque lleguen dos lecturas al mismo tiempo; limpieza diaria |
| api_tokens | Llaves de dispositivos (hash), sucursal y permisos | FK compuesta a la sucursal de la misma empresa |
| access_events | Todos los intentos: `granted`, `authorized`, `duplicate`, `review`, `denied`; medio `qr`/`manual`/`api` | CHECK de valores; **triggers:** no se modifica ni borra. Las asistencias son `granted` + `authorized` |

## 3c. Modelo de Fase 4 (implementado)

| Tabla | Propósito | Reglas en base de datos |
|---|---|---|
| activities / instructors | Catálogos por empresa | Nombre de actividad único por empresa |
| class_schedules | Horario recurrente (día, hora, duración, cupo, sucursal) | FK compuestas a sucursal, actividad e instructor de la misma empresa |
| class_sessions | Clase concreta (generada o individual) | Único (horario, inicio); **CHECK booked_count ≤ capacity** |
| class_bookings | Reserva: booked, waitlist, cancelled, late_cancel, attended, no_show, session_cancelled | Única por (clase, socio); asistencia en `attended_at` |
| class_consumptions | Consumo de una sesión del paquete (asistencia o penalización) | Único por reserva; **triggers: no se modifica ni borra** |
| membership_plan_activities | Actividades que incluye cada plan (vacío = todas) | — |
| members.booking_blocked_until | Suspensión de reservas por inasistencias | — |

## 4. Modelo global (fases 5–6, vista de alto nivel)

```mermaid
erDiagram
  organizations ||--o{ members : registra
  branches ||--o{ members : "sucursal base"
  members ||--o{ member_memberships : contrata
  membership_plans ||--o{ member_memberships : "se vende como"
  membership_plans ||--o{ membership_plan_branches : "válido en"
  member_memberships ||--o{ membership_periods : "vigencias (históricas)"
  member_memberships ||--o{ membership_freezes : congelamientos
  members ||--o{ receivables : "cuentas por cobrar"
  receivables ||--o{ payment_applications : "se liquida con"
  payments ||--o{ payment_applications : aplica
  payments ||--o| payment_reversals : "reverso autorizado"
  cash_sessions ||--o{ payments : recibe
  cash_sessions ||--o{ cash_movements : movimientos
  cash_registers ||--o{ cash_sessions : turnos
  members ||--o{ access_tokens : "QR dinámicos"
  members ||--o{ access_events : "intentos de acceso"
  activities ||--o{ class_schedules : "horario recurrente"
  class_schedules ||--o{ class_sessions : genera
  class_sessions ||--o{ reservations : cupo
  reservations ||--o| attendances : asistencia
  attendances ||--o| session_consumptions : "consumo de sesión"
  products ||--o{ stock_movements : kardex
  sales ||--o{ sale_items : contiene
  sales ||--o{ stock_movements : descuenta
  members ||--o{ loyalty_ledger : puntos
  members ||--o{ followup_tasks : recuperación
  members ||--o{ message_logs : WhatsApp
  competitions ||--o{ competition_entries : inscripciones
  competition_wods ||--o{ competition_scores : resultados
```

Principios que se aplicarán en esas fases:
- **Membresía, pago y derecho de acceso son cosas distintas:** `member_memberships.status`, `receivables.balance` y la evaluación de acceso se calculan por separado.
- **Precios congelados:** cada venta copia el precio y las condiciones del plan al momento de la operación.
- **Vigencias históricas:** cada renovación, congelamiento o cambio crea un nuevo `membership_period`; nunca se edita uno anterior.
- **Pagos:** folio por empresa, `idempotency_key` única por empresa, sin borrado, reverso con autorización.
- **Cupos:** reserva con `SELECT … FOR UPDATE` sobre la sesión de clase dentro de una transacción.
