#!/usr/bin/env bash
# Checks templates/mcp-server on an installed copy: migrations, the stdio
# server, and every HTTP route (token, Origin, sessions, methods).
# usage: check-mcp-server.sh APP_DIR PORT   (uses PORT to PORT+3)
set -u
APP="$1"; PORT="$2"
. "$(dirname "$0")/lib.sh"

echo "mcp-server: setup"
if grep -qE '^TAPHRA_MCP_TOKEN=[0-9a-f]{64}$' "$APP/.env"; then ok "create-project wrote TAPHRA_MCP_TOKEN to .env"; else fail ".env: $(cat "$APP/.env")"; fi

echo "mcp-server: migrations"
out=$(cd "$APP" && php taphra migrate 2>&1)
if printf '%s' "$out" | grep -qE 'performed|Nothing to migrate|No pending'; then ok "php taphra migrate"; else fail "migrate: $out"; fi

echo "mcp-server: stdio (php taphra mcp:serve)"
out=$(cd "$APP" && php taphra mcp:serve --list 2>&1)
if printf '%s' "$out" | tr -s ' \n' ' ' | grep -q 'Tools: 3 list_posts get_post create_post Resources: 1 Recent posts posts://recent Prompts: 1 summarise_post'; then
    ok "mcp:serve --list"
else
    fail "mcp:serve --list: $out"
fi
if printf '%s' "$out" | grep -q 'Duplicate'; then fail "mcp:serve --list reports duplicates: $out"; else ok "no duplicate notes"; fi

STDIO=$(cd "$APP" && printf '%s\n' \
    '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"check","version":"1"}}}' \
    '{"jsonrpc":"2.0","method":"notifications/initialized"}' \
    '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' \
    '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"create_post","arguments":{"title":"Hello MCP","body":"First post","user_id":1}}}' \
    '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"get_post","arguments":{"id":999}}}' \
    '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"create_post","arguments":{"title":"x","body":"","user_id":1}}}' \
    '{"jsonrpc":"2.0","id":6,"method":"resources/read","params":{"uri":"posts://recent"}}' \
    '{"jsonrpc":"2.0","id":7,"method":"prompts/get","params":{"name":"summarise_post","arguments":{"id":"1"}}}' \
    | php taphra mcp:serve 2>/dev/null)
# stdio_json ID EXPR: a PHP expression on $r (the response with that id).
stdio_json() {
    printf '%s\n' "$STDIO" | php -r '
        foreach (explode("\n", stream_get_contents(STDIN)) as $l) { $r = json_decode($l, true); if (($r["id"] ?? null) === (int) $argv[1]) { $v = '"$2"'; echo is_scalar($v) ? var_export($v, true) : json_encode($v); exit; } }
        echo "no response";' -- "$1"
}
check_stdio() {
    local got; got=$(stdio_json "$1" "$2")
    if [ "$got" = "$3" ]; then ok "stdio #$1 $2 = $3"; else fail "stdio #$1 $2 = $got, expected $3"; fi
}
check_stdio 1 '$r["result"]["serverInfo"]["name"]' "'mcp-server'"
check_stdio 2 'implode(",", array_column($r["result"]["tools"], "name"))' "'list_posts,get_post,create_post'"
check_stdio 3 '$r["result"]["structuredContent"]["title"]' "'Hello MCP'"
check_stdio 3 '$r["result"]["isError"]' "false"
check_stdio 4 '$r["result"]["content"][0]["text"]' "'Post 999 not found'"
check_stdio 4 '$r["result"]["isError"]' "true"
check_stdio 5 '$r["result"]["isError"]' "true"
check_stdio 6 'json_decode($r["result"]["contents"][0]["text"], true)[0]["title"]' "'Hello MCP'"
check_stdio 7 'str_contains($r["result"]["messages"][0]["content"]["text"], "Title: Hello MCP")' "true"

echo "mcp-server: HTTP with the token from .env, requests without it"
serve "$PORT" TAPHRA_MCP_TOKEN=
BASE="http://127.0.0.1:$PORT"
INIT='{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"check","version":"1"}}}'
req POST /mcp -H 'Content-Type: application/json' -d "$INIT"
expect_status 401
req POST /mcp -H 'Content-Type: application/json' -H 'Authorization: Bearer anything' -d "$INIT"
expect_status 401
req GET /health
expect_status 200
expect_type application/json
expect_json '$j' '{"status":"ok"}'
req GET /
expect_status 200
expect_json '$j["status"]' "'ok'"
req POST /health
expect_405 GET
req PUT /mcp
expect_405 'POST'
# Tool methods are not URL actions.
req GET /postsMcp/createPost
expect_status 404
req POST /posts_mcp/create_post -H 'Content-Type: application/json' -d '{}'
expect_status_in "404 405"
# /mcp is the only MCP endpoint: the capability class has no handle().
ENVTOKEN=$(sed -n 's/^TAPHRA_MCP_TOKEN=//p' "$APP/.env")
for m in GET POST; do
    req "$m" /postsMcp/handle -H 'Content-Type: application/json' -H "Authorization: Bearer $ENVTOKEN" -d "$INIT"
    expect_status_in "404 405"
    expect_no_header 'mcp-session-id: '
done
# The token create-project wrote opens /mcp.
req POST /mcp -H 'Content-Type: application/json' -H "Authorization: Bearer $ENVTOKEN" -d "$INIT"
expect_status 200
stop_servers

echo "mcp-server: production errors with register_argc_argv on"
# PHP's default without a php.ini: a web request with a query string then has
# $_SERVER['argc']. The error must still be the JSON answer, not an empty page.
mkdir -p "$APP/app/tmp/argv-ini"
echo 'register_argc_argv=1' > "$APP/app/tmp/argv-ini/argv.ini"
serve "$((PORT + 3))" APP_ENV=prod PHP_INI_SCAN_DIR=":$APP/app/tmp/argv-ini"
BASE="http://127.0.0.1:$((PORT + 3))"
for path in /no-such-thing '/no-such-thing?x=1'; do
    req GET "$path"
    expect_status 404
    expect_json '$j' '{"error":"Not Found","status":404}'
done
stop_servers

echo "mcp-server: HTTP with a token shorter than 32 bytes"
serve "$((PORT + 2))" TAPHRA_MCP_TOKEN=short-token
BASE="http://127.0.0.1:$((PORT + 2))"
req POST /mcp -H 'Content-Type: application/json' -H 'Authorization: Bearer short-token' -d "$INIT"
expect_status 401
stop_servers

echo "mcp-server: HTTP with TAPHRA_MCP_TOKEN"
TOKEN=check-token-0123456789abcdef0123456789abcdef
serve "$((PORT + 1))" TAPHRA_MCP_TOKEN="$TOKEN"
BASE="http://127.0.0.1:$((PORT + 1))"
AUTH="Authorization: Bearer $TOKEN"
req POST /mcp -H 'Content-Type: application/json' -H "$AUTH" -d "$INIT"
expect_status 200
expect_type application/json
expect_header 'mcp-session-id: '
expect_json '$j["result"]["serverInfo"]["name"]' "'mcp-server'"
SID=$(printf '%s\n' "$HEADERS" | grep -i '^mcp-session-id:' | cut -d' ' -f2)
SESSION="Mcp-Session-Id: $SID"
VERSION="MCP-Protocol-Version: 2025-06-18"

req POST /mcp -H 'Content-Type: application/json' -H "$AUTH" -H "$SESSION" -H "$VERSION" -d '{"jsonrpc":"2.0","method":"notifications/initialized"}'
expect_status 202
req POST /mcp -H 'Content-Type: application/json' -H "$AUTH" -H "$SESSION" -H "$VERSION" -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list_posts","arguments":{"limit":5}}}'
expect_status 200
expect_body 'Hello MCP'
# A later request without the session id.
req POST /mcp -H 'Content-Type: application/json' -H "$AUTH" -H "$VERSION" -d '{"jsonrpc":"2.0","id":3,"method":"tools/list"}'
expect_status 400
# Wrong token, foreign browser origin, wrong body type.
req POST /mcp -H 'Content-Type: application/json' -H 'Authorization: Bearer wrong' -H "$SESSION" -d '{"jsonrpc":"2.0","id":4,"method":"tools/list"}'
expect_status 401
req POST /mcp -H 'Content-Type: application/json' -H "$AUTH" -H "$SESSION" -H "$VERSION" -H 'Origin: https://evil.example' -d '{"jsonrpc":"2.0","id":5,"method":"tools/list"}'
expect_status 403
req POST /mcp -H 'Content-Type: application/json' -H "$AUTH" -H "$SESSION" -H "$VERSION" -H "Origin: http://localhost:$((PORT + 1))" -d '{"jsonrpc":"2.0","id":6,"method":"tools/list"}'
expect_status 200
req POST /mcp -H 'Content-Type: text/plain' -H "$AUTH" -H "$SESSION" -H "$VERSION" -d '{"jsonrpc":"2.0","id":7,"method":"tools/list"}'
expect_status_in "400 415"
req GET /mcp -H "$AUTH" -H "$SESSION"
expect_status 405
req DELETE /mcp -H "$AUTH" -H "$SESSION" -H "$VERSION"
expect_status_in "200 204"
req POST /mcp -H 'Content-Type: application/json' -H "$AUTH" -H "$SESSION" -H "$VERSION" -d '{"jsonrpc":"2.0","id":8,"method":"tools/list"}'
expect_status 404
stop_servers

summary mcp-server
