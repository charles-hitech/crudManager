#!/usr/bin/env bash
# One-command setup.  Usage: ./setup.sh local            (dev, http://localhost:8000)
#                           ./setup.sh server <domain>   (production, e.g. app.example.com)
set -euo pipefail
cd "$(dirname "$0")"

MODE="${1:-local}"
DOMAIN="${2:-}"
ENVFILE=".env.docker"
command -v docker >/dev/null || { echo "Docker is not installed or not in PATH."; exit 1; }

rand() { head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c "${1:-24}"; }
setkv() { # setkv KEY VALUE  (add or replace in $ENVFILE)
  grep -v "^$1=" "$ENVFILE" > "$ENVFILE.tmp" || true
  echo "$1=$2" >> "$ENVFILE.tmp"; mv "$ENVFILE.tmp" "$ENVFILE"
}

case "$MODE" in
  local)
    [ -f "$ENVFILE" ] || : > "$ENVFILE"
    FILES=(-f docker-compose.yml)
    URL="http://localhost:8000"
    ;;
  server)
    [ -n "$DOMAIN" ] || { echo "Usage: ./setup.sh server <domain-or-ip>"; exit 1; }
    if [ ! -f "$ENVFILE" ]; then
      : > "$ENVFILE"
      setkv CRUD_DB_PASSWORD "$(rand 24)"
      setkv CRUD_DB_ROOT_PASSWORD "$(rand 24)"
      setkv CRUD_REVERB_APP_ID "$(date +%s)"
      setkv CRUD_REVERB_APP_KEY "$(rand 20)"
      setkv CRUD_REVERB_APP_SECRET "$(rand 32)"
      echo "Generated secrets in $ENVFILE (keep it safe, do not commit)."
    fi
    setkv CRUD_APP_ENV production
    setkv CRUD_APP_DEBUG false
    setkv CRUD_APP_URL "http://$DOMAIN:8000"
    setkv CRUD_REVERB_HOST "$DOMAIN"
    FILES=(-f docker-compose.yml -f docker-compose.prod.yml)
    URL="http://$DOMAIN:8000"
    ;;
  *) echo "Usage: ./setup.sh local | server <domain>"; exit 1 ;;
esac

docker compose --env-file "$ENVFILE" "${FILES[@]}" up --build -d

echo "Waiting for the app to become healthy..."
for _ in $(seq 1 90); do
  state=$(docker compose --env-file "$ENVFILE" "${FILES[@]}" ps --format '{{.Health}}' app 2>/dev/null || true)
  [ "$state" = "healthy" ] && { echo "Ready: $URL  (login admin@example.com / Admin@1234 - change it)"; exit 0; }
  sleep 4
done
echo "App not healthy yet. Check: docker compose --env-file $ENVFILE logs app"; exit 1
