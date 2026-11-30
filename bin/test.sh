#!/usr/bin/env bash
# Run the Taphra test suite inside a PHP 8.2 Docker container.
#
# WHY THIS EXISTS
# ---------------
# composer.json requires PHP >= 8.2 and PHPUnit ^11. This script runs the
# suites on PHP 8.2 in Docker, whatever PHP the machine has.
#
# HOW IT WORKS
# ------------
# A named Docker volume  taphra_vendor_82  holds the PHP 8.2 vendor directory.
# The volume keeps its own copy of composer.json and a lock resolved on PHP 8.2
# (vendor/composer-php.json and .lock): the host composer.lock is not in git
# and may have been resolved on a newer PHP (Symfony 8 needs PHP 8.4), which
# composer install refuses on 8.2.
# On first run:  git + zip are installed in the container, then composer update
#                resolves for PHP 8.2 and populates the volume (one-time cost).
# On later runs: composer install from the volume's lock is a near-instant
#                no-op; composer.json changes trigger composer update again.
# The host vendor/ and composer.lock are NOT touched; the volume shadows vendor/.
#
# USAGE
# -----
#   bin/test.sh                         # run unit + integration suites
#   bin/test.sh unit                    # unit suite only
#   bin/test.sh integration             # integration suite (pdo_sqlite required — included in image)
#   bin/test.sh pg                      # PostgreSQL suite (starts a throwaway postgres:16 container)
#   bin/test.sh "unit integration"      # multiple suites (space-separated, quoted)
#   bin/test.sh "" "--filter MyTest"    # extra phpunit flags (empty first arg = default suites)
#   bin/test.sh pg "--filter MyTest"    # extra flags work with the pg suite too
#
# DOCKER IMAGES
# -------------
# Default suites use php:8.2-cli (pdo_sqlite included).
# The pg suite builds taphra-test-pg:8.2 once from bin/docker/Dockerfile.pg
# (php:8.2-cli + pdo_pgsql) and starts postgres:16-alpine on a private network
# that is torn down when the run ends.
#
# VOLUME CLEANUP (reset vendor to a clean state)
# --------------
#   docker volume rm taphra_vendor_82

set -euo pipefail

DOCKER_IMAGE="php:8.2-cli"
PG_PHP_IMAGE="taphra-test-pg:8.2"
PG_IMAGE="postgres:16-alpine"
VENDOR_VOLUME="taphra_vendor_82"
SUITES="${1:-unit integration}"
EXTRA_FLAGS="${2:-}"

REPO_ROOT="$(cd "$(dirname "$0")/.." && pwd)"

echo "▶  Running Taphra tests in Docker"
echo "   Suites : ${SUITES}"
echo "   Repo   : ${REPO_ROOT}"
echo ""

# Run composer install (no-op when the vendor volume is populated) + phpunit
# inside the given image. Extra docker-run flags follow the image name.
php_run() {
  local image="$1"; shift
  docker run --rm "$@" \
    --volume "${REPO_ROOT}:/app" \
    --volume "${VENDOR_VOLUME}:/app/vendor" \
    --workdir /app \
    "${image}" \
    sh -c '
      set -e
      if [ ! -f vendor/autoload.php ] && ! php -m | grep -qi "^zip$"; then
        echo "── apt-get: git + zip (first run) ───────────────────────────────────────"
        apt-get update -qq
        apt-get install -y -q git zip unzip libzip-dev
        docker-php-ext-install zip > /dev/null
      fi
      echo "── composer install ──────────────────────────────────────────────────────"
      if ! command -v composer >/dev/null 2>&1; then
        php -r "copy(\"https://getcomposer.org/installer\", \"/tmp/composer-setup.php\");"
        php /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
      fi
      export COMPOSER=vendor/composer-php.json
      if [ -f vendor/composer-php.lock ] && cmp -s composer.json vendor/composer-php.json; then
        composer install --no-interaction --prefer-dist --quiet
      else
        cp composer.json vendor/composer-php.json
        composer update --no-interaction --prefer-dist --quiet
      fi
      echo "   Done."
      echo ""
      SUITE_ARG=""
      SUITE_ARG="--testsuite $(echo '"${SUITES}"' | tr " " ",")"
      echo "── phpunit ───────────────────────────────────────────────────────────────"
      php vendor/bin/phpunit --configuration test/phpunit.xml ${SUITE_ARG} '"${EXTRA_FLAGS}"'
    '
}

if [ "${SUITES}" = "pg" ]; then
  # ── PostgreSQL suite: throwaway postgres container + PHP image with pdo_pgsql ──
  if ! docker image inspect "${PG_PHP_IMAGE}" > /dev/null 2>&1; then
    echo "── building ${PG_PHP_IMAGE} (one-time) ───────────────────────────────────"
    docker build -q -t "${PG_PHP_IMAGE}" -f "${REPO_ROOT}/bin/docker/Dockerfile.pg" "${REPO_ROOT}/bin/docker"
  fi
  NET="taphra_pg_net_$$"
  PG="taphra_pg_$$"
  cleanup() {
    docker rm -f "${PG}" > /dev/null 2>&1 || true
    docker network rm "${NET}" > /dev/null 2>&1 || true
  }
  trap cleanup EXIT
  docker network create "${NET}" > /dev/null
  docker run -d --rm --name "${PG}" --network "${NET}" \
    -e POSTGRES_USER=taphra -e POSTGRES_PASSWORD=taphra -e POSTGRES_DB=taphra_test \
    "${PG_IMAGE}" > /dev/null
  echo "── waiting for postgres ──────────────────────────────────────────────────"
  for i in $(seq 1 30); do
    if docker exec "${PG}" pg_isready -U taphra -d taphra_test > /dev/null 2>&1; then break; fi
    sleep 1
  done
  php_run "${PG_PHP_IMAGE}" --network "${NET}" \
    -e TAPHRA_PG_HOST="${PG}" -e TAPHRA_PG_PORT=5432 -e TAPHRA_PG_DB=taphra_test \
    -e TAPHRA_PG_USER=taphra -e TAPHRA_PG_PASSWORD=taphra
else
  php_run "${DOCKER_IMAGE}"
fi
