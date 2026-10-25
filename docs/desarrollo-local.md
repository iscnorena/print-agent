# Desarrollo local

Cómo levantar todo en la PC (backend en WSL, agente en Windows) y cómo exponerlo a internet con ngrok para probar desde el celular.

## 1. Backend (WSL)

```bash
cd ~/projects/print-agent/backend
php artisan serve            # http://localhost:8000
```

Solo la primera vez:

```bash
php artisan migrate
php artisan user:create "Dueño" tu-correo@gmail.com --superadmin           # administra todos los negocios
php artisan business:create "Mi Papelería" demo                            # o desde el panel de superadmin
php artisan printer:create "Brother casa" --business=demo --color          # imprime el token del agente (se muestra una sola vez)
php artisan user:create "Mostrador" mostrador@correo.com --business=demo   # operador del negocio
```

`user:create` también sirve para cambiar la contraseña de un usuario existente. Con un solo negocio registrado, `--business` se puede omitir.

PHP debe aceptar archivos grandes (por defecto solo 2 MB). Una sola vez:

```bash
printf 'upload_max_filesize = 25M\npost_max_size = 26M\n' | sudo tee /etc/php/8.5/cli/conf.d/99-uploads.ini
```

## 2. Agente de impresión (Windows)

El agente corre desde `C:\agente\agent`, una copia de la carpeta `agent/` del repo. Después de cambiar el código del agente hay que volver a copiarlo ahí, sin tocar `config.yaml`, `.env` ni `logs/`.

```powershell
cd C:\agente\agent
python -m pip install -r requirements.txt   # después de cada actualización
python agent.py --run
```

El token de la impresora va en `C:\agente\agent\.env` como `AGENT_TOKEN=...`.

## 3. Negocios y páginas (multicliente)

Cada papelería es un **negocio** con su propio subdominio, nombre, color, sucursales, impresoras, operadores, clientes y trabajos. Ningún negocio ve los datos de otro.

| Página | Para quién | Dirección local |
| --- | --- | --- |
| Subir archivo (cliente) | Público, sin contraseña | http://demo.localhost:8000/subir |
| Mostrador | Operadores del negocio (y el superadmin) | http://demo.localhost:8000/print |
| Negocios y configuración | Solo superadmin | http://localhost:8000/admin |

- `demo` es el subdominio del negocio. Chrome y Edge envían cualquier `*.localhost` a tu PC, sin configurar nada.
- El dominio base se define con `APP_BASE_DOMAIN` en `backend/.env` (por defecto, el host de `APP_URL`). En producción será algo como `gabbana.tudominio.com`.
- Las sesiones son por dirección: el superadmin entra por separado en `localhost:8000` y en el subdominio de cada negocio.
- El agente de impresión no cambia: sigue usando `api_base_url: http://localhost:8000` y su token identifica la impresora (y con ella, el negocio).

- **Cliente:** sube su PDF con su celular. El trabajo queda en **Listo** con folio `<número>-<últimos 4 dígitos del celular>`, por ejemplo `125-4521`.
- **Mostrador:** lo que sube el operador en "Imprimir ahora" se imprime directo. Los trabajos de clientes aparecen en "Por imprimir" con el botón **Imprimir**, que permite ajustar las opciones antes de mandarlos. Tiene buscador por folio, teléfono o nombre, y el **QR** del negocio para imprimir y pegar en el mostrador.
- **Configuración (superadmin):** nombre, color principal (avisa si el texto blanco de los botones no se lee bien), subdominio, dominio propio opcional y activar/desactivar el negocio.

Si después de una actualización un botón no responde, recarga la página con **Ctrl+F5**. La lista se refresca sola, pero el código de la página se queda en la versión con la que se abrió.

## 4. Probar desde el celular (ngrok)

Se usa el dominio fijo gratuito de la cuenta de ngrok. Se consulta en https://dashboard.ngrok.com/domains y no se escribe en el repo. Abajo aparece como `<tu-dominio>.ngrok-free.dev`.

ngrok gratis no permite subdominios. Para probar un negocio desde el celular, en el panel de superadmin pon `<tu-dominio>.ngrok-free.dev` como **dominio propio** de ese negocio: esa dirección abrirá ese negocio.

- Cliente: `https://<tu-dominio>.ngrok-free.dev/subir`
- Mostrador: `https://<tu-dominio>.ngrok-free.dev/print`

Con el backend corriendo, abre el túnel en otra terminal de WSL:

```bash
ngrok http 8000 --url=<tu-dominio>.ngrok-free.dev
```

- El dominio va tal cual, terminado en `.ngrok-free.dev`. Si le agregas algo más, ngrok responde `ERR_NGROK_313` (subdominio personalizado, solo planes de pago).
- Solo puede haber un túnel abierto a la vez con este dominio.
- La primera visita desde un navegador muestra un aviso de ngrok; presiona **Visit Site**.
- Mientras el túnel esté abierto, cualquiera con la liga puede usar `/subir` (limitado a 10 envíos por minuto). `/print` sigue pidiendo contraseña. **Cierra el túnel con Ctrl+C al terminar de probar.**
- Esta misma liga será la Callback URL del webhook de WhatsApp (Fase 3): `https://<tu-dominio>.ngrok-free.dev/webhook/whatsapp`.

Instalación (ya hecha en esta PC): binario en `~/.local/bin/ngrok`. El authtoken de la cuenta se configura una vez con `ngrok config add-authtoken <token>`. El token es secreto y no va en el repo.

Laravel confía en los encabezados `X-Forwarded-*` solo si vienen de `127.0.0.1` (ver `backend/bootstrap/app.php`). Así las ligas y formularios usan `https://` detrás de ngrok sin permitir que alguien falsifique su IP.
