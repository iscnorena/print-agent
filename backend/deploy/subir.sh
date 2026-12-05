#!/usr/bin/env bash
# Sube el backend al servidor y aplica la actualización. Se ejecuta en WSL, dentro del repo:
#
#   bash backend/deploy/subir.sh 179.236.87.145 --primera   # primera vez (como root; luego instalar.sh)
#   bash backend/deploy/subir.sh 179.236.87.145             # actualizaciones (como el usuario del proyecto)
#
# Sube lo que está en el último commit (git archive), no los cambios sin guardar: así el servidor
# siempre tiene una versión que existe en git. Por omisión exige estar en main y sin cambios pendientes.
#
# Para entrar al VPS usa ssh.exe/scp.exe de Windows, que tienen tu llave "vps-hostinger"
# (la misma con la que subes la gestoría y el directorio).
#
# Nunca sube: .env, la base de datos, storage, vendor ni pruebas. En el servidor se conservan
# su propio .env, su base de datos y sus archivos de storage.
set -euo pipefail

uso() { sed -n '2,6p' "$0" | sed 's/^# \{0,1\}//'; exit 1; }

SERVIDOR=""
APP="impresiones"
PRIMERA=0
FORZAR=0
SOLO_PAQUETE=0
while [ $# -gt 0 ]; do
    case "$1" in
        --primera) PRIMERA=1 ;;
        --forzar) FORZAR=1 ;;
        --app) APP="${2:?Falta el nombre después de --app}"; shift ;;
        --solo-paquete) SOLO_PAQUETE=1 ;;   # arma el paquete y lo describe, sin conectarse
        -h|--help) uso ;;
        -*) echo "Opción desconocida: $1"; uso ;;
        *) SERVIDOR="$1" ;;
    esac
    shift
done
[ -n "$SERVIDOR" ] || [ "$SOLO_PAQUETE" -eq 1 ] || uso
[[ "$APP" =~ ^[a-z][a-z0-9-]{1,30}$ ]] || { echo "Nombre de proyecto inválido: $APP"; exit 1; }

RAIZ="$(git -C "$(dirname "$0")" rev-parse --show-toplevel)"
RAMA="$(git -C "$RAIZ" branch --show-current)"
if [ "$FORZAR" -eq 0 ]; then
    [ "$RAMA" = "main" ] || { echo "Estás en la rama '$RAMA'. Sube desde main (o usa --forzar)."; exit 1; }
    [ -z "$(git -C "$RAIZ" status --porcelain)" ] || { echo "Hay cambios sin commit; no se subirían. Haz commit (o usa --forzar)."; exit 1; }
fi
VERSION="$(git -C "$RAIZ" log -1 --format='%h %s')"

# El paquete va en la carpeta temporal de Windows para que scp.exe lo encuentre.
TEMP_WIN="$(cd /mnt/c && cmd.exe /c 'echo %TEMP%' 2>/dev/null | tr -d '\r')"
PAQUETE="$(wslpath -u "$TEMP_WIN")/$APP-codigo.tar.gz"

echo -e "\033[1;32m==> Empaquetando $APP: $VERSION ($RAMA)\033[0m"
TAR="${PAQUETE%.gz}"
git -C "$RAIZ" archive --format=tar -o "$TAR" HEAD:backend -- . \
    ':(exclude)tests' ':(exclude).claude' ':(exclude)AGENTS.md' ':(exclude)CLAUDE.md' ':(exclude)boost.json'
# El agente de impresión va en agent-package/: el mostrador lo ofrece para descargar y los
# agentes se actualizan desde ahí.
git -C "$RAIZ" archive --format=tar --prefix=agent-package/ -o "$TAR.agente" HEAD:agent -- . ':(exclude)tests'
tar -Af "$TAR" "$TAR.agente"
rm -f "$TAR.agente"
gzip -f "$TAR"
echo "    Paquete: $(du -h "$PAQUETE" | cut -f1)"

if [ "$SOLO_PAQUETE" -eq 1 ]; then
    tar -tzf "$PAQUETE" | sed 's#/.*##' | sort -u | sed 's/^/    /'
    rm -f "$PAQUETE"
    exit 0
fi

if [ "$PRIMERA" -eq 1 ]; then USUARIO=root; else USUARIO="$APP"; fi
DESTINO="/var/www/$APP"

echo -e "\033[1;32m==> Copiando al servidor ($USUARIO@$SERVIDOR)\033[0m"
scp.exe "$(wslpath -w "$PAQUETE")" "$USUARIO@$SERVIDOR:/tmp/$APP-codigo.tar.gz" \
    || { echo "No se pudo copiar el paquete (revisa la IP, el usuario y tu llave SSH)."; exit 1; }
rm -f "$PAQUETE"

# Se extrae sin tocar .env, la base de datos ni storage del servidor.
REMOTO="set -e
mkdir -p $DESTINO
rm -rf $DESTINO/agent-package
tar -xzf /tmp/$APP-codigo.tar.gz -C $DESTINO
rm /tmp/$APP-codigo.tar.gz
cd $DESTINO
mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache"
if [ "$PRIMERA" -eq 1 ]; then
    REMOTO+="
if id $APP >/dev/null 2>&1; then chown -R $APP:$APP $DESTINO; fi
echo 'Código copiado. Ahora entra al servidor (ssh root@$SERVIDOR) y ejecuta:'
echo '  bash $DESTINO/deploy/instalar.sh $APP impresiones.allsytems.tech TU_CORREO'"
else
    REMOTO+="
bash deploy/actualizar.sh"
fi

echo -e "\033[1;32m==> Aplicando en el servidor\033[0m"
# En base64 para que ninguna comilla o salto de línea se pierda entre WSL, Windows y el servidor.
B64="$(printf '%s\n' "$REMOTO" | base64 -w0)"
ssh.exe "$USUARIO@$SERVIDOR" "echo $B64 | base64 -d | bash" \
    || { echo "Falló la actualización en el servidor. Revisa el mensaje de arriba."; exit 1; }

echo -e "\033[1;32m==> Listo: $VERSION\033[0m"
