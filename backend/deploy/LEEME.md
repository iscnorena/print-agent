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

## Conectar WhatsApp

La plataforma usa **su propia app de Meta** (no la de la gestoría: cada app de Meta manda todos
sus mensajes a una sola URL). Cada papelería tiene **su propio número** dentro de esa app.

Una sola vez, para la plataforma:

1. En Meta for Developers crea la app (tipo Negocios) con el producto **WhatsApp** y su cuenta de
   WhatsApp Business.
2. Crea un usuario del sistema con permiso sobre la app y genera un **token permanente**.
3. En el `.env` del servidor (`sudo -iu impresiones`, `nano .env`): `WHATSAPP_TOKEN`,
   `WHATSAPP_APP_SECRET` (App → Configuración → Básica → Clave secreta) y un `WHATSAPP_VERIFY_TOKEN`
   inventado y largo. Luego `bash deploy/actualizar.sh`.
4. Meta → WhatsApp → Configuración → Webhook:
   - URL: `https://impresiones.allsytems.tech/api/webhook/whatsapp`
   - Token de verificación: el mismo `WHATSAPP_VERIFY_TOKEN`
   - Suscribe el campo **messages**.

Por cada papelería:

1. Agrega su número en Meta → WhatsApp → Configuración de la API (número nuevo, sin WhatsApp previo).
2. Copia su **Identificador del número de teléfono** y pégalo en `/admin` → la papelería →
   "WhatsApp: identificador del número".

Mientras un negocio no tenga ese identificador, el bot ignora los mensajes de ese número.

## Avisos de impresoras por Telegram

Un solo bot para todas las papelerías. Una vez:

1. En Telegram, abre **@BotFather**, escribe `/newbot` y elige un nombre y un usuario que
   termine en `bot` (por ejemplo `AvisosImpresionesBot`). Te da un token.
2. En el servidor (`sudo -iu impresiones`), edita `/var/www/impresiones/.env` y pon:
   `TELEGRAM_BOT_TOKEN=<token>` y `TELEGRAM_BOT_USERNAME=<usuario sin @>`.
3. `cd /var/www/impresiones && php artisan config:cache`.

Después, en el mostrador de cada papelería, "Conectar mi Telegram" lo abre en el celular:
se toca **Iniciar** y en un minuto queda conectado. Se avisa solo de 9:00 a 18:00
(columna `alert_hours` del negocio).

## Actualizaciones

Cada vez que cambiemos algo y esté en `main`, desde WSL:

```bash
cd ~/projects/print-agent && git checkout main && git pull
bash backend/deploy/subir.sh 179.236.87.145
```

Sube el último commit (nunca el `.env`, la base, `storage`, `vendor` ni pruebas), instala
dependencias, migra, limpia cachés y reinicia la cola. La página muestra "en mantenimiento" unos segundos.

**Una sola vez, antes de la primera actualización con el bot de WhatsApp** (como root): el bot
cuenta páginas, mide el color y arma la vista previa con poppler-utils y la extensión gd de PHP
(las herramientas PDF del mostrador usan qpdf),
y pasa Word, Excel, PowerPoint y Publisher a PDF con LibreOffice (sin pantalla, con fuentes
compatibles con Arial, Calibri y Cambria). Las fotos HEIC de iPhone se leen con libheif. Instalar no reinicia Nginx ni PHP de los otros proyectos.

```bash
export NEEDRESTART_MODE=l
apt-get install -y poppler-utils qpdf php8.5-gd && systemctl reload php8.5-fpm
apt-get install -y --no-install-recommends libreoffice-writer-nogui libreoffice-calc-nogui \
    libreoffice-impress-nogui libreoffice-draw-nogui fonts-liberation fonts-crosextra-carlito fonts-crosextra-caladea \
    libheif-examples libheif-plugin-libde265
```

Si faltan, `actualizar.sh` se detiene y muestra este mismo comando.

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

## Cobrar en línea traducciones y logos (Mercado Pago, opcional)

Sin esto, se pagan en el mostrador. Usa una aplicación propia de Impresiones, nunca la de la gestoría.

1. En https://www.mercadopago.com.mx/developers/panel/app crea una aplicación de **Checkout Pro** con la
   cuenta de Mercado Pago de la papelería y activa sus credenciales de producción.
2. En la aplicación → **Webhooks** → modo productivo: URL
   `https://impresiones.allsytems.tech/api/webhook/mercadopago` y el evento **Order**. Guarda la clave secreta que te da.
3. En el servidor (`sudo -iu impresiones`, `nano /var/www/impresiones/.env`) pon `MERCADOPAGO_ACCESS_TOKEN`
   (el Access Token de producción) y `MERCADOPAGO_WEBHOOK_SECRET` (la clave del paso 2). No los compartas por chat.
   Opcionales: `MERCADOPAGO_STATEMENT_DESCRIPTOR` (lo que sale en el estado de cuenta, 22 letras como máximo;
   por omisión «Servicio de Papeleria»), `MERCADOPAGO_EXPIRA_HORAS` (cuánto dura cada liga, 48 por omisión; si vence,
   el bot manda otra cuando el cliente pregunta) y `MERCADOPAGO_BACK_URL` (a dónde regresa tras pagar).
   Cada cobro guarda su historial en la tabla `payment_events` y la comisión de Mercado Pago en `payment_fee`.
4. `cd /var/www/impresiones && php artisan config:cache && php artisan queue:restart`
5. Pide una traducción desde tu celular, págala y revisa que en **Traducciones** pase a «Por traducir».
