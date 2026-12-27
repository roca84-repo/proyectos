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
Reportes → elige uno, filtra por periodo, sucursal, método o usuario y exporta a Excel. «Cobrado vs. devengado» separa el dinero recibido del servicio ya prestado y muestra los anticipos.

## Parte E · Recepción y control de acceso (Fase 3)

### Entregar la credencial al socio
1. Abre el expediente del socio → pestaña **Acceso y asistencias** → **Generar credencial**.
2. Copia el enlace o pulsa **Enviar por WhatsApp**. El enlace se muestra **una sola vez**; si se pierde, genera uno nuevo (el anterior deja de funcionar).
3. El socio abre el enlace en su celular y ve un código QR que **cambia cada 45 segundos**. Una captura de pantalla no sirve.
4. Si el socio pierde el celular o comparte su enlace, pulsa **Revocar**.

### Pantalla de registro de entrada (tablet o televisión en la entrada)
1. *Configuración → Pantallas de registro* → elige la sucursal → **Crear pantalla**. Crea una por cada entrada.
2. Sube el logotipo en *Configuración* y, en **Personalizar**, la foto de fondo, el título, la instrucción, el color y cada cuántos segundos cambia el código (15 a 120; 30 recomendado).
3. Abre la pantalla en la tablet o televisión con **Abrir pantalla** (o desde *Recepción → Pantalla de registro*) y pulsa **Pantalla completa**. No necesita que nadie inicie sesión; la dirección es secreta: no la compartas.
4. El socio tiene dos formas de registrarse:
   - **Con su celular:** abre la cámara y apunta al código. **La primera vez** escribe su número de teléfono y ese celular queda asociado; **las siguientes veces solo escanea** y la entrada se registra sola. Si abrió antes su credencial digital en ese teléfono, tampoco necesita escribir el número. Si alguien más usa ese celular, toca «¿No eres …? Usar este teléfono con otro número».
   - Los teléfonos asociados aparecen en el expediente del socio (pestaña *Acceso y asistencias*), donde recepción puede **Desvincular** uno (por ejemplo, si el socio cambió de celular o lo perdió).
   - **Sin celular:** toca «¿Sin celular? Escribe tu teléfono» en la pantalla y teclea sus 10 dígitos. Si el teléfono es de varios socios (familia), elige su nombre.
5. La pantalla muestra en grande «¡Bienvenido!» con el nombre, o «Pasa a recepción» si hay algo pendiente. Por privacidad la pantalla nunca muestra adeudos ni motivos: recepción los ve en *Asistencias*.
6. Una foto del código no sirve: cambia cada pocos segundos. Si una tablet se pierde, **Desactiva** la pantalla y crea otra.

### Registrar entradas (menú **Recepción**)
- **Con lector USB:** deja el cursor en *Código QR*; el lector escribe el código y lo envía solo.
- **Con la cámara** (tablet o laptop): **Usar cámara** y apunta al QR. Requiere permiso de cámara en el navegador.
- **Sin QR:** busca al socio por nombre, teléfono o número, revisa el semáforo y pulsa **Registrar entrada**. Escribir el número de socio en *Código QR* solo consulta, no registra.

### Cómo leer el semáforo
| Color | Significa | Qué hacer |
|---|---|---|
| 🟢 Verde | Membresía vigente, pagada, en una sucursal y horario permitidos | Dejar pasar. En paquetes por visitas ya se descontó una. |
| 🟡 Amarillo | Vigente pero con saldo pendiente o vencido | Cobrar (botón **Cobrar**) o pedir autorización. No se registra la entrada. |
| 🔴 Rojo | Vencida, congelada, sin visitas, fuera de horario, sucursal no incluida, socio suspendido/dado de baja, QR vencido, reutilizado o falso | No dejar pasar; el motivo aparece debajo. |

**Entrada repetida:** si el socio vuelve a pasar dentro de los minutos configurados (10 por defecto, en *Configuración*), aparece en verde como «Entrada ya registrada» y no se descuenta otra visita.

### Autorizar un acceso manual
Solo usuarios con el permiso *Control de acceso → Autorizar* (propietario y gerente por defecto). En amarillo o rojo pulsa **Autorizar acceso manual**, escribe el motivo y confirma. Queda en la bitácora con tu usuario. Un socio dado de baja no se puede autorizar.

### Asistencias
Menú **Asistencias**: entradas por fecha, sucursal y socio; cambia *Mostrar* a «Rechazos y revisiones» para ver quién fue rechazado y por qué. Botón **Excel** para descargar (requiere permiso de exportar reportes). En **Reportes** están *Asistencias* (por día y sucursal) y *Socios sin asistir* (para llamar a quienes están dejando de venir).

### Torniquetes y otros dispositivos
*Configuración → API y dispositivos* → nombre, sucursal y permisos → **Crear llave**. Copia la llave (se muestra una sola vez) y entrégala a quien instale el dispositivo junto con la dirección `/api/docs`. Si un dispositivo se pierde o se reemplaza, **Revoca** su llave.


## Parte F · Verificación en dos pasos (configurable)

- **Personal del gimnasio:** es opcional. Para hacerla obligatoria, en *Configuración* marca «Exigir verificación en dos pasos a los roles marcados»; aplica a los roles que la tengan marcada (propietario y gerente por defecto, editable en *Roles*).
- **Superadministradores:** se decide en *Panel SaaS → Ajustes*.
- Quien no está obligado puede activarla o desactivarla en *Mi cuenta → Verificación en dos pasos* (para desactivarla se pide la contraseña).


## Parte G · Clases y reservaciones (Fase 4)

### Preparar (gerente)
1. *Clases → Actividades y reglas*: crea las actividades (CrossFit, Spinning, Yoga…) con su color, cupo y duración, y los instructores.
2. *Clases → Horarios*: crea cada horario semanal (día, hora, actividad, instructor, cupo, sucursal). La agenda se llena sola con 3 semanas de anticipación.
3. *Planes de membresía*: en cada plan marca qué clases puede reservar (sin marcar = todas). Para paquetes de clases usa el tipo «Por sesiones» con el número de clases.
4. *Actividades y reglas → Reglas de reservación*: anticipación, cancelación sin penalización, penalizaciones, inasistencias que suspenden reservas, lista de espera y asistencia automática.

### Operar
- **Agenda** (*Clases*): semana por sucursal con la ocupación de cada clase. Abre una clase para ver la lista.
- **Reservar en recepción**: en la clase, busca al socio y pulsa **Reservar** (o **Lista de espera** si está llena). El sistema avisa si su plan no lo permite.
- **Cancelar desde recepción** no aplica penalización.
- **Asistencia**: el instructor marca **Asistió** desde una hora antes de la clase. Si el socio registró su entrada al gimnasio poco antes, ya aparece marcada.
- Media hora después de terminar la clase, quien no asistió queda como **inasistencia** (y, si así lo configuraste, consume la sesión). Si acumula el límite de inasistencias, sus reservas desde el portal se suspenden; el gerente puede quitar la suspensión desde el expediente (*pestaña Clases*).
- **Cancelar una clase** (con motivo) cancela todas sus reservas; avisa a los socios.
- Reporte *Ocupación de clases* en Reportes.

## Parte H · App del socio (portal)

1. En el expediente del socio → *Acceso y asistencias* → **Generar enlace al portal** → **Enviar por WhatsApp**.
2. Al abrir el enlace, el portal le ofrece **instalarse como app**: en Android aparece el botón «Instalar app» de Chrome; en iPhone se muestran los pasos (Compartir → «Agregar a inicio»). El ícono es el logotipo del gimnasio (súbelo en *Configuración*). Si el socio abrió el enlace desde WhatsApp, primero debe abrirlo en Chrome o Safari.
3. Desde la app ve su membresía y vencimiento, reserva y cancela clases, consulta pagos y descarga recibos, ve sus asistencias y actualiza sus datos de contacto.
4. **QR de acceso (opcional):** en *Configuración*, «Mostrar el QR de acceso en el portal del socio». Apagado por defecto: los socios registran su entrada en la pantalla de registro o en recepción.
5. Si el socio pierde el celular, genera un enlace nuevo: el anterior deja de funcionar.


## Parte I · Punto de venta e inventario (Fase 5)

1. **Productos** → Nuevo producto: SKU, código de barras (escanéalo en el campo), categoría, costo, precio, mínimo y existencia inicial. Desmarca «Controlar existencias» para servicios.
2. **Vender**: escanea o toca productos, aplica descuento (requiere permiso) o cupón, elige el método y cobra. Se abre el ticket para impresora térmica. Requiere caja abierta.
3. **Ventas** → abrir una venta → Devolución: piezas a devolver y si regresan al inventario. El reembolso sale de la caja abierta con el método de la venta.
4. **Inventario**: Registrar compra (actualiza costo promedio; opcionalmente registra el egreso), Traspaso a otra sucursal e Inventario físico (contar y aplicar diferencias; aplicar requiere permiso de autorizar). Cada producto muestra su kardex.
5. Configuración → «Permitir vender productos sin existencia» (apagado por defecto).

## Parte J · WhatsApp y Mercado Pago

1. Configuración → **WhatsApp y Mercado Pago**.
2. Mercado Pago: pega el Access Token de producción; en tu aplicación de Mercado Pago configura el webhook con la URL que muestra la pantalla (evento «Pagos») y pega aquí la clave secreta.
3. WhatsApp: identificador del número, token permanente y clave secreta de la app; en Meta configura el webhook (URL y token de verificación de la pantalla, campo «messages»).
4. Crea en WhatsApp Manager las plantillas con el texto sugerido y escribe su nombre en la tabla. Las de vencimiento, vencida y recuperación llevan un botón «Visitar sitio web» con URL dinámica `…/pagar/{{1}}`.
5. En cada plan de membresía marca **Ofrecer en la liga de pago**.
6. Solo reciben mensajes los socios que aceptaron (casilla al darlos de alta, su expediente o su app). Si un socio paga, sus recordatorios pendientes se cancelan solos.
7. Desde el expediente del socio (Cuentas y pagos) puedes generar su liga y enviarla con tu WhatsApp aunque la API no esté activa.
8. **Mensajes** muestra cada envío, su estado (en cola, enviado, entregado, leído, falló) y permite reintentar.

## Parte K · Fidelización y recuperación

1. **Fidelización** → Reglas: puntos por pago, visita, renovación (doble si renueva a tiempo), referido, cumpleaños, antigüedad y vencimiento por inactividad.
2. Recompensas (puntos, existencia, una vez por socio) y cupones (porcentaje o importe, usos máximos, vigencia). Los canjes se hacen en el expediente del socio → Puntos; al entregar se marca «Entregar»; cancelar devuelve los puntos.
3. **Recuperación** → Por contactar: socios clasificados por riesgo (alto, medio, bajo) y motivo. Selecciona y crea tareas con responsable.
4. Seguimiento: registra cada contacto (medio, resultado, próxima acción y fecha) o envía el WhatsApp de recuperación con liga de pago. Si el socio paga, la tarea se cierra sola como recuperada.
5. Efectividad: tareas, contactados, recuperados e ingreso recuperado por periodo, responsable y medio.
