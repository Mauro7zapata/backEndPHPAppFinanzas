#!/usr/bin/env bash
# Despliega origin/dev en el ambiente DEV de Hostinger. NO sirve para PRD (la carpeta está fija a propósito).
#   bash scripts/desplegar-dev.sh            -> copia de respaldo, sube y verifica
#   bash scripts/desplegar-dev.sh --simular  -> solo muestra qué cambiaría
# Requiere scripts/desplegar-dev.local (fuera de git) con: SSH_DESTINO, SSH_PUERTO, SSH_CLAVE, SITIO.
# No borra archivos del servidor, no toca config.local.php y no ejecuta migraciones SQL.
set -euo pipefail
cd "$(dirname "$0")/.."
source scripts/desplegar-dev.local
CARPETA="domains/$SITIO/public_html/DEV/BackEnd_PresupuestosApp"
URL="https://$SITIO/DEV/BackEnd_PresupuestosApp/AppFinanzas"
remoto() { ssh -i "$SSH_CLAVE" -o IdentitiesOnly=yes -o BatchMode=yes -p "$SSH_PUERTO" "$SSH_DESTINO" "$@"; }

git fetch -q origin dev
COMMIT=$(git rev-parse origin/dev)
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
git -c core.autocrlf=false archive "$COMMIT" .htaccess AppFinanzas MCP sql tests README.md CHANGELOG.md AMBIENTES.md | tar -x -C "$TMP"
if find "$TMP" -name '*.local.php' | grep -q .; then echo "ERROR: hay un archivo de configuración local en git"; exit 1; fi
while IFS= read -r f; do php -l "$f" >/dev/null || { echo "ERROR de sintaxis: $f"; exit 1; }; done < <(find "$TMP" -name '*.php')
(cd "$TMP" && php tests/run.php | tail -1)
(cd "$TMP" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sed 's/ \*/  /') > "$TMP.sha"
trap 'rm -rf "$TMP" "$TMP.sha"' EXIT

echo "Commit: ${COMMIT:0:7}. Archivos que cambian en DEV:"
remoto "cd '$CARPETA' && sha256sum -c - 2>/dev/null | grep -v ': OK$' || true" < "$TMP.sha"
[ "${1:-}" = "--simular" ] && exit 0

remoto "set -e; umask 077; mkdir -p ~/copias-dev; b=~/copias-dev/codigo_\$(date +%Y%m%d_%H%M%S).tar.gz; tar -czf \"\$b\" --exclude='*.local.php' -C '$CARPETA' .; echo \"Respaldo: \$b\""
tar -cz -C "$TMP" . | remoto "umask 022; tar -xz --no-same-permissions --no-overwrite-dir -C '$CARPETA'"
remoto "cd '$CARPETA' && sha256sum -c --quiet -" < "$TMP.sha"
CODIGO=$(curl -s -o /dev/null -w '%{http_code}' "$URL/Estados.php")
[ "$CODIGO" = 401 ] || { echo "ERROR: Estados.php respondió $CODIGO (se esperaba 401 sin sesión)"; exit 1; }
echo "LISTO: DEV quedó igual a ${COMMIT:0:7}"
# Lo que no es la API debe quedar cerrado desde internet (ver .htaccess de la raíz).
for p in README.md sql/ tests/run.php MCP/lib/acceso.php MCP/config.mcp.local.php; do
  c=$(curl -s -o /dev/null -w '%{http_code}' "https://$SITIO/DEV/BackEnd_PresupuestosApp/$p")
  [ "$c" = 403 ] || echo "AVISO: $p respondió $c (se esperaba 403)"
done
