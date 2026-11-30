#!/bin/sh
# Starts php-fpm (daemonized) and nginx in the foreground.
#   FPM_WORKERS   number of static FPM workers (default 8)
#   BENCH_PROBE   when 1, every request appends its peak memory and included
#                 file count to /var/log/bench-probe/probe.log (measurement
#                 pass only)
set -e
export FPM_WORKERS="${FPM_WORKERS:-8}"
if [ "${BENCH_PROBE:-0}" = "1" ]; then
    echo "auto_prepend_file = /bench/probe.php" > /usr/local/etc/php/conf.d/zzz-probe.ini
    mkdir -p /var/log/bench-probe
    : > /var/log/bench-probe/probe.log
    chown -R www-data:www-data /var/log/bench-probe
fi
if [ "$#" -gt 0 ]; then
    exec "$@"
fi
php-fpm
exec nginx -g 'daemon off;'
