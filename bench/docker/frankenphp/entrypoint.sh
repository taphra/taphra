#!/bin/sh
# Starts the app in FrankenPHP worker mode on :8080.
#   WORKERS   PHP worker threads (default: FPM_WORKERS, else 8), the same count as the php-fpm pool.
# An app with its own start command (Laravel Octane) puts it in /app/bench-start;
# every other app is started from /app/Caddyfile.bench.
set -e
export WORKERS="${WORKERS:-${FPM_WORKERS:-8}}"
if [ -x /app/bench-start ]; then
    exec /app/bench-start
fi
exec frankenphp run --config /app/Caddyfile.bench --adapter caddyfile
