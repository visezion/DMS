#!/bin/sh
set -eu

ROOT_DIR="/var/www/html"
RUNTIME_DIR="$ROOT_DIR/storage/runtime"
HEARTBEAT_FILE="$RUNTIME_DIR/queue-heartbeat"

mkdir -p "$RUNTIME_DIR"

# This container runs as root (it reads the root-only .env), so a log file it creates first (a new daily log) would be
# root-owned and php-fpm (uid 82) could no longer write it: every page would then fail. Give such files back once a minute.
give_back_storage() {
  if [ "$(id -u)" = "0" ]; then
    find "$ROOT_DIR/storage/logs" "$ROOT_DIR/storage/framework" "$RUNTIME_DIR" \( ! -user 82 -o ! -group 82 \) -exec chown 82:82 {} + 2>/dev/null || true
  fi
}

(
  tick=0
  while :; do
    date -u +%s > "$HEARTBEAT_FILE"
    if [ $((tick % 6)) -eq 0 ]; then give_back_storage; fi
    tick=$((tick + 1))
    sleep 10
  done
) &
HEARTBEAT_PID=$!

WORKER_PID=0

cleanup() {
  kill "$HEARTBEAT_PID" >/dev/null 2>&1 || true
}

on_terminate() {
  if [ "$WORKER_PID" -gt 1 ]; then
    kill "$WORKER_PID" >/dev/null 2>&1 || true
    wait "$WORKER_PID" >/dev/null 2>&1 || true
  fi
  exit 0
}

trap cleanup EXIT
trap on_terminate INT TERM

cd "$ROOT_DIR"
QUEUES="${DMS_WORKER_QUEUES:-default,health_compute,horizon}"
php artisan queue:work redis --queue="$QUEUES" --sleep=1 --tries=3 --timeout=120 &
WORKER_PID=$!
wait "$WORKER_PID"
