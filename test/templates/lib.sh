#!/usr/bin/env bash
# Assertions for the starter template checks (test/templates/check-*.sh).
#
# A check script sources this file, then calls req to send a request to the
# app under test ($BASE, e.g. http://127.0.0.1:8001) and the expect_*
# functions to check the answer. Cookies persist in $JAR between requests.

PASS=0
FAIL=0
JAR="${JAR:-$(mktemp)}"

# req METHOD PATH [curl options...]: sets STATUS, HEADERS, BODY, CTYPE.
req() {
    local method="$1" path="$2"; shift 2
    local out
    out=$(curl -s -i -X "$method" -b "$JAR" -c "$JAR" --max-time 20 "$@" "$BASE$path" | tr -d '\r')
    HEADERS=$(printf '%s\n' "$out" | sed '/^$/q')
    # Skip "HTTP/1.1 100 Continue" blocks
    while printf '%s\n' "$HEADERS" | head -1 | grep -q '^HTTP/[0-9.]* 100'; do
        out=$(printf '%s\n' "$out" | sed '1,/^$/d')
        HEADERS=$(printf '%s\n' "$out" | sed '/^$/q')
    done
    BODY=$(printf '%s\n' "$out" | sed '1,/^$/d')
    STATUS=$(printf '%s\n' "$HEADERS" | head -1 | awk '{print $2}')
    CTYPE=$(printf '%s\n' "$HEADERS" | grep -i '^content-type:' | head -1 | cut -d' ' -f2-)
    LAST="$method $path"
}

ok()   { PASS=$((PASS + 1)); printf '  ok   %s\n' "$*"; }
fail() { FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$*"; printf '       status=%s type=%s\n       body: %s\n' "$STATUS" "$CTYPE" "$(printf '%s' "$BODY" | head -c 400)"; }

expect_status() {
    if [ "$STATUS" = "$1" ]; then ok "$LAST -> $1"; else fail "$LAST: expected status $1, got $STATUS"; fi
}
# expect_status_in "404 500": one of the listed statuses.
expect_status_in() {
    case " $1 " in *" $STATUS "*) ok "$LAST -> $STATUS" ;; *) fail "$LAST: expected one of $1, got $STATUS" ;; esac
}
expect_type() {
    case "$CTYPE" in "$1"*) ok "$LAST type $1" ;; *) fail "$LAST: expected Content-Type $1, got '$CTYPE'" ;; esac
}
expect_body() {
    if printf '%s' "$BODY" | grep -qF -- "$1"; then ok "$LAST body has '$1'"; else fail "$LAST: body lacks '$1'"; fi
}
expect_no_body() {
    if printf '%s' "$BODY" | grep -qF -- "$1"; then fail "$LAST: body has '$1'"; else ok "$LAST body lacks '$1'"; fi
}
expect_header() {
    if printf '%s\n' "$HEADERS" | grep -qiE "^$1"; then ok "$LAST header $1"; else fail "$LAST: no header matching '$1'"; fi
}
expect_no_header() {
    if printf '%s\n' "$HEADERS" | grep -qiE "^$1"; then fail "$LAST: unexpected header '$1'"; else ok "$LAST no header $1"; fi
}
# expect_json EXPR VALUE: a PHP expression on $j (the decoded body) equals VALUE.
expect_json() {
    local got
    got=$(printf '%s' "$BODY" | php -r '$j = json_decode(stream_get_contents(STDIN), true); $v = '"$1"'; echo is_scalar($v) ? var_export($v, true) : json_encode($v);' 2>&1)
    if [ "$got" = "$2" ]; then ok "$LAST json $1 = $2"; else fail "$LAST: json $1 = $got, expected $2"; fi
}
# json_get EXPR: print a PHP expression on the decoded body.
json_get() {
    printf '%s' "$BODY" | php -r '$j = json_decode(stream_get_contents(STDIN), true); echo '"$1"';'
}
# A 405 that names the allowed methods.
expect_405() {
    expect_status 405
    expect_header "allow: .*$1"
}

summary() {
    printf '%s: %d passed, %d failed\n' "$1" "$PASS" "$FAIL"
    rm -f "$JAR"
    [ "$FAIL" -eq 0 ]
}

# ── Servers ──────────────────────────────────────────────────────────────────

SERVER_PIDS=()

# wait_port PORT: wait up to 10 s for something to listen on 127.0.0.1:PORT.
wait_port() {
    for _ in $(seq 1 100); do
        if curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$1/"; then return 0; fi
        sleep 0.1
    done
    fail "nothing listens on port $1"
    return 1
}

# port_free PORT: fail when something already listens there.
port_free() {
    if curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$1/"; then
        fail "port $1 is already in use: the old server did not stop"
        return 1
    fi
}

# serve PORT [VAR=value...]: `php taphra serve` in $APP, in the background,
# with the given environment. Output goes to $APP/app/tmp/Log/serve-PORT.log.
serve() {
    local port="$1"; shift
    port_free "$port" || return 1
    (cd "$APP" && exec env "$@" php taphra serve --port="$port" > "$APP/app/tmp/Log/serve-$port.log" 2>&1) &
    SERVER_PIDS+=("$!")
    wait_port "$port"
}

# serve_router PORT ROUTER [VAR=value...]: php -S with another router script.
serve_router() {
    local port="$1" router="$2"; shift 2
    port_free "$port" || return 1
    (cd "$APP" && exec env "$@" php -S "127.0.0.1:$port" -t app/Static "$router" > "$APP/app/tmp/Log/serve-$port.log" 2>&1) &
    SERVER_PIDS+=("$!")
    wait_port "$port"
}

# kill_tree PID: the process and its children (`php taphra serve` starts php -S).
kill_tree() {
    local child
    for child in $(children_of "$1"); do kill_tree "$child"; done
    kill "$1" 2>/dev/null
}
children_of() {
    if command -v pgrep > /dev/null; then pgrep -P "$1"; return; fi
    local stat
    for stat in /proc/[0-9]*/stat; do
        # field 4 of /proc/PID/stat is the parent PID
        awk -v p="$1" '$4 == p { print $1 }' "$stat" 2>/dev/null
    done
}

stop_servers() {
    local pid
    for pid in "${SERVER_PIDS[@]}"; do
        kill_tree "$pid"
        wait "$pid" 2>/dev/null
    done
    SERVER_PIDS=()
}
trap stop_servers EXIT
