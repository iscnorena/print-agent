#!/usr/bin/env bash
# Instala un proyecto en el servidor (Ubuntu 24.04). El mismo VPS puede tener VARIOS proyectos:
# cada uno con su usuario, carpeta, dominio, PHP-FPM, cola, cron y respaldos, separados entre sí.
#
# Uso (como root, una vez, con el código ya copiado en /var/www/impresiones):
#   bash /var/www/impresiones/deploy/instalar.sh impresiones impresiones.allsytems.tech tu@correo.com
#
# Cada papelería vive en un subdominio (gabbana.impresiones.allsytems.tech), así que Nginx atiende el
# dominio base y *.dominio. El certificado HTTPS empieza con el dominio base; cada papelería
# nueva se agrega después con deploy/https.sh.
#
# No toca a los otros proyectos: PHP-FPM y Nginx se RECARGAN (sin cortar a nadie), nunca se reinician.
set -euo pipefail

APP="${1:?Uso: instalar.sh NOMBRE dominio.com correo@ejemplo.com   (NOMBRE: minúsculas, ej. impresiones)}"
DOMINIO="${2:?Falta el dominio. Uso: instalar.sh NOMBRE dominio.com correo@ejemplo.com}"
CORREO="${3:?Falta el correo para el certificado HTTPS (ahí avisa Let’s Encrypt si va a vencer).}"

[[ "$APP" =~ ^[a-z][a-z0-9-]{1,30}$ ]] || { echo "Nombre inválido: usa minúsculas, números y guiones (ej. impresiones)."; exit 1; }

APP_DIR="/var/www/$APP"
USUARIO="$APP"
DEPLOY="$APP_DIR/deploy"
RESPALDOS="/var/backups/$APP"
BASE_LISTA="/etc/servidor-base.listo"

paso() { echo -e "\n\033[1;32m==> $*\033[0m"; }
aviso() { echo -e "\033[1;33m[!] $*\033[0m"; }

[ "$(id -u)" -eq 0 ] || { echo "Ejecuta como root."; exit 1; }
[ -f "$APP_DIR/artisan" ] || { echo "No encuentro el código en $APP_DIR. Súbelo primero con: bash backend/deploy/subir.sh IP --primera"; exit 1; }

export DEBIAN_FRONTEND=noninteractive

# ───────────────────────── Base del servidor (solo la primera vez) ─────────────────────────
# En este VPS ya la hizo la gestoría; se deja para poder instalar en un servidor nuevo.
if [ ! -f "$BASE_LISTA" ]; then
    paso "Actualizando el sistema"
    apt-get update -y
    apt-get upgrade -y
    apt-get install -y software-properties-common curl unzip git sqlite3 nginx ufw fail2ban \
        unattended-upgrades certbot python3-certbot-nginx acl dnsutils

    paso "Instalando PHP"
    add-apt-repository -y ppa:ondrej/php
    apt-get update -y
    PHP_VER=""
    for v in 8.5 8.4; do
        if apt-cache show "php$v-fpm" >/dev/null 2>&1; then PHP_VER="$v"; break; fi
    done
    [ -n "$PHP_VER" ] || { echo "No encontré PHP 8.4 ni 8.5 en el repositorio."; exit 1; }
    PAQUETES=(fpm cli sqlite3 mbstring xml curl zip bcmath intl)
    # Desde PHP 8.5 opcache viene integrado y ya no existe como paquete aparte.
    apt-cache show "php$PHP_VER-opcache" >/dev/null 2>&1 && PAQUETES+=(opcache)
    apt-get install -y "${PAQUETES[@]/#/php$PHP_VER-}"

    cat > "/etc/php/$PHP_VER/fpm/conf.d/99-servidor.ini" <<EOF
upload_max_filesize = 20M
post_max_size = 25M
memory_limit = 256M
expose_php = Off
opcache.enable = 1
opcache.validate_timestamps = 1
opcache.revalidate_freq = 2
EOF
    cp "/etc/php/$PHP_VER/fpm/conf.d/99-servidor.ini" "/etc/php/$PHP_VER/cli/conf.d/99-servidor.ini"
    # El pool "www" de fábrica no lo usa nadie: cada proyecto tiene el suyo.
    rm -f "/etc/php/$PHP_VER/fpm/pool.d/www.conf"

    paso "Instalando Composer"
    if ! command -v composer >/dev/null; then
        ESPERADA="$(curl -fsSL https://composer.github.io/installer.sig)"
        curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
        REAL="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
        [ "$ESPERADA" = "$REAL" ] || { echo "La firma del instalador de Composer no coincide."; exit 1; }
        php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
        rm /tmp/composer-setup.php
    fi

    paso "Nginx"
    rm -f /etc/nginx/sites-enabled/default
    sed -i 's/# server_tokens off;/server_tokens off;/' /etc/nginx/nginx.conf

    paso "Firewall y protección contra ataques de contraseña"
    ufw allow OpenSSH
    ufw allow 'Nginx Full'
    ufw --force enable
    systemctl enable --now fail2ban

    paso "Actualizaciones de seguridad automáticas"
    dpkg-reconfigure -f noninteractive unattended-upgrades

    if [ -s /root/.ssh/authorized_keys ]; then
        paso "SSH solo con llave (sin contraseñas)"
        sed -i -E 's/^#?PasswordAuthentication .*/PasswordAuthentication no/' /etc/ssh/sshd_config
        systemctl reload ssh || systemctl reload sshd || true
    else
        aviso "No hay llave SSH en /root/.ssh/authorized_keys: dejo el acceso por contraseña activo."
    fi

    echo "$PHP_VER" > "$BASE_LISTA"
else
    PHP_VER="$(cat "$BASE_LISTA")"
    paso "El servidor ya está preparado (PHP $PHP_VER). Solo agrego el proyecto $APP."
fi

# ───────────────────────────── Proyecto ─────────────────────────────
if grep -rqsE "server_name .*[ .]$DOMINIO[ ;]" /etc/nginx/sites-available/ && [ ! -f "/etc/nginx/sites-available/$APP" ]; then
    echo "El dominio $DOMINIO ya lo usa otro proyecto de este servidor."; exit 1
fi

paso "Usuario $USUARIO (el proyecto corre aislado de los demás)"
id "$USUARIO" >/dev/null 2>&1 || useradd --system --create-home --shell /bin/bash "$USUARIO"
chown -R "$USUARIO:$USUARIO" "$APP_DIR"
chmod 750 "$APP_DIR"
setfacl -m u:www-data:x "$APP_DIR"   # Nginx solo entra a public/, no puede listar ni leer el resto.
setfacl -R -m u:www-data:rX "$APP_DIR/public"
setfacl -R -d -m u:www-data:rX "$APP_DIR/public"
mkdir -p "$RESPALDOS" && chown "$USUARIO:$USUARIO" "$RESPALDOS" && chmod 700 "$RESPALDOS"
# Si el código vino con llave SSH de root, el usuario del proyecto usa la misma para actualizar.
if [ -s /root/.ssh/authorized_keys ]; then
    install -d -m 700 -o "$USUARIO" -g "$USUARIO" "/home/$USUARIO/.ssh"
    install -m 600 -o "$USUARIO" -g "$USUARIO" /root/.ssh/authorized_keys "/home/$USUARIO/.ssh/authorized_keys"
fi

paso "Herramientas para PDF e imágenes (contar páginas, medir color, vista previa)"
# Si ya están instaladas no hace nada; en un servidor ya preparado solo agrega lo que falte.
apt-get install -y poppler-utils qpdf "php$PHP_VER-gd"
# Word, Excel, PowerPoint y Publisher a PDF, con fuentes compatibles con Arial y Calibri.
apt-get install -y --no-install-recommends libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui \
    libreoffice-draw-nogui fonts-liberation fonts-crosextra-carlito fonts-crosextra-caladea \
    libheif-examples libheif-plugin-libde265
php -m | grep -qi '^gd$' || { echo "PHP $PHP_VER no cargó la extensión gd."; exit 1; }

paso "PHP-FPM propio de $APP"
# ondemand: sin visitas no gasta memoria; así caben varios proyectos en el mismo VPS.
cat > "/etc/php/$PHP_VER/fpm/pool.d/$APP.conf" <<EOF
[$APP]
user = $USUARIO
group = $USUARIO
listen = /run/php/$APP.sock
listen.owner = www-data
listen.group = www-data
pm = ondemand
pm.max_children = 8
pm.process_idle_timeout = 30s
pm.max_requests = 500
EOF
# reload (no restart): toma el pool nuevo sin cortar las peticiones de los otros proyectos.
systemctl reload "php$PHP_VER-fpm"
for _ in 1 2 3 4 5 6 7 8 9 10; do [ -S "/run/php/$APP.sock" ] && break; sleep 1; done
[ -S "/run/php/$APP.sock" ] || { echo "PHP-FPM no creó /run/php/$APP.sock. Revisa: journalctl -u php$PHP_VER-fpm -n 30"; exit 1; }

paso "Nginx para $DOMINIO y *.$DOMINIO"
if [ -f "/etc/nginx/sites-available/$APP" ] && grep -q "managed by Certbot" "/etc/nginx/sites-available/$APP"; then
    aviso "Nginx de $APP ya tiene HTTPS de certbot; no lo sobrescribo."
else
    sed -e "s/__DOMINIO__/$DOMINIO/g" -e "s/__APP__/$APP/g" "$DEPLOY/nginx.conf.plantilla" > "/etc/nginx/sites-available/$APP"
fi
# "zz-": Nginx manda las visitas por IP o con dominios desconocidos al PRIMER sitio en orden alfabético.
# Así ese primer sitio sigue siendo el que ya existía (la gestoría) y no cambia su comportamiento.
rm -f "/etc/nginx/sites-enabled/$APP"
ln -sf "/etc/nginx/sites-available/$APP" "/etc/nginx/sites-enabled/zz-$APP"
nginx -t
systemctl reload nginx

paso "Cola de trabajos ($APP-cola, siempre encendida)"
sed -e "s#__PHP__#/usr/bin/php$PHP_VER#g" -e "s/__APP__/$APP/g" "$DEPLOY/cola.service" > "/etc/systemd/system/$APP-cola.service"
systemctl daemon-reload
systemctl enable "$APP-cola"

paso "Programador de tareas y respaldos (cron de $USUARIO)"
# Respaldos escalonados por proyecto para que no coincidan (entre 03:00 y 03:59 hora de México).
MINUTO=$(( $(printf '%s' "$APP" | cksum | cut -d' ' -f1) % 60 ))
crontab -u "$USUARIO" - <<EOF
# Tareas de Laravel: vencer trabajos que nadie recogió y borrar sus archivos.
* * * * * cd $APP_DIR && /usr/bin/php$PHP_VER artisan schedule:run >> /dev/null 2>&1
# Respaldo diario de la base de datos y el .env (09:MM UTC = 03:MM hora de México).
$MINUTO 9 * * * bash $DEPLOY/respaldo.sh >> $RESPALDOS/respaldo.log 2>&1
EOF

paso "Permisos para actualizar sin ser root"
cat > "/etc/sudoers.d/$APP" <<EOF
$USUARIO ALL=(root) NOPASSWD: /usr/bin/systemctl restart $APP-cola, /usr/bin/systemctl reload php$PHP_VER-fpm
EOF
chmod 440 "/etc/sudoers.d/$APP"
visudo -cf "/etc/sudoers.d/$APP" >/dev/null
echo "$PHP_VER" > "$DEPLOY/.php-version"
echo "$CORREO" > "$DEPLOY/.correo-https"
echo "$DOMINIO" > "$DEPLOY/.dominio"
chown "$USUARIO:$USUARIO" "$DEPLOY/.php-version" "$DEPLOY/.correo-https" "$DEPLOY/.dominio"

paso "Certificado HTTPS del dominio base"
bash "$DEPLOY/https.sh" "$APP" || aviso "Sin certificado todavía. Cuando el DNS apunte aquí: bash $DEPLOY/https.sh $APP"

paso "Listo: $APP"
cat <<EOF

Siguientes pasos (como $USUARIO):
  1. sudo -iu $USUARIO
  2. cd $APP_DIR && cp deploy/env.produccion.ejemplo .env && nano .env     # revisa dominio y nombre
  3. composer install --no-dev --optimize-autoloader                       # antes de key:generate
  4. php artisan key:generate
  5. bash deploy/actualizar.sh                                             # dependencias, migraciones, cachés
  6. php artisan user:create "Dueño" tu@correo.com --superadmin            # tu usuario de /admin

Por cada papelería (ver deploy/LEEME.md): registro DNS si hace falta, alta en /admin y, como root,
  bash $DEPLOY/https.sh $APP

Revisa que todo esté bien con:  bash deploy/revisar.sh
Proyectos en este servidor: $(ls /etc/nginx/sites-enabled | tr '\n' ' ')
EOF
