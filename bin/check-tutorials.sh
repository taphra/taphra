#!/usr/bin/env bash
# Follows each tutorial in docs/tutorials/ step by step with
# test/tutorials/run.php: runs every command and writes every file it shows,
# in order, and compares the output with the output it prints.
#
#   bin/check-tutorials.sh [01 02 ...]
#
# Tutorials 03 and 05 talk to a local fake of the Anthropic API
# (test/templates/fake-anthropic.php) instead of the real one: no key, no
# network call to a provider.
#
# Needs PHP 8.2+ with pdo_sqlite, curl and posix, Composer, curl, setsid,
# network access to Packagist, and port 8000 free. Each tutorial runs in a
# new folder under $CHECK_WORK_DIR (default: a new temporary folder).
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WORK="${CHECK_WORK_DIR:-$(mktemp -d)}"
NUMBERS=("$@")
if [ ${#NUMBERS[@]} -eq 0 ]; then
    for f in "$ROOT"/docs/tutorials/[0-9][0-9]-*.md; do NUMBERS+=("$(basename "$f" | cut -c1-2)"); done
fi
unset APP_ENV IS_PRODUCTION
mkdir -p "$WORK"
echo "tutorial folders in $WORK"

failed=()
for n in "${NUMBERS[@]}"; do
    doc=$(ls "$ROOT"/docs/tutorials/"$n"-*.md)
    dir="$WORK/tutorial-$n"
    if [ -e "$dir" ]; then echo "$dir exists: remove it first" >&2; exit 2; fi
    extra=()
    if grep -q 'default_provider: anthropic' "$doc"; then extra=(--fake-anthropic=28990); fi
    php "$ROOT/test/tutorials/run.php" "$doc" "$dir" "${extra[@]}" || failed+=("$n")
done

if [ ${#failed[@]} -gt 0 ]; then
    echo "FAILED tutorials: ${failed[*]}"
    exit 1
fi
echo "all tutorials passed"
