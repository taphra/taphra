#!/usr/bin/env bash
# Framework benchmark: nginx + php-fpm, and FrankenPHP worker mode for the
# frameworks that support it; one container per framework, load from wrk in its
# own container on separate CPUs. See bench/README.md.
#
#   bench/run.sh            build every image, measure the matrix, write the report
#   bench/run.sh build      build images only
#   bench/run.sh verify     start each app once and check its output, no load
#   bench/run.sh measure    measure with images already built, then report
#   bench/run.sh report     rebuild results.json and results.md from a run's raw files
#
# Settings, all optional, as environment variables:
#   FRAMEWORKS    plain taphra taphra-pconn laravel symfony slim codeigniter
#                 plain-worker taphra-worker laravel-worker symfony-worker codeigniter-worker
#                 (taphra-pconn: Taphra with its default persistent DB handle,
#                 measured on the db scenario only; <name>-worker: the same app
#                 in FrankenPHP worker mode, built from <name>'s image)
#   SCENARIOS     hello json db html
#   RUNS=3 DURATION=30 WARMUP=10 CONNECTIONS=32
#   SERVER_CPUS=0-3 CLIENT_CPUS=4-7   CPU sets for the app and for wrk
#   CPU_LIMIT=     extra --cpus cap on every container (for a shared machine)
#   FPM_WORKERS=8  static php-fpm workers, same for every framework
#   PROBE_REQUESTS=200  requests per scenario in the memory / included-files pass
#   TAPHRA_SRC=<this repository>  the taphra/taphra package to install: best an
#                 export (git archive), else a checkout; files its .gitattributes
#                 marks export-ignore are left out either way
#   TAPHRA_SKELETON=<TAPHRA_SRC>/templates/skeleton, or this repository's if
#                 TAPHRA_SRC has none: the app skeleton, used unchanged
#   TAPHRA_COMMIT=  commit to record when TAPHRA_SRC is not a git checkout
#   OUT=bench/results/<run id>    where raw files and the report go
#   LABEL=                        free text stored with the run (e.g. "trial")
set -euo pipefail

BENCH_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$BENCH_DIR/.." && pwd)"

FRAMEWORKS="${FRAMEWORKS:-plain taphra taphra-pconn laravel symfony slim codeigniter plain-worker taphra-worker laravel-worker symfony-worker codeigniter-worker}"
SCENARIOS="${SCENARIOS:-hello json db html}"
RUNS="${RUNS:-3}"
DURATION="${DURATION:-30}"
WARMUP="${WARMUP:-10}"
CONNECTIONS="${CONNECTIONS:-32}"
SERVER_CPUS="${SERVER_CPUS:-0-3}"
CLIENT_CPUS="${CLIENT_CPUS:-4-7}"
CPU_LIMIT="${CPU_LIMIT:-}"
FPM_WORKERS="${FPM_WORKERS:-8}"
PROBE_REQUESTS="${PROBE_REQUESTS:-200}"
TAPHRA_SRC="${TAPHRA_SRC:-$REPO_DIR}"
if [ -z "${TAPHRA_SKELETON:-}" ]; then
    if [ -d "$TAPHRA_SRC/templates/skeleton" ]; then TAPHRA_SKELETON="$TAPHRA_SRC/templates/skeleton"; else TAPHRA_SKELETON="$REPO_DIR/templates/skeleton"; fi
fi
TAPHRA_SRC="$(cd "$TAPHRA_SRC" && pwd)"
TAPHRA_SKELETON="$(cd "$TAPHRA_SKELETON" && pwd)"
TAPHRA_COMMIT="${TAPHRA_COMMIT:-$(git -C "$TAPHRA_SRC" rev-parse HEAD 2> /dev/null || echo unknown)}"
RUN_ID="${RUN_ID:-$(date -u +%Y-%m-%dT%H%MZ)}"
OUT="${OUT:-$BENCH_DIR/results/$RUN_ID}"
LABEL="${LABEL:-}"

PHP_IMAGE=taphra-bench/php:8.4
FRANKENPHP_IMAGE=taphra-bench/frankenphp:8.4
WRK_IMAGE=taphra-bench/wrk
LABEL_FLAG=(--label taphra-bench=1)
SRV=tbench-srv
LIMIT=()
[ -n "$CPU_LIMIT" ] && LIMIT=(--cpus="$CPU_LIMIT")
# Builds get the same CPU cap as containers when one is set.
BUILD_LIMIT=()
[ -n "$CPU_LIMIT" ] && BUILD_LIMIT=(--cpu-period=100000 --cpu-quota="$(awk "BEGIN{print int($CPU_LIMIT*100000)}")")

declare -A PATHS=([hello]=/hello [json]=/json/bench [db]=/db [html]=/html)

log() { printf '[%s] %s\n' "$(date -u +%H:%M:%S)" "$*" >&2; }

count_cpus() { # "0-3" or "0,2,4-5" -> number of CPUs
    local n=0 part a b
    IFS=',' read -ra parts <<< "$1"
    for part in "${parts[@]}"; do
        if [[ "$part" == *-* ]]; then a=${part%-*}; b=${part#*-}; n=$((n + b - a + 1)); else n=$((n + 1)); fi
    done
    echo "$n"
}
THREADS="${THREADS:-$(count_cpus "$CLIENT_CPUS")}"

# Remove only containers this harness started (they carry the label).
cleanup() {
    local ids
    ids=$(docker ps -aq --filter label=taphra-bench=1)
    [ -n "$ids" ] && docker rm -f $ids > /dev/null 2>&1 || true
}
trap cleanup EXIT

image_of() { echo "taphra-bench/app-$1"; }

# Variants share an app folder and differ by build arguments.
app_dir_of() { case "$1" in taphra-pconn) echo taphra ;; *) echo "$1" ;; esac; }

# Scenarios measured for a framework: a variant only where it differs.
scenarios_of() {
    case "$1" in
        taphra-pconn) [[ " $SCENARIOS " == *" db "* ]] && echo db ;;
        *) echo "$SCENARIOS" ;;
    esac
}

# The Taphra package as Composer would install it: TAPHRA_SRC without vendor/,
# .git/ and what its .gitattributes marks export-ignore. Prints tar options.
taphra_src_excludes() {
    local base line path
    base="$(basename "$TAPHRA_SRC")"
    printf '%s\n' --exclude=vendor --exclude=.git --exclude=node_modules
    [ -f "$TAPHRA_SRC/.gitattributes" ] || return 0
    while read -r path line; do
        [[ "$path" == /* && "$line" == *export-ignore* ]] && printf -- '--exclude=%s%s\n' "$base" "$path"
    done < "$TAPHRA_SRC/.gitattributes"
}

# Content hash of the Taphra package that goes into the image.
taphra_src_sha256() {
    local -a excl
    mapfile -t excl < <(taphra_src_excludes)
    tar -c "${excl[@]}" --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner \
        -C "$(dirname "$TAPHRA_SRC")" "$(basename "$TAPHRA_SRC")" | sha256sum | cut -d' ' -f1
}

build_one() {
    local fw="$1" dir
    dir="$(app_dir_of "$fw")"
    log "build $fw"
    if [[ "$fw" == *-worker ]]; then
        # The worker variant copies the finished /app of the php-fpm image: build that first.
        local base="${fw%-worker}"
        docker image inspect "$(image_of "$base")" > /dev/null 2>&1 || build_one "$base"
        docker build "${BUILD_LIMIT[@]}" --build-arg APP_IMAGE="$(image_of "$base")" --build-arg RUNTIME_IMAGE="$FRANKENPHP_IMAGE" \
            -t "$(image_of "$fw")" "$BENCH_DIR/apps/$dir" > "$BUILD_LOG_DIR/$fw.log" 2>&1 \
            || { log "build $fw failed, see $BUILD_LOG_DIR/$fw.log"; tail -20 "$BUILD_LOG_DIR/$fw.log" >&2; return 1; }
        return 0
    fi
    if [ "$dir" = taphra ]; then
        local args=() src_base skel_base
        [ "$fw" = taphra-pconn ] && args+=(--build-arg TAPHRA_DB_PERSISTENT=true)
        src_base="$(basename "$TAPHRA_SRC")"
        skel_base="$(basename "$TAPHRA_SKELETON")"
        case "$src_base" in "$skel_base" | overlay | Dockerfile | bench-nginx.conf)
            log "TAPHRA_SRC and TAPHRA_SKELETON need different folder names"; return 1 ;;
        esac
        local -a excl
        mapfile -t excl < <(taphra_src_excludes)
        # One build context from three places, renamed to taphra-src/ and skeleton/.
        tar -c "${excl[@]}" \
            --transform="s,^$src_base\(/\|\$\),taphra-src\1," --transform="s,^$skel_base\(/\|\$\),skeleton\1," \
            -C "$BENCH_DIR/apps/taphra" Dockerfile bench-nginx.conf overlay \
            -C "$(dirname "$TAPHRA_SRC")" "$src_base" \
            -C "$(dirname "$TAPHRA_SKELETON")" "$skel_base" \
            | docker build "${BUILD_LIMIT[@]}" "${args[@]}" -t "$(image_of "$fw")" - > "$BUILD_LOG_DIR/$fw.log" 2>&1
    else
        docker build "${BUILD_LIMIT[@]}" -t "$(image_of "$fw")" "$BENCH_DIR/apps/$dir" > "$BUILD_LOG_DIR/$fw.log" 2>&1
    fi || { log "build $fw failed, see $BUILD_LOG_DIR/$fw.log"; tail -20 "$BUILD_LOG_DIR/$fw.log" >&2; return 1; }
}

build() {
    BUILD_LOG_DIR="$OUT/build"
    mkdir -p "$BUILD_LOG_DIR"
    log "build base images"
    docker build "${BUILD_LIMIT[@]}" -t "$PHP_IMAGE" "$BENCH_DIR/docker/php" > "$BUILD_LOG_DIR/php.log" 2>&1
    docker build "${BUILD_LIMIT[@]}" -t "$WRK_IMAGE" "$BENCH_DIR/docker/wrk" > "$BUILD_LOG_DIR/wrk.log" 2>&1
    if [[ " $FRAMEWORKS " == *-worker* ]]; then
        docker build "${BUILD_LIMIT[@]}" --build-arg PHP_BASE="$PHP_IMAGE" -t "$FRANKENPHP_IMAGE" \
            -f "$BENCH_DIR/docker/frankenphp/Dockerfile" "$BENCH_DIR/docker" > "$BUILD_LOG_DIR/frankenphp.log" 2>&1
    fi
    for fw in $FRAMEWORKS; do build_one "$fw"; done
}

start_server() { # fw [extra docker args...]
    local fw="$1"; shift
    docker rm -f "$SRV" > /dev/null 2>&1 || true
    docker run -d --name "$SRV" "${LABEL_FLAG[@]}" --cpuset-cpus="$SERVER_CPUS" "${LIMIT[@]}" \
        --memory=2g --ulimit nofile=65535:65535 -e FPM_WORKERS="$FPM_WORKERS" "$@" \
        "$(image_of "$fw")" > /dev/null
    local i
    for i in $(seq 1 60); do
        if tool curl -fsS -o /dev/null http://127.0.0.1:8080/hello 2> /dev/null; then return 0; fi
        sleep 0.5
    done
    log "$fw did not answer /hello within 30 s"
    docker logs "$SRV" 2>&1 | tail -20 >&2
    return 1
}

stop_server() { docker rm -f "$SRV" > /dev/null 2>&1 || true; }

# A short-lived container in the server's network namespace, on client CPUs.
tool() {
    docker run --rm "${LABEL_FLAG[@]}" --network "container:$SRV" --cpuset-cpus="$CLIENT_CPUS" "${LIMIT[@]}" \
        -v "$BENCH_DIR/docker/php:/bench-tools:ro" --entrypoint "" "$PHP_IMAGE" "$@"
}

server_cpu_usec() { docker exec "$SRV" sh -c 'grep ^usage_usec /sys/fs/cgroup/cpu.stat' | awk '{print $2}'; }

wrk_run() { # fw scenario duration outfile
    local path="${PATHS[$2]}" before after
    before=$(server_cpu_usec)
    docker run --rm "${LABEL_FLAG[@]}" --network "container:$SRV" --cpuset-cpus="$CLIENT_CPUS" "${LIMIT[@]}" \
        --ulimit nofile=65535:65535 "$WRK_IMAGE" \
        -t"$THREADS" -c"$CONNECTIONS" -d"$3"s --timeout 10s -s /bench/report.lua \
        "http://127.0.0.1:8080$path" > "$4.txt" 2>&1
    after=$(server_cpu_usec)
    local json
    json=$(sed -n 's/^JSON //p' "$4.txt")
    [ -n "$json" ] || { log "wrk gave no summary for $1 $2"; cat "$4.txt" >&2; return 1; }
    printf '{"framework":"%s","scenario":"%s","path":"%s","server_cpu_usec":%d,"loadavg":"%s","wrk":%s}\n' \
        "$1" "$2" "$path" "$((after - before))" "$(cut -d' ' -f1-3 /proc/loadavg)" "$json" > "$4.json"
}

environment() {
    local f="$OUT/raw/environment.json"
    mkdir -p "$OUT/raw"
    {
        echo "{"
        printf '"run_id":"%s","label":"%s","started_utc":"%s",\n' "$RUN_ID" "$LABEL" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
        printf '"settings":{"frameworks":"%s","scenarios":"%s","runs":%d,"duration_s":%d,"warmup_s":%d,"connections":%d,"threads":%d,"server_cpus":"%s","client_cpus":"%s","cpu_limit":"%s","fpm_workers":%d,"probe_requests":%d},\n' \
            "$FRAMEWORKS" "$SCENARIOS" "$RUNS" "$DURATION" "$WARMUP" "$CONNECTIONS" "$THREADS" "$SERVER_CPUS" "$CLIENT_CPUS" "$CPU_LIMIT" "$FPM_WORKERS" "$PROBE_REQUESTS"
        printf '"taphra_src":"%s","taphra_commit":"%s","taphra_src_sha256":"%s",\n' \
            "$(basename "$TAPHRA_SRC")" "$TAPHRA_COMMIT" "$(taphra_src_sha256)"
        # Last commit that changed the skeleton folder.
        printf '"taphra_skeleton_commit":"%s","taphra_skeleton_dirty":%s,\n' \
            "$(git -C "$TAPHRA_SKELETON" log -1 --format=%H -- . 2> /dev/null || echo unknown)" \
            "$( [ -z "$(git -C "$TAPHRA_SKELETON" status --porcelain -- . 2> /dev/null)" ] && echo false || echo true)"
        printf '"taphra_composer_version":"%s","taphra_console_version":"%s",\n' \
            "$(sed -n 's/^ *"version": *"\([^"]*\)".*/\1/p' "$TAPHRA_SRC/composer.json" | head -1)" \
            "$(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" "$TAPHRA_SRC/taphra/src/Console/Application.php" | head -1)"
        printf '"taphra_dirty":%s,\n' "$( [ -z "$(git -C "$TAPHRA_SRC" status --porcelain -- taphra packages composer.json 2> /dev/null)" ] && echo false || echo true)"
        printf '"bench_commit":"%s",\n' "$(git -C "$REPO_DIR" rev-parse HEAD 2> /dev/null || echo unknown)"
        printf '"cpu_model":"%s","cpus":%d,"mem_total_kb":%d,\n' "$(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2 | sed 's/^ //')" "$(nproc)" "$(awk '/MemTotal/{print $2}' /proc/meminfo)"
        printf '"kernel":"%s","docker":"%s",\n' "$(uname -r)" "$(docker version --format '{{.Server.Version}}')"
        printf '"loadavg_start":"%s",\n' "$(cut -d' ' -f1-3 /proc/loadavg)"
        printf '"php":"%s","nginx":"%s","wrk":"%s",\n' \
            "$(docker run --rm --entrypoint php "$PHP_IMAGE" -r 'echo PHP_VERSION;')" \
            "$(docker run --rm --entrypoint nginx "$PHP_IMAGE" -v 2>&1 | sed 's#.*/##')" \
            "$(docker run --rm --entrypoint cat "$WRK_IMAGE" /bench-wrk-version)"
        printf '"base_image":"%s",\n' "$(docker image inspect "$PHP_IMAGE" --format '{{.Id}}')"
        if docker image inspect "$FRANKENPHP_IMAGE" > /dev/null 2>&1; then
            printf '"frankenphp":"%s","frankenphp_php":"%s","frankenphp_image":"%s",\n' \
                "$(docker run --rm --entrypoint frankenphp "$FRANKENPHP_IMAGE" version | cut -d' ' -f1-2)" \
                "$(docker run --rm --entrypoint php "$FRANKENPHP_IMAGE" -r 'echo PHP_VERSION, PHP_ZTS ? " ZTS" : "";')" \
                "$(docker image inspect dunglas/frankenphp:1-php8.4-trixie --format '{{index .RepoDigests 0}}' 2> /dev/null || echo unknown)"
        fi
        printf '"php_base_image":"%s"\n' "$(docker image inspect php:8.4.28-fpm-trixie --format '{{index .RepoDigests 0}}' 2> /dev/null || echo unknown)"
        echo "}"
    } > "$f"
}

verify_fw() { # fw -> 0 if every scenario passes
    local fw="$1" dir="$OUT/raw/$fw"
    mkdir -p "$dir"
    tool php /bench-tools/verify.php http://127.0.0.1:8080 $SCENARIOS > "$dir/verify.jsonl" || {
        log "$fw failed verification:"; grep '"ok":false' "$dir/verify.jsonl" | cut -c1-400 >&2; return 1; }
}

verify() {
    environment
    local fw failed=0
    for fw in $FRAMEWORKS; do
        start_server "$fw" || { failed=1; continue; }
        if verify_fw "$fw"; then log "$fw: output ok"; else failed=1; fi
        stop_server
    done
    return $failed
}

probe_fw() { # peak memory and included files per request, separate pass
    local fw="$1" sc dir="$OUT/raw/$fw"
    # In worker mode the app stays loaded between requests: per-request peak memory and
    # included files do not mean the same thing, so they are not measured.
    if [[ "$fw" == *-worker ]]; then return 0; fi
    start_server "$fw" -e BENCH_PROBE=1 -v "$BENCH_DIR/docker/php/probe.php:/bench/probe.php:ro" || return 1
    for sc in $(scenarios_of "$fw"); do
        tool sh -c "for i in \$(seq 50); do curl -fsS -o /dev/null http://127.0.0.1:8080${PATHS[$sc]}; done"
        docker exec "$SRV" truncate -s 0 /var/log/bench-probe/probe.log
        tool sh -c "for i in \$(seq $PROBE_REQUESTS); do curl -fsS -o /dev/null http://127.0.0.1:8080${PATHS[$sc]}; done"
        docker exec "$SRV" cat /var/log/bench-probe/probe.log > "$dir/probe-$sc.jsonl"
        local name
        name="$(printf '%s' "${PATHS[$sc]}" | sed 's/[^A-Za-z0-9]\{1,\}/-/g; s/^-//; s/-$//')"
        docker exec "$SRV" cat "/var/log/bench-probe/files-$name.txt" > "$dir/included-files-$sc.txt"
    done
    stop_server
}

sizes_fw() {
    local fw="$1"
    docker run --rm "${LABEL_FLAG[@]}" "${LIMIT[@]}" --entrypoint php -v "$BENCH_DIR/docker/php:/bench-tools:ro" \
        "$(image_of "$fw")" /bench-tools/sizes.php /app/vendor > "$OUT/raw/$fw/sizes.json"
}

measure() {
    environment
    local fw sc round ok=""
    log "verify output"
    for fw in $FRAMEWORKS; do
        if start_server "$fw" && verify_fw "$fw"; then ok="$ok $fw"; fi
        stop_server
    done
    [ -n "$ok" ] || { log "no framework passed verification"; return 1; }
    for round in $(seq 1 "$RUNS"); do
        for fw in $ok; do
            log "round $round/$RUNS: $fw"
            printf 'round %d before: %s\n' "$round" "$(uptime)" >> "$OUT/raw/$fw/uptime.txt"
            start_server "$fw" || continue
            for sc in $(scenarios_of "$fw"); do
                wrk_run "$fw" "$sc" "$WARMUP" "$OUT/raw/$fw/$sc.warmup$round"
                wrk_run "$fw" "$sc" "$DURATION" "$OUT/raw/$fw/$sc.run$round"
            done
            stop_server
            printf 'round %d after:  %s\n' "$round" "$(uptime)" >> "$OUT/raw/$fw/uptime.txt"
        done
    done
    for fw in $ok; do
        log "probe and sizes: $fw"
        probe_fw "$fw"
        sizes_fw "$fw"
    done
    printf '%s\n' "$(cut -d' ' -f1-3 /proc/loadavg)" > "$OUT/raw/loadavg-end.txt"
    report
}

report() {
    docker run --rm "${LIMIT[@]}" --entrypoint php -v "$BENCH_DIR/tools:/bench-report:ro" -v "$OUT:/out" \
        --user "$(id -u):$(id -g)" "$PHP_IMAGE" /bench-report/report.php /out
    log "report written: $OUT/results.md"
}

mkdir -p "$OUT"
case "${1:-all}" in
    all) build; measure ;;
    build) build ;;
    verify) verify ;;
    measure) measure ;;
    report) report ;;
    *) sed -n '2,24p' "$0"; exit 2 ;;
esac
