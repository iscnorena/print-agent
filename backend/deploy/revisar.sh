#!/usr/bin/env bash
# Revisión rápida de ESTE proyecto: servicios, plataforma, papelerías, API del agente, tareas y respaldos.
APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP="$(basename "$APP_DIR")"
cd "$APP_DIR" || exit 1
PHP_VER="$(cat deploy/.php-version 2>/dev/null || echo 8.4)"
URL="$(grep '^APP_URL=' .env | cut -d= -f2-)"
BASE_DOMINIO="$(grep '^APP_BASE_DOMAIN=' .env | cut -d= -f2-)"
BASE="database/database.sqlite"

ok()  { echo -e "  \033[32m✔\033[0m $*"; }
mal() { echo -e "  \033[31m✘\033[0m $*"; }
rev() { if eval "$2" >/dev/null 2>&1; then ok "$1"; else mal "$1"; fi; }

echo "Proyecto: $APP ($APP_DIR)"
command -v sqlite3 >/dev/null || { mal "Falta el comando sqlite3 (apt install sqlite3): sin él no puedo revisar la base"; }
echo "Servicios"
rev "Nginx activo" "systemctl is-active --quiet nginx"
rev "PHP $PHP_VER activo" "systemctl is-active --quiet php$PHP_VER-fpm"
rev "PHP-FPM propio ($APP.sock)" "[ -S /run/php/$APP.sock ]"
rev "Cola de trabajos activa ($APP-cola)" "systemctl is-active --quiet $APP-cola"
rev "Programador en cron" "{ [ \"\$(id -u)\" -eq 0 ] && crontab -l -u $APP || crontab -l; } | grep -q schedule:run"
rev "Herramientas de PDF (poppler-utils)" "command -v pdftoppm && command -v pdfinfo"
rev "qpdf (unir, separar y girar PDF en el mostrador)" "command -v qpdf"
rev "Extensión gd de PHP (vista previa y fotos)" "/usr/bin/php$PHP_VER -m | grep -qi '^gd$'"
rev "LibreOffice (Word, Excel, PowerPoint y Publisher a PDF)" "command -v soffice"
rev "libheif (fotos HEIC de iPhone)" "command -v heif-convert"

echo "Plataforma ($URL)"
rev "Salud de Laravel (/up)" "curl -fsS -o /dev/null $URL/up"
rev "HTTPS válido" "curl -fsS -o /dev/null https://${URL#https://}/up"
rev "Login de superadmin" "curl -fsS -o /dev/null $URL/login"
rev "API del agente pide token (401)" "[ \"\$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' $URL/api/agent/jobs/next)\" = 401 ]"
rev "El .env no es público" "! curl -fsS -o /dev/null $URL/.env"

echo "Papelerías (página de clientes con HTTPS)"
SUBS="$(sqlite3 "$BASE" "select subdomain from businesses where is_active = 1 order by subdomain" 2>/dev/null)"
if [ -z "$SUBS" ]; then
    mal "Aún no hay papelerías activas (créalas en $URL/admin)"
else
    for sub in $SUBS; do
        rev "$sub.$BASE_DOMINIO/subir" "curl -fsS -o /dev/null https://$sub.$BASE_DOMINIO/subir"
    done
    echo "    Si alguna sale con ✘: revisa su registro DNS y, como root, bash deploy/https.sh"
fi

echo "Configuración"
rev "APP_ENV=production" "grep -q '^APP_ENV=production' .env"
rev "APP_DEBUG=false" "grep -q '^APP_DEBUG=false' .env"
rev "Hay un superadmin" "[ \"\$(sqlite3 $BASE \"select count(*) from users where role = 'superadmin'\")\" -gt 0 ]"

echo "Impresoras (último aviso de vida de su agente, UTC)"
sqlite3 -separator ' · ' "$BASE" "select p.name, coalesce(p.last_seen_at, 'nunca') from printers p order by p.name" 2>/dev/null | sed 's/^/  /'

echo "Tareas y respaldos"
ULTIMO="$(ls -t /var/backups/"$APP"/base-*.sqlite.gz 2>/dev/null | head -n1)"
if [ -n "$ULTIMO" ]; then ok "Último respaldo: $(basename "$ULTIMO")"; else mal "Aún no hay respaldos (el primero se hace de madrugada; puedes probar con: bash deploy/respaldo.sh)"; fi

echo "Trabajos fallidos en la cola: $(sqlite3 "$BASE" 'select count(*) from failed_jobs' 2>/dev/null)"

echo "Memoria del servidor (todos los proyectos)"
free -h | sed 's/^/  /'
