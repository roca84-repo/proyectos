# GYM CONTROL — Estrategia de respaldo y recuperación

## Qué se respalda

| Elemento | Dónde | Frecuencia |
|---|---|---|
| Base de datos MySQL | Toda la base | Diario |
| Archivos subidos (logotipos; en Fase 2 fotos y documentos) | `storage/app/private` | Diario |
| Configuración | `.env` (contiene `APP_KEY`) | Cada vez que cambie; copia fuera del servidor |

## Respaldo diario automático (cron de cPanel)

Agrega un segundo cron a las 3:15 a.m.:

```
15 3 * * * cd ~/gymcontrol && mkdir -p ~/respaldos && mysqldump --single-transaction --routines --triggers -u USUARIO -p'CLAVE' BASE | gzip > ~/respaldos/db-$(date +\%F).sql.gz && tar czf ~/respaldos/archivos-$(date +\%F).tgz storage/app/private && find ~/respaldos -mtime +30 -delete
```

- `--single-transaction` respalda sin bloquear a los usuarios.
- Se conservan 30 días.
- La carpeta `~/respaldos` queda fuera de `public_html`, no accesible por web.

## Copia fuera del servidor
El respaldo en el mismo servidor no protege ante la pérdida del hosting. Al menos una vez por semana descarga la carpeta `~/respaldos` (o configura el *Backup* de cPanel hacia un destino remoto). Neubox además hace respaldos periódicos del hosting; no sustituyen a los propios.

## Restauración
1. Sube el respaldo y ejecuta: `gunzip < db-AAAA-MM-DD.sql.gz | mysql -u USUARIO -p BASE`
2. Restaura archivos: `tar xzf archivos-AAAA-MM-DD.tgz -C ~/gymcontrol`
3. Verifica la bitácora: `php bin/console audit:verify`
4. Usa el mismo `.env` (misma `APP_KEY`); si no, los secretos de verificación en dos pasos no se podrán leer.

## Prueba de restauración
Una vez al mes restaura el último respaldo en una base de prueba y ejecuta `audit:verify`. Un respaldo que no se ha probado no es confiable.
