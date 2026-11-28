# Poner Impresiones en el servidor (VPS)

Vive en el mismo VPS de Hostinger que la gestoría y el directorio, **separado de ellos**: carpeta
`/var/www/impresiones`, usuario Linux `impresiones`, su propio PHP-FPM (`/run/php/impresiones.sock`),
su cola `impresiones-cola`, su cron y sus respaldos en `/var/backups/impresiones`. Ninguno puede leer
los archivos de los otros. Base de datos SQLite.

- Plataforma (superadmin y API del agente): `https://impresiones.allsytems.tech`
- Cada papelería: `https://<subdominio>.impresiones.allsytems.tech` (clientes en `/subir`, mostrador en `/print`)
- Servidor: `179.236.87.145` (entras con tu llave SSH `vps-hostinger`, sin contraseña)

`instalar.sh` **recarga** Nginx y PHP-FPM (nunca los reinicia), así la gestoría y el directorio no se
cortan. No toca sus carpetas, `.env`, colas ni Nginx.

## Antes (lo haces tú, una vez)

En Hostinger → Dominios → `allsytems.tech` → DNS, agrega dos registros **A** que apunten a
`179.236.87.145` (TTL por omisión):

| Nombre | Para qué |
| --- | --- |
| `impresiones` | La plataforma: `/admin` y la API del agente |
| `*.impresiones` | Todas las papelerías, sin volver a tocar el DNS |

Si Hostinger no acepta el `*.impresiones`, agrega en su lugar un registro **A** por papelería
(`gabbana.impresiones`, `demo.impresiones`, …) cada vez que des de alta una.

## Instalación (una sola vez)

1. Desde WSL, en el repo y en la rama `main` sin cambios pendientes:

   ```bash
   cd ~/projects/print-agent
   bash backend/deploy/subir.sh 179.236.87.145 --primera
   ```

2. En el servidor (`ssh root@179.236.87.145`):

   ```bash
   bash /var/www/impresiones/deploy/instalar.sh impresiones impresiones.allsytems.tech tu@correo.com
   ```

3. Como el usuario del proyecto:

   ```bash
   sudo -iu impresiones
   cd /var/www/impresiones
   cp deploy/env.produccion.ejemplo .env
   nano .env                          # revisa lo marcado con ← (nombre y dominio)
   composer install --no-dev --optimize-autoloader   # antes de key:generate (artisan necesita vendor/)
   php artisan key:generate
   bash deploy/actualizar.sh          # dependencias, base de datos, cachés
   php artisan user:create "Dueño" tu@correo.com --superadmin
   bash deploy/revisar.sh             # todo debe salir con ✔ (salvo papelerías, que aún no hay)
   ```

Si el DNS todavía no apuntaba al servidor cuando corriste `instalar.sh`, saca el certificado después
como root: `bash /var/www/impresiones/deploy/https.sh`

## Dar de alta una papelería

1. Entra a `https://impresiones.allsytems.tech/admin` y crea el negocio (nombre, subdominio, color).
   O como `impresiones`: `php artisan business:create "Papelería Gabbana" gabbana`
2. Si no usas el registro `*.impresiones`, agrega en Hostinger el registro **A** `gabbana.impresiones`.
3. Como root, agrega su subdominio al certificado HTTPS:

   ```bash
   bash /var/www/impresiones/deploy/https.sh
   ```

4. Como `impresiones`, su impresora y su operador (el token se muestra **una sola vez**):

   ```bash
   php artisan printer:create "Brother mostrador" --business=gabbana --color
   php artisan user:create "Mostrador" mostrador@correo.com --business=gabbana
   ```

5. En la PC de la papelería, el agente (`C:\agente\agent`):
   - `config.yaml` → `api_base_url: "https://impresiones.allsytems.tech"`
   - `.env` → `AGENT_TOKEN=<el token del paso 4>`
   - `python agent.py --run`

6. Imprime el QR de su página de clientes desde el mostrador (`/print`).

Al desactivar o cambiar el subdominio de una papelería, vuelve a correr `https.sh`.

## Actualizaciones

Cada vez que cambiemos algo y esté en `main`, desde WSL:

```bash
cd ~/projects/print-agent && git checkout main && git pull
bash backend/deploy/subir.sh 179.236.87.145
```

Sube el último commit (nunca el `.env`, la base, `storage`, `vendor` ni pruebas), instala
dependencias, migra, limpia cachés y reinicia la cola. La página muestra "en mantenimiento" unos segundos.

## Respaldos

Diario de madrugada (hora de México) en `/var/backups/impresiones`: base de datos y `.env`. Se guardan
14 días. Los PDF de los trabajos no se respaldan: son temporales y se borran solos al vencer.
Para bajarte una copia (desde PowerShell):

```powershell
scp "impresiones@179.236.87.145:/var/backups/impresiones/*" .\respaldos\
```

## Si algo falla

| Síntoma | Revisa |
|---|---|
| Error 500 | `tail -n 50 storage/logs/laravel-$(date +%F).log` y `sudo tail /var/log/nginx/error.log` |
| Una papelería dice "no disponible" | Que esté activa en `/admin` y que su subdominio esté bien escrito |
| Aviso de certificado en una papelería | Su registro DNS y luego `bash deploy/https.sh` como root |
| El agente no imprime | `python agent.py --run` muestra el error; en `/print` la impresora debe verse **conectada** |
| Cambié el `.env` y no se nota | `bash deploy/actualizar.sh` (la configuración queda en caché) |
| ¿Afecté a los otros proyectos? | `curl -I https://gestoria.allsytems.tech/up` y `curl -I https://directoriocopala.allsytems.tech/up` deben dar 200 |
