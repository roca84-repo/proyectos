# GYM CONTROL — Manual de administración (Fase 1)

## Parte A · Panel SaaS (superadministrador)

Entras en `/saas`. La verificación en dos pasos es obligatoria.

### Antes de vender: define los planes
**Planes → Editar.** Los cuatro planes (Básico, Profesional, Empresarial, Corporativo) se crean con precio $0. Para cada uno define precio mensual, precio anual, días de prueba, límites (socios, sucursales, usuarios; `-1` = ilimitado) y módulos incluidos. Un cambio de precio aplica a nuevas contrataciones y renovaciones; las suscripciones vigentes conservan su precio pactado. Los límites nuevos aplican de inmediato.

### Registrar un cliente
**Empresas → Registrar empresa.** Captura los datos de la empresa, el propietario (nombre, correo y contraseña inicial), el plan, la periodicidad y, si aplica, el periodo de prueba. El sistema crea en un solo paso: la empresa, sus 8 roles, el usuario propietario, la primera sucursal y la suscripción. Entrega al propietario su correo y contraseña; al entrar, el sistema le pedirá activar la verificación en dos pasos.

### Administrar la suscripción de un cliente
En la ficha de la empresa:
- **Renovar:** crea el siguiente periodo a partir del vencimiento (o desde hoy si ya venció) y reactiva la cuenta si estaba suspendida.
- **Cambiar plan:** el nuevo periodo inicia hoy; el anterior queda en el historial.
- **Suspender:** la empresa solo puede ver su suscripción y abrir tickets. Pide motivo.
- **Reactivar** / **Cancelar servicio:** la cancelación impide el inicio de sesión; no se borra información.
- **Límites (excepciones):** para el plan Corporativo o una promoción, define un límite distinto solo para esa empresa, con motivo.

Vencimientos automáticos: al día siguiente del vencimiento pasa a *Vencida (tolerancia)*; tras 7 días sin renovar se marca *Expirada* y la empresa queda suspendida.

### Dashboard
Empresas activas y suspendidas, ingreso recurrente mensual y anual (calculado con el precio pactado de cada suscripción vigente; las anuales cuentan como 1/12), suscripciones vencidas, próximas a vencer (15 días), altas y bajas de 6 meses, distribución por plan y uso.

### Soporte
**Soporte** lista los tickets de todos los clientes ordenados por estado y prioridad. En cada ticket puedes responder, dejar **notas internas** (el cliente no las ve), cambiar estado, prioridad y responsable.

### Auditoría
Muestra toda la bitácora y verifica su integridad al abrirla. Si aparece la alerta roja, alguien alteró registros directamente en la base: revisa los accesos al servidor.

## Parte B · Panel del gimnasio (propietario y gerente)

### Primer ingreso
1. Activa la verificación en dos pasos con Google Authenticator, Microsoft Authenticator o Authy y **guarda los códigos de recuperación**.
2. **Configuración:** datos fiscales opcionales, dirección, zona horaria y logotipo.
3. **Sucursales:** revisa la sucursal inicial, su horario y responsable. Agrega más según tu plan.
4. **Usuarios:** da de alta a tu personal con su rol y las sucursales donde opera.

### Roles
| Rol | Para quién |
|---|---|
| Propietario | Acceso total. No se edita. Siempre debe existir al menos uno activo. |
| Gerente | Todo excepto eliminar roles. Ve todas las sucursales. Requiere dos pasos. |
| Administrador de sucursal | Opera su sucursal. |
| Recepcionista | Recepción, socios y cobro. |
| Cajero | Cobro, caja y punto de venta. |
| Instructor | Clases y asistencia. |
| Contador | Consulta y exporta información financiera. |
| Juez | Captura resultados de competencias. |

Puedes ajustar los permisos de cada rol o crear roles propios en **Roles y permisos**. Nadie puede asignar permisos que él mismo no tiene. Los módulos marcados como "Fase 2…6" ya quedan configurados para cuando se liberen.

### Usuarios
- **Desactivar** impide el acceso y cierra sus sesiones al instante.
- **Restablecer dos pasos** si el empleado cambió de teléfono.
- **Cerrar sesiones** si perdió un dispositivo.
- **Exportar** genera un CSV que abre en Excel.

### Suscripción y soporte
**Suscripción** muestra el plan, vigencia, precio pactado, límites en uso e historial. Para cambiar de plan o renovar, abre un ticket en **Soporte**.

### Auditoría
Toda acción relevante queda registrada con usuario, sucursal, fecha, IP y valores anteriores y nuevos. Se puede filtrar y exportar.

## Parte C · Todos los usuarios

**Mi cuenta** (menú de tu nombre): cambia tu contraseña (cierra tus otras sesiones), administra la verificación en dos pasos y revisa o cierra sesiones en otros dispositivos. Si olvidaste tu contraseña, usa *¿Olvidaste tu contraseña?* en la pantalla de acceso; el enlace vence en 60 minutos y sirve una sola vez.
