# GYM CONTROL

Plataforma SaaS para administrar gimnasios, estudios fitness y boxes de CrossFit: varias empresas, varias sucursales y varios usuarios, con información totalmente separada por empresa.

**Estado:** Fases 1 y 2 terminadas: núcleo (autenticación, verificación en dos pasos, roles, multiempresa, panel SaaS, auditoría) y operación (socios, membresías, cobranza, caja, egresos y reportes). Avance detallado en [`docs/04-avance.md`](docs/04-avance.md).

| Documento | Contenido |
|---|---|
| [01 · Arquitectura](docs/01-arquitectura.md) | Stack, diferencias con el prompt maestro, diagrama de módulos, seguridad, decisiones |
| [02 · Modelo de datos](docs/02-modelo-de-datos.md) | Diagrama entidad-relación y diccionario de datos |
| [03 · Plan de implementación](docs/03-plan-de-implementacion.md) | Fases y criterios de aceptación |
| [04 · Avance](docs/04-avance.md) | Implementado, pendiente y errores conocidos |
| [05 · Manual de administración](docs/05-manual-administracion.md) | Panel SaaS y panel del gimnasio |
| [06 · Respaldos](docs/06-respaldos.md) | Estrategia de respaldo y recuperación |

## Requisitos del servidor

- PHP **8.2 o superior** con `pdo_mysql`, `openssl`, `mbstring`, `fileinfo`, `json`.
- MySQL 8 o MariaDB 10.6+.
- Apache con `mod_rewrite` (incluido en cPanel).
- Un cron por minuto.

No se necesita Composer, Node ni Redis en el servidor.

## Instalación en Neubox (cPanel)

1. **Versión de PHP.** En cPanel → *Seleccionar versión de PHP* (o *MultiPHP Manager*) elige 8.2 o superior para el dominio.
2. **Base de datos.** En cPanel → *Bases de datos MySQL*: crea la base, crea un usuario con contraseña fuerte y asígnale **todos los privilegios** sobre esa base.
3. **Subdominio.** Crea por ejemplo `app.tudominio.com` y pon como raíz del documento la carpeta **`gymcontrol/public`**.
   - Si no puedes cambiar la raíz, sube el proyecto a la raíz del subdominio: el `.htaccess` raíz redirige a `public/` y bloquea el resto.
4. **Subir archivos.** Sube el contenido del repositorio a `~/gymcontrol` (Administrador de archivos, FTP o *Git Version Control* de cPanel). No subas `node_modules`.
5. **Configurar.** Copia `.env.example` como `.env` y llena `APP_URL`, `DB_*` y el correo (`MAIL_*`, con una cuenta de correo creada en cPanel, puerto 465 `ssl`).
6. **Inicializar** desde *Terminal* de cPanel o SSH (si la Terminal no conecta, ejecuta estos mismos comandos con un cron de una sola vez y usa `superadmin:invite` en lugar de `superadmin:create`):
   ```bash
   cd ~/gymcontrol
   php bin/console key:generate
   php bin/console migrate
   php bin/console seed
   php bin/console superadmin:create tu@correo.com "Tu nombre"
   ```
   > Guarda una copia del `.env`: si se pierde `APP_KEY`, los usuarios tendrán que volver a configurar su verificación en dos pasos.
7. **Cron.** En cPanel → *Trabajos de cron* (Neubox permite como mínimo cada 5 minutos; el sistema lo tolera):
   ```
   */5 * * * * cd ~/gymcontrol && /usr/local/bin/php bin/console schedule:run >/dev/null 2>&1
   ```
   > En Neubox, `php` dentro del cron es la versión CGI; usa la ruta de línea de comandos `/usr/local/bin/php` (o `/opt/alt/php82/usr/bin/php`).
8. **SSL.** Activa el certificado (AutoSSL / Let's Encrypt). La aplicación fuerza HTTPS.
9. Entra a `https://app.tudominio.com`, activa la verificación en dos pasos y, en **Planes**, define los precios (se crean en $0 a propósito).

### Actualizar a una nueva versión

```bash
cd ~/gymcontrol
git pull            # o sube los archivos nuevos
php bin/console migrate
php bin/console seed      # idempotente: agrega permisos y planes nuevos sin tocar tus cambios
php bin/console cache:clear
```

## Desarrollo local

```bash
cp .env.example .env    # APP_ENV=local, APP_DEBUG=true, datos de tu MySQL local
php bin/console key:generate
php bin/console migrate && php bin/console seed && php bin/console seed:demo
php -S 127.0.0.1:8080 -t public public/index.php
```

Cuentas demo (contraseña `Demo12345678`): `super@demo.test` (SaaS), `dueno@norte.demo.test`, `gerente@norte.demo.test`, `recepcion@norte.demo.test`, `duena@sur.demo.test`. Los datos demo no se pueden cargar con `APP_ENV=production`.

**Estilos y JavaScript** (solo si los modificas): `npm install && npm run build`. Los archivos compilados en `public/assets` ya vienen en el repositorio.

## Pruebas

Requieren una base vacía cuyo nombre contenga `test` (se borra y recrea en cada corrida):

```bash
TEST_DB_DATABASE=gymcontrol_test TEST_DB_USERNAME=usuario TEST_DB_PASSWORD=clave php tests/run.php
```

67 pruebas y 473 verificaciones: unitarias (TOTP, cifrado, validación), autenticación y fuerza bruta, aislamiento entre empresas, permisos, límites del plan (incluida concurrencia real con dos procesos), suscripciones, socios, membresías, pagos parciales, idempotencia, reversos, cortes de caja, egresos, reportes, control de acceso por QR (vencido, reutilizado, alterado, de otra empresa, sucursal no autorizada), visitas, API, Excel, auditoría y carga de todas las pantallas.

## API para dispositivos

Documentación interactiva en `/api/docs` (especificación OpenAPI en `/api/v1/openapi`, fuente en `docs/openapi.yaml`). Las llaves se crean en *Configuración → API y dispositivos*; cada una pertenece a una sucursal y tiene permisos acotados (`access.validate`, `members.read`, `attendance.read`).

```bash
curl -X POST https://gym.rcsolucionesdigitales.com.mx/api/v1/access/validate \
  -H "Authorization: Bearer gc_…" -H "Content-Type: application/json" -d '{"code":"GC1.…"}'
```

## Comandos

| Comando | Uso |
|---|---|
| `key:generate` | Genera `APP_KEY` |
| `migrate` | Aplica migraciones pendientes |
| `seed` | Permisos y planes base (idempotente) |
| `seed:demo` | Datos de prueba (no en producción) |
| `superadmin:create correo "Nombre"` | Crea un superadministrador (pide la contraseña en la terminal) |
| `superadmin:invite correo "Nombre"` | Igual, pero envía por correo un enlace para crear la contraseña (hosting sin terminal) |
| `schedule:run` | Tareas programadas (cron) |
| `subscriptions:expire` | Procesa vencimientos SaaS manualmente |
| `audit:verify` | Verifica que la bitácora no fue alterada |
| `cache:clear` | Limpia la caché de clases |
