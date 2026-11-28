#!/usr/bin/env bash
# Certificado HTTPS del dominio base y de cada papelería activa (su subdominio).
# Ejecútalo como root después de dar de alta, desactivar o cambiar el subdominio de una papelería:
#   bash /var/www/impresiones/deploy/https.sh
#
# Un solo certificado (nombre = el del proyecto) con todos los subdominios. Solo incluye los que ya
# apuntan a este servidor en el DNS; los demás los avisa para que los agregues en Hostinger.
# Los dominios propios de una papelería todavía no se sirven en producción (solo subdominios).
set -euo pipefail

DEPLOY="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(dirname "$DEPLOY")"
APP="${1:-$(basename "$APP_DIR")}"

[ "$(id -u)" -eq 0 ] || { echo "Ejecuta como root (los certificados son del servidor)."; exit 1; }
DOMINIO="$(cat "$DEPLOY/.dominio" 2>/dev/null)" || { echo "Falta $DEPLOY/.dominio: corre primero instalar.sh."; exit 1; }
CORREO="$(cat "$DEPLOY/.correo-https" 2>/dev/null)" || { echo "Falta $DEPLOY/.correo-https: corre primero instalar.sh."; exit 1; }
BASE="$APP_DIR/database/database.sqlite"

NOMBRES=("$DOMINIO")
if [ -s "$BASE" ]; then
    while IFS= read -r sub; do
        [ -n "$sub" ] && NOMBRES+=("$sub.$DOMINIO")
    done < <(sqlite3 "$BASE" "select subdomain from businesses where is_active = 1 order by subdomain")
fi

IP_SERVIDOR="$(curl -fsSL https://api.ipify.org || true)"
[ -n "$IP_SERVIDOR" ] || { echo "No pude saber la IP pública de este servidor."; exit 1; }

LISTOS=()
for nombre in "${NOMBRES[@]}"; do
    ip="$(dig +short "$nombre" A | tail -n1)"
    if [ "$ip" = "$IP_SERVIDOR" ]; then
        LISTOS+=("$nombre")
    else
        echo "[!] $nombre apunta a '${ip:-nada}', no a $IP_SERVIDOR: lo dejo fuera del certificado."
    fi
done

[ "${#LISTOS[@]}" -gt 0 ] || { echo "Ningún nombre apunta todavía a este servidor. Revisa el DNS en Hostinger."; exit 1; }
[ "${LISTOS[0]}" = "$DOMINIO" ] || { echo "El dominio base $DOMINIO no apunta aquí; sin él no saco el certificado."; exit 1; }

ARGS=()
for nombre in "${LISTOS[@]}"; do ARGS+=(-d "$nombre"); done

echo "==> Certificado '$APP' para: ${LISTOS[*]}"
certbot --nginx --cert-name "$APP" "${ARGS[@]}" --redirect --agree-tos -m "$CORREO" --non-interactive
echo "==> Listo. Renovación automática a cargo de certbot (systemctl list-timers | grep certbot)."
