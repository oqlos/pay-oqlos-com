#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-plesk}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/oqlos.com}"
HTTPDOCS_DIR="/var/www/vhosts/oqlos.com/pay.oqlos.com"
APP_LIB_DIR="/var/www/vhosts/oqlos.com/pay-oqlos-com-app/lib"
PRIVATE_DIR="/var/www/vhosts/oqlos.com/pay-oqlos-com-private"
RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${HTTPDOCS_DIR} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR}"
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"

ssh -o BatchMode=yes "${PLESK_HOST}" bash -s -- "${VHOST_ROOT}" "${APP_LIB_DIR}" "${HTTPDOCS_DIR}" "${PRIVATE_DIR}" <<'EOF'
set -euo pipefail
VHOST_ROOT="$1"
APP_LIB_DIR="$2"
HTTPDOCS_DIR="$3"
PRIVATE_DIR="$4"
rm -f "${HTTPDOCS_DIR}/index.html"
OWNER_USER="$(stat -c '%U' "${VHOST_ROOT}/httpdocs" 2>/dev/null || stat -c '%U' "${HTTPDOCS_DIR}" 2>/dev/null || true)"
if [ -n "$OWNER_USER" ] && [ "$OWNER_USER" != "root" ]; then
  chown -R "${OWNER_USER}:psacln" "${APP_LIB_DIR}" "${PRIVATE_DIR}"
  chown -R "${OWNER_USER}:psacln" "${HTTPDOCS_DIR}"/*.php
fi
chmod 700 "${PRIVATE_DIR}"
[ -f "${PRIVATE_DIR}/channel.config.php" ] && chmod 600 "${PRIVATE_DIR}/channel.config.php"
[ -f "${PRIVATE_DIR}/channel.sqlite" ] && chmod 600 "${PRIVATE_DIR}/channel.sqlite"* || true
PHP_BIN=/opt/plesk/php/8.3/bin/php
for f in "${APP_LIB_DIR}"/*.php "${HTTPDOCS_DIR}"/*.php; do "$PHP_BIN" -l "$f"; done
EOF
RESOLVED_IP="$(dig +short @1.1.1.1 A "pay.oqlos.com" | tail -n1 || true)"
CURL_RESOLVE=()
if [ -n "$RESOLVED_IP" ]; then
  CURL_RESOLVE=(--resolve "pay.oqlos.com:443:$RESOLVED_IP")
fi
curl -4 "${CURL_RESOLVE[@]}" -fsS "https://pay.oqlos.com/api.php?op=healthz" >/dev/null
curl -4 "${CURL_RESOLVE[@]}" -fsS "https://pay.oqlos.com/api.php?op=openapi" | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['openapi']=='3.1.0'; assert '/api.php?op=orders/export.csv' in d.get('paths',{}); print('pay.oqlos.com openapi:', d['openapi'])"
UNAUTH_CSV="$(curl -4 "${CURL_RESOLVE[@]}" -s -o /dev/null -w '%{http_code}' "https://pay.oqlos.com/api.php?op=orders/export.csv")"
if [ "$UNAUTH_CSV" != "401" ]; then
  echo "Unexpected unauthenticated HTTP status for https://pay.oqlos.com/api.php?op=orders/export.csv: $UNAUTH_CSV (expected 401)" >&2
  exit 1
fi
UNAUTH_CODE="$(curl -4 "${CURL_RESOLVE[@]}" -s -o /dev/null -w '%{http_code}' "https://pay.oqlos.com/")"
if [ "$UNAUTH_CODE" != "401" ]; then
  echo "Unexpected unauthenticated HTTP status for https://pay.oqlos.com/: $UNAUTH_CODE (expected 401)" >&2
  exit 1
fi
echo "Synced and verified https://pay.oqlos.com/ (auth gate HTTP $UNAUTH_CODE)."
