#!/usr/bin/env bash
# Checks every route templates/api-starter ships, on an installed copy.
# usage: check-api-starter.sh APP_DIR PORT   (uses PORT to PORT+2)
set -u
APP="$1"; PORT="$2"
. "$(dirname "$0")/lib.sh"

echo "api-starter: setup"
if grep -qE '^JWT_SECRET=[0-9a-f]{64}$' "$APP/.env"; then ok "create-project wrote JWT_SECRET to .env"; else fail ".env: $(cat "$APP/.env")"; fi
out=$(cd "$APP" && php taphra migrate 2>&1)
if printf '%s' "$out" | grep -qE 'performed|Nothing to migrate|No pending'; then ok "php taphra migrate"; else fail "migrate: $out"; fi

# The rate limits count in the file cache: start each part from zero.
clear_limits() { (cd "$APP" && php taphra cache:clear > /dev/null 2>&1); }

echo "api-starter: development server"
clear_limits
serve "$PORT"
BASE="http://127.0.0.1:$PORT"
J=(-H 'Content-Type: application/json')

req GET /
expect_status 200
expect_type application/json
expect_json '$j' '{"name":"api-starter","status":"ok"}'
req GET /health
expect_status 200
expect_json '$j["status"]' "'ok'"
expect_header 'x-content-type-options: nosniff'

# Sign up, log in.
EMAIL="ada$RANDOM@example.com"
req POST /api/auth/register "${J[@]}" -d "{\"name\":\"Ada\",\"email\":\"$EMAIL\",\"password\":\"correct horse\"}"
expect_status 201
expect_header 'location: /api/auth/me'
expect_json '$j["user"]["name"]' "'Ada'"
expect_json 'isset($j["user"]["password"])' "false"
TOKEN=$(json_get '$j["token"]')
req POST /api/auth/register "${J[@]}" -d "{\"name\":\"Ada\",\"email\":\"$EMAIL\",\"password\":\"correct horse\"}"
expect_status 409
expect_type application/problem+json
req POST /api/auth/register "${J[@]}" -d '{"name":"A","email":"not-an-email","password":"short"}'
expect_status 422
expect_json 'array_keys($j["errors"])' '["name","email","password"]'
# A JSON number or a list is not a password, whatever its size.
req POST /api/auth/register "${J[@]}" -d '{"name":"Num","email":"num@example.com","password":99999999}'
expect_status 422
expect_json 'array_keys($j["errors"])' '["password"]'
req POST /api/auth/register "${J[@]}" -d '{"name":"List","email":"list@example.com","password":[1,2,3,4,5,6,7,8]}'
expect_status 422
expect_json 'array_keys($j["errors"])' '["password"]'
# A list as the login password is a wrong password, not a server error.
req POST /api/auth/login "${J[@]}" -d "{\"email\":\"$EMAIL\",\"password\":[\"correct horse\"]}"
expect_status 401
req POST /api/auth/login "${J[@]}" -d "{\"email\":\"$EMAIL\",\"password\":\"correct horse\"}"
expect_status 200
expect_json '$j["user"]["email"]' "'$EMAIL'"
req POST /api/auth/login "${J[@]}" -d "{\"email\":\"$EMAIL\",\"password\":\"wrong\"}"
expect_status 401
expect_type application/problem+json
req GET /api/auth/me -H "Authorization: Bearer $TOKEN"
expect_status 200
expect_json '$j["user"]["name"]' "'Ada'"
req GET /api/auth/me
expect_status 401
expect_header 'www-authenticate: Bearer'
expect_json '$j["status"]' "401"
req GET /api/auth/me -H 'Authorization: Bearer not.a.token'
expect_status 401
# A well-formed token signed with another secret.
FORGED=$(cd "$APP" && php -r 'require "vendor/autoload.php"; echo Taphra\Auth\Jwt::encode(["sub" => 1], str_repeat("x", 32));')
req GET /api/auth/me -H "Authorization: Bearer $FORGED"
expect_status 401
# A refresh token for the same user, signed with the app's secret, is not an access token.
REFRESH=$(cd "$APP" && php -r 'require "vendor/autoload.php"; $sub = Taphra\Auth\Jwt::decode($argv[2], $argv[1])["sub"]; echo Taphra\Auth\Jwt::encode(["sub" => $sub, "token_use" => "refresh"], $argv[1]);' -- "$(sed -n 's/^JWT_SECRET=//p' .env)" "$TOKEN")
req GET /api/auth/me -H "Authorization: Bearer $REFRESH"
expect_status 401

# Passwords are hashed whole (Argon2id, or bcrypt refusing more than its 72
# bytes): a password that only shares its first 72 bytes does not log in,
# and a NUL byte is a validation error, not a 500.
LONG=$(printf 'x%.0s' $(seq 72))
EMAIL_LONG="long$RANDOM@example.com"
req POST /api/auth/register "${J[@]}" -d "{\"name\":\"Long\",\"email\":\"$EMAIL_LONG\",\"password\":\"${LONG}SECRET-SUFFIX\"}"
expect_status_in "201 422"
if [ "$STATUS" = 201 ]; then
    req POST /api/auth/login "${J[@]}" -d "{\"email\":\"$EMAIL_LONG\",\"password\":\"${LONG}WRONG-SUFFIX\"}"
    expect_status 401
    req POST /api/auth/login "${J[@]}" -d "{\"email\":\"$EMAIL_LONG\",\"password\":\"${LONG}SECRET-SUFFIX\"}"
    expect_status 200
else
    expect_json 'array_keys($j["errors"])' '["password"]'
fi
req POST /api/auth/register "${J[@]}" -d "{\"name\":\"Nul\",\"email\":\"nul$RANDOM@example.com\",\"password\":\"valid-long\\u0000password\"}"
expect_status 422
expect_type application/problem+json
expect_json 'array_keys($j["errors"])' '["password"]'

# Posts: public reads, token for writes, author only for changes.
AUTH=(-H "Authorization: Bearer $TOKEN")
req POST /api/posts "${J[@]}" -d '{"title":"Hello","body":"First post"}'
expect_status 401
req POST /api/posts "${J[@]}" "${AUTH[@]}" -d '{"title":"Hello","body":"First post"}'
expect_status 201
expect_json '$j["title"]' "'Hello'"
ID=$(json_get '$j["id"]')
expect_header "location: /api/posts/$ID"
req POST /api/posts "${J[@]}" "${AUTH[@]}" -d '{"title":"x"}'
expect_status 422
req GET /api/posts
expect_status 200
expect_json '$j["data"][0]["id"]' "$ID"
expect_json '$j["page"]' "1"
req GET "/api/posts/$ID"
expect_status 200
expect_json '$j["body"]' "'First post'"
req GET /api/posts/999999
expect_status 404
expect_type application/problem+json
req PUT "/api/posts/$ID" "${J[@]}" "${AUTH[@]}" -d '{"title":"Hello again","body":"Edited"}'
expect_status 200
expect_json '$j["title"]' "'Hello again'"
req PATCH "/api/posts/$ID" "${J[@]}" "${AUTH[@]}" -d '{"body":"Patched"}'
expect_status 200
expect_json '[$j["title"], $j["body"]]' '["Hello again","Patched"]'

# Another user may not change or delete it.
req POST /api/auth/register "${J[@]}" -d "{\"name\":\"Bob\",\"email\":\"bob$RANDOM@example.com\",\"password\":\"another secret\"}"
OTHER=(-H "Authorization: Bearer $(json_get '$j["token"]')")
req PUT "/api/posts/$ID" "${J[@]}" "${OTHER[@]}" -d '{"title":"Mine now","body":"x"}'
expect_status 403
req DELETE "/api/posts/$ID" "${OTHER[@]}"
expect_status 403
req DELETE "/api/posts/$ID"
expect_status 401

# Wrong methods, and the convention URLs of state-changing actions.
req GET "/api/posts/$ID/destroy"
expect_status 404
req GET "/posts/destroy/$ID"
expect_405 DELETE
req GET /posts/create
expect_405 POST
req GET /auth/register
expect_405 POST
req DELETE /api/posts
expect_405 'GET, POST'
req POST /health
expect_405 GET
req GET /auth/requireUser
expect_status 404
req GET /no-such-thing
expect_status 404
expect_type application/problem+json

# CORS: no origin is allowed until app.yml lists it.
req OPTIONS /api/posts -H 'Origin: https://evil.example' -H 'Access-Control-Request-Method: POST'
expect_status 204
expect_no_header 'access-control-allow-origin'

req DELETE "/api/posts/$ID" "${AUTH[@]}"
expect_status 204
req GET "/api/posts/$ID"
expect_status 404
stop_servers

echo "api-starter: production mode, no JWT_SECRET"
clear_limits
serve "$((PORT + 1))" APP_ENV=prod JWT_SECRET=short
BASE="http://127.0.0.1:$((PORT + 1))"
req POST /api/auth/login "${J[@]}" -d "{\"email\":\"$EMAIL\",\"password\":\"correct horse\"}"
expect_status 500
expect_type application/problem+json
expect_no_body 'JWT_SECRET'
req GET /no-such-thing
expect_status 404
expect_no_body 'Whoops'
if grep -q 'JWT_SECRET must be set' "$APP/app/tmp/Log/"*.log 2>/dev/null; then ok "the missing secret is logged"; else fail "no log line about JWT_SECRET"; fi
stop_servers

echo "api-starter: rate limits"
clear_limits
serve "$((PORT + 1))"
# Login: 5 failures, then 429.
for _ in 1 2 3 4 5; do req POST /api/auth/login "${J[@]}" -d "{\"email\":\"$EMAIL\",\"password\":\"wrong\"}"; done
req POST /api/auth/login "${J[@]}" -d "{\"email\":\"$EMAIL\",\"password\":\"correct horse\"}"
expect_status 429
expect_header 'retry-after: '
# Every route: 60 requests per minute and client IP.
clear_limits
for _ in $(seq 1 60); do curl -s -o /dev/null "$BASE/health"; done
req GET /health
expect_status 429
expect_type application/problem+json
expect_header 'retry-after: '
stop_servers

# Parallel failed logins (the server runs 8 workers): the limiter counts and
# checks in one step, so exactly 5 get a 401 and the rest a 429.
clear_limits
serve "$((PORT + 2))" PHP_CLI_SERVER_WORKERS=8
BASE="http://127.0.0.1:$((PORT + 2))"
# xargs runs the 20 requests in parallel. Not `cmd & ... wait` in a command substitution: on some bash
# builds that bare `wait` loops forever on the server started by this shell ("not a child of this shell").
codes=$(seq 1 20 | xargs -P 20 -I{} curl -s -o /dev/null -w '%{http_code}\n' --max-time 30 -X POST "${J[@]}" \
    -d "{\"email\":\"$EMAIL\",\"password\":\"wrong\"}" "$BASE/api/auth/login")
n401=$(printf '%s\n' "$codes" | grep -c '^401$')
n429=$(printf '%s\n' "$codes" | grep -c '^429$')
LAST="20 parallel failed logins"
if [ "$n401" = 5 ] && [ "$n429" = 15 ]; then ok "$LAST: 5 x 401, 15 x 429"; else fail "$LAST: $n401 x 401, $n429 x 429"; fi
stop_servers
clear_limits

summary api-starter
