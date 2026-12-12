#!/usr/bin/env bash
# Aplica una versión nueva del código en el servidor. Lo ejecuta subir.sh al final,
# o a mano como el usuario del proyecto:  bash deploy/actualizar.sh
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP="$(basename "$APP_DIR")"
cd "$APP_DIR"
PHP_VER="$(cat deploy/.php-version 2>/dev/null || echo 8.4)"
PHP="/usr/bin/php$PHP_VER"

[ -f .env ] || { echo "Falta el .env. Cópialo de deploy/env.produccion.ejemplo y llénalo."; exit 1; }
grep -q '^APP_KEY=base64:' .env || { echo "Falta APP_KEY. Ejecuta: php artisan key:generate"; exit 1; }
# El bot de WhatsApp lee PDFs y arma imágenes: sin estas herramientas no puede cotizar.
if ! command -v pdftoppm >/dev/null || ! command -v qpdf >/dev/null || ! command -v soffice >/dev/null || ! command -v heif-convert >/dev/null || ! $PHP -r 'exit(extension_loaded("gd") ? 0 : 1);'; then
    echo "Faltan poppler-utils, qpdf, LibreOffice, libheif (fotos HEIC) o la extensión gd de PHP. Como root, una sola vez:"
    echo "  apt-get install -y --no-install-recommends poppler-utils qpdf php$PHP_VER-gd libreoffice-writer-nogui libreoffice-calc-nogui libreoffice-impress-nogui libreoffice-draw-nogui fonts-liberation fonts-crosextra-carlito fonts-crosextra-caladea libheif-examples libheif-plugin-libde265 && systemctl reload php$PHP_VER-fpm"
    exit 1
fi

echo "==> Modo mantenimiento"
$PHP artisan down --retry=15 || true

echo "==> Dependencias"
composer install --no-dev --optimize-autoloader --no-interaction --no-progress

echo "==> Base de datos"
[ -f database/database.sqlite ] || touch database/database.sqlite
chmod 600 database/database.sqlite
$PHP artisan migrate --force
# Sin db:seed: el seeder es solo para desarrollo. Negocios, impresoras y usuarios se dan de alta
# con /admin y los comandos business:create, printer:create y user:create.

echo "==> Cachés (configuración, rutas, vistas)"
$PHP artisan optimize:clear
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache

echo "==> Reiniciando cola y PHP (toman el código y el .env nuevos)"
$PHP artisan queue:restart
sudo /usr/bin/systemctl restart "$APP-cola"
sudo /usr/bin/systemctl reload "php$PHP_VER-fpm"

$PHP artisan up
echo "==> Listo. Versión aplicada."
