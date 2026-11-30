#!/usr/bin/env bash
# Checks every route templates/skeleton ships, on an installed copy.
# usage: check-skeleton.sh APP_DIR PORT   (uses PORT and PORT+1, PORT+2)
set -u
APP="$1"; PORT="$2"
. "$(dirname "$0")/lib.sh"

echo "skeleton: development server (php taphra serve)"
serve "$PORT"
BASE="http://127.0.0.1:$PORT"

req GET /
expect_status 200
expect_type text/html
expect_body '<title>Welcome</title>'
expect_body '<h1>Welcome to skeleton</h1>'
expect_header 'x-content-type-options: nosniff'
expect_header 'x-frame-options: SAMEORIGIN'

req HEAD /
expect_status 200

req GET /health
expect_status 200
expect_type application/json
expect_json '$j["status"]' "'ok'"

# Declared GET only.
req POST /health
expect_405 GET
req DELETE /health
expect_405 GET

# The /controller/action convention reaches public actions only.
req GET /home/index
expect_status 200
req GET /home/csrf
expect_status 404
req GET /home/beforeAction
expect_status 404
req GET /home/redirect
expect_status 404
# The base controller is never dispatched.
req GET /app/index
expect_status_in "404 500"
expect_no_body 'Your Taphra app is running'

req GET /no-such-page
expect_status 404
expect_type text/html

# Strict routing (app.routing.strict, on in app.yml): POST and PUT reach an
# action only through a route of their own method, so these get a 405 before
# the CSRF check (AppController checks the token on the POST routes an app adds).
req POST / -d 'x=1'
expect_405 GET
req POST /home/index -H 'X-CSRF-Token: forged' -d 'x=1'
expect_405 GET
req PUT /home/index
expect_405 GET

stop_servers

echo "skeleton: production mode (APP_ENV unset)"
serve_router "$((PORT + 1))" "$(cd "$APP" && php -r 'require "vendor/autoload.php"; echo Taphra\Console\Commands\ServeCommand::routerScript();')" APP_ENV=
BASE="http://127.0.0.1:$((PORT + 1))"
req GET /
expect_status 200
expect_body 'Welcome to skeleton'
req GET /no-such-page
expect_status 404
expect_body '404: Page Not Found'
expect_no_body 'Whoops'
expect_no_body 'Missing controller'
req POST /health
expect_405 GET
expect_no_body 'Whoops'
stop_servers

echo "skeleton: production after php taphra optimize"
out=$(cd "$APP" && php taphra optimize 2>&1)
if printf '%s' "$out" | grep -q 'Optimization complete'; then ok "php taphra optimize"; else fail "optimize: $out"; fi
serve_router "$((PORT + 3))" "$(cd "$APP" && php -r 'require "vendor/autoload.php"; echo Taphra\Console\Commands\ServeCommand::routerScript();')" APP_ENV=prod
BASE="http://127.0.0.1:$((PORT + 3))"
req GET /
expect_status 200
expect_body 'Welcome to skeleton'
req GET /health
expect_status 200
expect_type application/json
req POST /health
expect_405 GET
req GET /home/csrf
expect_status 404
stop_servers
(cd "$APP" && php taphra optimize:clear > /dev/null 2>&1)

echo "skeleton: app/Static/frankenphp-worker.php without FrankenPHP"
serve_router "$((PORT + 2))" app/Static/frankenphp-worker.php APP_ENV=prod
BASE="http://127.0.0.1:$((PORT + 2))"
req GET /
expect_status 200
expect_body 'Welcome to skeleton'
req GET /health
expect_status 200
expect_json '$j["status"]' "'ok'"
req GET /no-such-page
expect_status 404
stop_servers

echo "skeleton: command line"
out=$(cd "$APP" && php taphra route:list 2>&1)
if printf '%s' "$out" | grep -q 'health/index'; then ok "route:list lists GET /health"; else fail "route:list: $out"; fi
if grep -qE '^APP_SECRET_KEY=[0-9a-f]{64}$' "$APP/.env"; then ok ".env has a generated APP_SECRET_KEY"; else fail ".env: $(cat "$APP/.env" 2>&1)"; fi
out=$(cd "$APP" && php -r 'require "app/Static/indexcommon.php"; echo strlen(getenv("APP_SECRET_KEY"));' 2>&1)
if [ "$out" = "64" ]; then ok "app/bootstrap.php loads .env"; else fail "APP_SECRET_KEY from .env: $out"; fi

summary skeleton
