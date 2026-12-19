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

## Parte D · Operación diaria (Fase 2)

### Antes de empezar
1. **Planes de membresía** (Administración → Planes de membresía): crea lo que vendes. Para cada plan define precio, tipo de vigencia (diaria, semanal, quincenal, mensual, trimestral, semestral, anual, por visitas, por sesiones o personalizada), número de accesos, horario y días permitidos, sucursales, si se puede congelar y con qué límites, y hasta cuántos días antes se puede renovar.
2. **Métodos de pago** (Configuración → Métodos de pago): vienen Efectivo, Transferencia, Tarjeta y Terminal bancaria. Puedes agregar otros y pedir referencia obligatoria.
3. **Duplicados** (Configuración): elige si se avisa de socios repetidos por teléfono, correo o nombre + fecha de nacimiento.

### Socios
- **Nuevo socio:** solo nombre y apellidos son obligatorios. Si el sistema encuentra a alguien parecido, te muestra quién es; si es otra persona, marca «Confirmo que es una persona distinta».
- **Importar:** Socios → Importar. Descarga la plantilla, llénala en Excel y guárdala como *CSV UTF-8*. Las filas con errores se omiten y se listan.
- **Expediente:** resumen (derecho de acceso, saldo, contacto), membresías, cuentas y pagos, notas internas, documentos e historial.
- **Estados:** Prospecto (sin membresía), Activo, Vencido se calculan solos. Suspendido, Inactivo y Baja son manuales y piden motivo; «Reactivar» regresa al estado calculado.

### Membresías
- **Vender:** en el expediente → Membresías. «Vender y cobrar» te lleva directo a la pantalla de cobro.
- **Renovar:** si aún está vigente, el nuevo periodo empieza al día siguiente del vencimiento (renovación anticipada); si ya venció, empieza hoy. Se cobra el precio vigente del plan.
- **Congelar / Reactivar:** al reactivar, la vigencia se extiende por los días congelados. Si se cumple el plazo, el sistema la reactiva solo.
- **Cambiar plan:** la membresía actual queda como histórica y se vende el nuevo plan desde hoy.
- **Cancelar:** pide motivo; opcionalmente cancela los cargos que no se hayan pagado.
- Cambiar el precio de un plan **no** modifica lo ya vendido. Los periodos de cada membresía nunca se editan.

### Cobrar (recepción y caja)
1. **Abre la caja** al iniciar el turno (Caja → Abrir caja) con el efectivo del fondo.
2. **Cobrar:** busca al socio por nombre, número o teléfono; aparecen sus cuentas pendientes ya seleccionadas y el importe. Elige el método y registra.
   - Si cobras **menos**, queda saldo pendiente (pago parcial).
   - Si cobras **más**, el excedente queda como **anticipo** (saldo a favor), que puedes aplicar después desde el expediente.
   - Si el botón se presiona dos veces o se recarga la página, **no** se cobra dos veces.
3. **Recibo:** en el pago → «Recibo PDF» (formato ticket). Es un comprobante interno; **no es CFDI**.
4. **Descuentos:** solo los aplica quien tiene el permiso «Autorizar descuentos», con motivo; quedan auditados.

### Corregir un pago
Los pagos **no se borran**. Un usuario con permiso de autorizar abre el pago → «Reversar», escribe el motivo y confirma. El pago queda marcado como reversado, las cuentas recuperan su saldo y la salida queda en la caja abierta.

### Caja y corte
- **Entradas y retiros** de efectivo con motivo (no se puede retirar más de lo que hay).
- **Arqueo:** cuenta el efectivo a mitad del turno para detectar diferencias a tiempo.
- **Cerrar caja (corte):** captura el efectivo contado. El sistema calcula lo esperado (fondo + cobros en efectivo − retiros − egresos), la diferencia, y separa transferencias, tarjeta y terminal. **Un corte cerrado no se puede modificar.**

### Egresos
Registra gastos con categoría, proveedor y comprobante (PDF, XML o foto). Si lo pagas con efectivo de la caja, marca la casilla y sale del corte. Cancelar un egreso pide motivo; si la caja sigue abierta, el efectivo regresa con un movimiento nuevo.

### Reportes
Reportes → elige uno, filtra por periodo, sucursal, método o usuario y exporta a Excel (CSV). «Cobrado vs. devengado» separa el dinero recibido del servicio ya prestado y muestra los anticipos.
