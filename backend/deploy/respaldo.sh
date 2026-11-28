#!/usr/bin/env bash
# Respaldo diario de ESTE proyecto: base de datos SQLite (copia consistente aunque la app esté en uso) y el .env.
# Los PDF de los trabajos no se respaldan: son temporales y se borran solos al vencer.
# Se guardan 14 días en /var/backups/NOMBRE (solo el usuario del proyecto puede leerlos).
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
APP="$(basename "$APP_DIR")"
DESTINO="/var/backups/$APP"
FECHA="$(date -u +%Y-%m-%d_%H%M)"
umask 077

sqlite3 "$APP_DIR/database/database.sqlite" ".backup '$DESTINO/base-$FECHA.sqlite'"
gzip -f "$DESTINO/base-$FECHA.sqlite"
cp "$APP_DIR/.env" "$DESTINO/env-$FECHA"

find "$DESTINO" -name 'base-*.sqlite.gz' -mtime +14 -delete
find "$DESTINO" -name 'env-*' -mtime +14 -delete

echo "$(date -u '+%F %T') respaldo de $APP listo: base-$FECHA.sqlite.gz"
