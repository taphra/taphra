#!/usr/bin/env bash
# Checks every route templates/ai-chat ships, on an installed copy, against a
# local fake of the Anthropic API (test/templates/fake-anthropic.php).
# usage: check-ai-chat.sh APP_DIR PORT   (uses PORT to PORT+5)
set -u
APP="$1"; PORT="$2"
. "$(dirname "$0")/lib.sh"
FAKE_PORT=$((PORT + 5))
FAKE_LOG="$APP/app/tmp/Log/fake-anthropic.jsonl"
: > "$FAKE_LOG"

echo "ai-chat: setup"
PASSWORD=$(grep '^CHAT_PASSWORD=' "$APP/.env" | cut -d= -f2)
if [ "${#PASSWORD}" -ge 12 ]; then ok "create-project wrote CHAT_PASSWORD to .env"; else fail ".env: $(cat "$APP/.env")"; fi
# The real provider config, pointed at the fake.
if ! grep -q 'base_url: "http://127.0.0.1' "$APP/app/Config/ai.yml"; then
    sed -i "s#^    model: claude-opus-5-5#    model: claude-opus-5-5\n    base_url: \"http://127.0.0.1:$FAKE_PORT/v1\"#" "$APP/app/Config/ai.yml"
fi
sed -i "s#base_url: \"http://127.0.0.1:[0-9]*/v1\"#base_url: \"http://127.0.0.1:$FAKE_PORT/v1\"#" "$APP/app/Config/ai.yml"
(cd "$APP" && exec env FAKE_ANTHROPIC_LOG="$FAKE_LOG" php -S "127.0.0.1:$FAKE_PORT" "$(cd "$(dirname "$0")" && pwd)/fake-anthropic.php" > /dev/null 2>&1) &
FAKE_PID=$!
trap 'stop_servers; kill_tree "$FAKE_PID"' EXIT
wait_port "$FAKE_PORT"
(cd "$APP" && php taphra cache:clear > /dev/null 2>&1)

csrf_from_body() { printf '%s' "$BODY" | sed -n 's/.*<meta name="csrf-token" content="\([0-9a-f]*\)".*/\1/p' | head -1; }
# post_form PATH DATA...: a POST with the page's CSRF token as a header.
post_csrf() { local path="$1"; shift; req POST "$path" -H "X-CSRF-Token: $TOKEN" "$@"; }

echo "ai-chat: signed out"
serve "$PORT" ANTHROPIC_API_KEY=test-key
BASE="http://127.0.0.1:$PORT"
req GET /
expect_status 200
expect_type text/html
expect_body '<title>AI Chat</title>'
expect_body 'name="password"'
expect_no_body 'id="chat-box"'
TOKEN=$(csrf_from_body)
if [ ${#TOKEN} -eq 64 ]; then ok "page carries a CSRF token"; else fail "no CSRF token in the page"; fi

req POST /login --data-urlencode "password=$PASSWORD"
expect_status 403
post_csrf /chat/stream --data-urlencode 'message=hi'
expect_status 401
expect_json '$j["error"]' "'Sign in first.'"
post_csrf /login --data-urlencode 'password=wrong password'
expect_status 302
expect_header 'location: /\?failed=1'
req GET '/?failed=1'
expect_body 'Wrong password.'

echo "ai-chat: signed in"
session_cookie() { grep -vE '^# |^$' "$JAR" | awk '{print $7}' | head -1; }
OLD_SESSION=$(session_cookie)
post_csrf /login --data-urlencode "_csrf_token=$TOKEN" --data-urlencode "password=$PASSWORD"
expect_status 302
expect_header 'location: /$'
NEW_SESSION=$(session_cookie)
if [ -n "$NEW_SESSION" ] && [ "$NEW_SESSION" != "$OLD_SESSION" ]; then ok "sign-in gives a new session id"; else fail "session id not renewed ($OLD_SESSION -> $NEW_SESSION)"; fi
req GET /
expect_status 200
expect_body 'id="chat-box"'
expect_body 'action="/logout"'
TOKEN=$(csrf_from_body)

post_csrf /chat/stream --data-urlencode 'message=Hello there'
expect_status 200
expect_type text/event-stream
expect_body 'data: {"chunk":"You "}'
expect_body 'data: [DONE]'
STREAMED=$(printf '%s\n' "$BODY" | sed -n 's/^data: \({.*}\)$/\1/p' | php -r '$t = ""; foreach (explode("\n", trim(stream_get_contents(STDIN))) as $l) { $t .= json_decode($l, true)["chunk"] ?? ""; } echo $t;')
if [ "$STREAMED" = "You said: Hello there" ]; then ok "the streamed reply reads 'You said: Hello there'"; else fail "streamed reply: $STREAMED"; fi
LASTREQ=$(tail -1 "$FAKE_LOG")
check_fake() {
    local got; got=$(printf '%s' "$LASTREQ" | php -r '$r = json_decode(stream_get_contents(STDIN), true); $v = '"$1"'; echo is_scalar($v) ? var_export($v, true) : json_encode($v);')
    if [ "$got" = "$2" ]; then ok "provider request: $1 = $2"; else fail "provider request: $1 = $got, expected $2"; fi
}
check_fake '$r["model"]' "'claude-opus-5-5'"
check_fake '$r["stream"]' "true"
check_fake 'str_contains($r["system"], "helpful, friendly assistant")' "true"
check_fake '$r["messages"]' '[{"role":"user","content":"Hello there"}]'

post_csrf /chat/send --data-urlencode 'message=<script>alert(1)</script>'
expect_status 200
expect_type application/json
expect_json '$j["reply"]' "'You said: <script>alert(1)</script>'"
LASTREQ=$(tail -1 "$FAKE_LOG")
check_fake 'array_column($r["messages"], "role")' '["user","assistant","user"]'
req GET /
expect_body '<div class="msg user">Hello there</div>'
expect_body '<div class="msg assistant">You said: Hello there</div>'
expect_body '&lt;script&gt;alert(1)&lt;/script&gt;'
expect_no_body '<script>alert(1)</script>'

# Every POST needs the token; the chat endpoints take POST only.
req POST /chat/stream --data-urlencode 'message=no token'
expect_status 403
req POST /chat/send -H 'X-CSRF-Token: forged' --data-urlencode 'message=forged token'
expect_status 403
req GET '/chat/stream?message=hi'
expect_405 POST
req GET /chat/send
expect_405 POST
req GET /chat/clear
expect_405 POST
req GET /chat/logout
expect_405 POST
req GET /chat/refuse
expect_status 404
req GET /chat/conversation
expect_status 404
req GET /chat/beforeAction
expect_status 404
req GET /no-such-page
expect_status 404

post_csrf /chat/send --data-urlencode 'message=   '
expect_status 422
post_csrf /chat/send --data-urlencode "message=$(head -c 4001 /dev/zero | tr '\0' 'a')"
expect_status 422

post_csrf /chat/clear
expect_status 200
expect_json '$j' '{"ok":true}'
req GET /
expect_no_body 'class="msg user"'

# 30 messages per hour per IP (app.yml chat.messages_per_hour); 2 sent above.
for _ in $(seq 1 28); do post_csrf /chat/send --data-urlencode 'message=again'; done
expect_status 200
post_csrf /chat/send --data-urlencode 'message=one too many'
expect_status 429
expect_header 'retry-after: '
COUNT=$(wc -l < "$FAKE_LOG")
if [ "$COUNT" -eq 30 ]; then ok "30 provider calls, none after the limit"; else fail "$COUNT provider calls"; fi

if [ ! -s "$APP/app/tmp/Log/ai.log" ]; then ok "no chat messages in app/tmp/Log/ai.log"; else fail "ai.log holds provider requests"; fi

post_csrf /logout
expect_status 302
req GET /
expect_body 'name="password"'
stop_servers

echo "ai-chat: provider failure, production mode"
(cd "$APP" && php taphra cache:clear > /dev/null 2>&1)
serve "$((PORT + 1))" APP_ENV=prod ANTHROPIC_API_KEY=
BASE="http://127.0.0.1:$((PORT + 1))"
rm -f "$JAR"; JAR=$(mktemp)
req GET /
TOKEN=$(csrf_from_body)
post_csrf /login --data-urlencode "password=$PASSWORD"
expect_status 302
post_csrf /chat/stream --data-urlencode 'message=Hello'
expect_status 200
expect_body 'data: {"error":"The AI provider did not answer. Try again in a moment."}'
expect_no_body 'authentication_error'
if grep -q 'x-api-key header is required' "$APP/app/tmp/Log/"*.log 2>/dev/null; then ok "the provider's error is logged"; else fail "provider error not in the log"; fi
req GET /no-such-page
expect_status 404
expect_body '404: Page not found'
expect_no_body 'Whoops'
stop_servers

echo "ai-chat: wrong passwords, closed chat"
(cd "$APP" && php taphra cache:clear > /dev/null 2>&1)
serve "$((PORT + 2))" ANTHROPIC_API_KEY=test-key
BASE="http://127.0.0.1:$((PORT + 2))"
rm -f "$JAR"; JAR=$(mktemp)
req GET /
TOKEN=$(csrf_from_body)
for _ in 1 2 3 4 5; do post_csrf /login --data-urlencode 'password=guess guess guess'; done
post_csrf /login --data-urlencode "password=$PASSWORD"
expect_header 'location: /\?failed=1'
stop_servers
(cd "$APP" && php taphra cache:clear > /dev/null 2>&1)
serve "$((PORT + 3))" ANTHROPIC_API_KEY=test-key CHAT_PASSWORD=short
BASE="http://127.0.0.1:$((PORT + 3))"
rm -f "$JAR"; JAR=$(mktemp)
req GET /
expect_body 'The chat is closed'
expect_no_body 'name="password"'
TOKEN=$(csrf_from_body)
post_csrf /login --data-urlencode 'password=short'
expect_header 'location: /\?failed=1'
stop_servers

summary ai-chat
