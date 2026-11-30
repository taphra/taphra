#!/usr/bin/env bash
# Installs each starter template the way `composer create-project` does and
# checks every route it ships against a running server.
#
#   bin/check-templates.sh [skeleton api-starter ai-chat mcp-server]
#
# For each template: `composer create-project` from path repositories (the
# template folder and this checkout as taphra/taphra 1.0.0), then
# test/templates/check-<template>.sh against `php taphra serve`; then
# `composer install --no-dev` in the same app and the checks again.
#
# Needs PHP 8.2+ with pdo_sqlite and curl, Composer, curl, and network access
# to Packagist for the framework's dependencies. Apps are created under
# $CHECK_WORK_DIR (default: a new temporary folder), which is left in place.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
COMPOSER="${COMPOSER_BIN:-composer}"
WORK="${CHECK_WORK_DIR:-$(mktemp -d)}"
TEMPLATES=("$@")
[ ${#TEMPLATES[@]} -gt 0 ] || TEMPLATES=(skeleton api-starter ai-chat mcp-server)
unset APP_ENV IS_PRODUCTION

mkdir -p "$WORK"
echo "apps in $WORK"
failed=()
port=28100

for t in "${TEMPLATES[@]}"; do
    app="$WORK/$t"
    if [ -e "$app" ]; then echo "$app exists: remove it first" >&2; exit 2; fi
    trepo=$(printf '{"type":"path","url":"%s/templates/%s","options":{"symlink":false,"versions":{"taphra/%s":"1.0.0"}}}' "$ROOT" "$t" "$t")
    frepo=$(printf '{"type":"path","url":"%s","options":{"symlink":true}}' "$ROOT")

    echo "== $t: composer create-project"
    if ! $COMPOSER create-project "taphra/$t" "$app" --no-interaction --no-progress \
            --add-repository --repository "$trepo" --repository "$frepo" > "$WORK/$t.install.log" 2>&1; then
        cat "$WORK/$t.install.log"
        failed+=("$t (install)")
        continue
    fi
    grep -E 'Installing taphra/|post-install|✓' "$WORK/$t.install.log"

    for pass in dev no-dev; do
        if [ "$pass" = no-dev ]; then
            echo "== $t: composer install --no-dev"
            (cd "$app" && $COMPOSER install --no-dev --no-interaction --no-progress > "$WORK/$t.no-dev.log" 2>&1) \
                || { cat "$WORK/$t.no-dev.log"; failed+=("$t (install --no-dev)"); continue; }
        fi
        echo "== $t ($pass): checks"
        if ! bash "$ROOT/test/templates/check-$t.sh" "$app" "$port"; then
            failed+=("$t ($pass)")
        fi
        port=$((port + 10))
    done
done

if [ ${#failed[@]} -gt 0 ]; then
    echo "FAILED: ${failed[*]}"
    exit 1
fi
echo "all template checks passed"
