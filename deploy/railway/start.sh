#!/usr/bin/env bash
# Starts Proofhound in one container (Railway or any Docker host):
#   1. first boot: fills the empty volume at /app/data with the seed database from the image
#   2. writes /app/.env from the service variables (secrets never live in the image)
#   3. runs the agent loop once a minute in the background (scans, alerts, robots, scheduled agents)
#   4. keeps the volume small: automatic reports drop their raw API responses after RAW_KEEP_DAYS (default 5),
#      sooner when the data folder passes VOLUME_WARN_MB, and the loop pauses past VOLUME_LIMIT_MB
#   5. runs the real-time worker on the CoinGecko WebSocket (Node), restarted when it stops; STREAM=0 turns it off
#   6. points the Telegram bot's webhook at this server, then runs Apache in the foreground on $PORT
set -u

APP="${APP_DIR:-/app}"
DATA=$APP/data
SEED=$APP/deploy/railway/seed
PORT="${PORT:-8080}"
LIMIT_MB="${VOLUME_LIMIT_MB:-470}"
WARN_MB="${VOLUME_WARN_MB:-400}"
KEEP_DAYS="${RAW_KEEP_DAYS:-5}"
log() { echo "[start $(date -u +%H:%M:%S)] $*"; }

# 1. Seed the volume once.
mkdir -p "$DATA"
if [ ! -s "$DATA/proofhound.sqlite" ] && [ -f "$SEED/proofhound.sqlite.xz" ]; then
  log "empty volume: loading the seed database"
  xz -dc "$SEED/proofhound.sqlite.xz" > "$DATA/proofhound.sqlite.tmp" && mv "$DATA/proofhound.sqlite.tmp" "$DATA/proofhound.sqlite"
fi
if [ "$(id -u)" -eq 0 ]; then chown -R www-data:www-data "$DATA"; fi

# 2. Settings: every name in .env.example that is set as a service variable, written where the app reads it.
if [ -z "${APP_URL:-}" ] && [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then
  APP_URL="https://$RAILWAY_PUBLIC_DOMAIN"
fi
: > "$APP/.env"
for k in $(sed -n 's/^#\{0,1\} \{0,1\}\([A-Z][A-Z0-9_]*\)=.*/\1/p' "$APP/.env.example" | sort -u); do
  if [ -n "${!k:-}" ]; then
    printf '%s=%s\n' "$k" "${!k}" >> "$APP/.env"
  fi
done
# The loop below is the scheduler, so page visits never start agent work.
printf 'APP_ENV=production\nPH_SCHEDULER=1\n' >> "$APP/.env"
# The real-time worker talks to this server with CRON_SECRET. When none is set, one is made for this container;
# it never leaves the container.
if ! grep -q '^CRON_SECRET=.\{16,\}' "$APP/.env"; then
  printf 'CRON_SECRET=%s\n' "$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')" >> "$APP/.env"
fi
if [ "$(id -u)" -eq 0 ]; then chown root:www-data "$APP/.env"; fi
chmod 640 "$APP/.env"
log "settings written ($(grep -c . "$APP/.env") names), APP_URL=${APP_URL:-<from request>}"

as_www() { if [ "$(id -u)" -eq 0 ]; then runuser -u www-data -- "$@"; else "$@"; fi; }
used_mb() { du -sm "$DATA" 2>/dev/null | cut -f1; }

# 2b. A full volume stops every write (rate limits, caches, receipts, reports). Before anything else opens the
#     database, a volume past VOLUME_WARN_MB gets a compact copy of it, built on the container's own disk:
#     old reports stored compressed, old raw responses of automatic reports removed. COMPACT_DB=1 forces it.
mb="$(used_mb)"
if [ "${mb:-0}" -ge "$WARN_MB" ] || [ "${COMPACT_DB:-0}" = "1" ]; then
  log "data folder uses ${mb} MB: compacting the database"
  as_www timeout 600 php "$APP/bin/proofhound.php" compact /tmp 2>&1 | tail -n 3 | sed 's/^/[compact] /'
  log "data folder now uses $(used_mb) MB"
fi

# 3. The agent loop: one fresh PHP process a minute, so a stuck run never blocks the next one for long.
(
  sleep 25
  while true; do
    mb="$(used_mb)"
    if [ "${mb:-0}" -ge "$LIMIT_MB" ]; then
      log "agent loop paused: data folder uses ${mb} MB of ${LIMIT_MB}"
    else
      as_www timeout 900 php "$APP/bin/proofhound.php" cron > /dev/null 2>> "$DATA/loop-err.log"
    fi
    now="$(date +%s)"
    sleep $(( 60 - now % 60 + 2 ))
  done
) &

# 3b. Real-time alerts: the CoinGecko WebSocket worker streams the price and liquidity of every followed token and
#     tells the app within seconds when one moves past its alert line. Restarted when it stops.
if [ "${STREAM:-1}" != "0" ] && command -v node >/dev/null 2>&1; then
  (
    sleep 30
    while true; do
      if [ -f /tmp/stream.log ] && [ "$(stat -c %s /tmp/stream.log)" -gt 2000000 ]; then : > /tmp/stream.log; fi
      as_www env STREAM_APP_URL="http://127.0.0.1:${PORT}" node "$APP/bin/stream.mjs" >> /tmp/stream.log 2>&1
      code=$?
      log "stream worker stopped (exit $code), restarting in 30 s; its last lines:"
      tail -n 3 /tmp/stream.log | cut -c1-200 | sed 's/^/[stream] /'
      sleep 30
    done
  ) &
  log "real-time stream worker on, Node $(node --version)"
else
  log "real-time stream worker off"
fi

# 4. Housekeeping once an hour.
(
  sleep 240
  while true; do
    days="$KEEP_DAYS"
    if [ "$(used_mb)" -ge "$WARN_MB" ]; then days=1; fi
    as_www php "$APP/bin/proofhound.php" prune "$days" 2>&1 | sed 's/^/[prune] /'
    for f in "$DATA/php-error.log" "$DATA/loop-err.log"; do
      # New PHP errors also go to the service log, so `railway logs` shows them without a shell.
      if [ -n "$(find "$f" -mmin -61 2>/dev/null)" ]; then
        tail -n 15 "$f" | cut -c1-300 | sed "s/^/[$(basename "$f" .log)] /"
      fi
      if [ -f "$f" ] && [ "$(stat -c %s "$f")" -gt 5000000 ]; then
        tail -c 1000000 "$f" > "$f.tmp" && cat "$f.tmp" > "$f" && rm -f "$f.tmp"
      fi
    done
    log "data folder: $(used_mb) MB of ${LIMIT_MB}"
    sleep 3600
  done
) &

# 5a. Telegram: point the bot's webhook at this server once Apache answers.
if [ -n "${TELEGRAM_BOT_TOKEN:-}" ] && [ -n "${APP_URL:-}" ]; then
  (
    sleep 15
    as_www php "$APP/bin/proofhound.php" telegram-webhook "$APP_URL" 2>&1 | grep -o '"ok":[a-z]*' | head -1 | sed 's/^/[telegram webhook] /'
  ) &
fi

# 5b. Apache on $PORT, in the foreground.
if [ -w /etc/apache2/ports.conf ]; then
  sed -ri "s/^Listen [0-9]+$/Listen ${PORT}/" /etc/apache2/ports.conf
  sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
  # mod_php needs the prefork MPM, and Apache refuses to start with two MPMs loaded.
  for m in mpm_event mpm_worker; do
    rm -f "/etc/apache2/mods-enabled/$m.load" "/etc/apache2/mods-enabled/$m.conf"
  done
  if [ ! -e /etc/apache2/mods-enabled/mpm_prefork.load ]; then
    a2enmod -q mpm_prefork
  fi
  apache2ctl -t 2>&1 | sed 's/^/[apache config] /'
fi
log "Apache on port $PORT"
exec apache2-foreground
