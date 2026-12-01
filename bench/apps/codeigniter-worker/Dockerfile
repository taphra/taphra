# Worker-mode variant: the finished /app of the php-fpm image, plus CodeIgniter's own worker
# entry point from its installer (php spark worker:install). Its generated Caddyfile is
# replaced by the benchmark's, which has no compression and no file watching, like every other app.
ARG APP_IMAGE
ARG RUNTIME_IMAGE=taphra-bench/frankenphp:8.4
FROM ${APP_IMAGE} AS app
# Worker mode requires the config and file-locator caches off (CodeIgniter refuses to start
# otherwise), so the two flags that `php spark optimize` turned on are turned off again and
# their cache files removed. The rest of the production build stays as it is.
RUN php spark worker:install --force && rm -f Caddyfile \
    && sed -i -e 's/public bool $configCacheEnabled = true;/public bool $configCacheEnabled = false;/' \
              -e 's/public bool $locatorCacheEnabled = true;/public bool $locatorCacheEnabled = false;/' app/Config/Optimize.php \
    && grep -q 'configCacheEnabled = false' app/Config/Optimize.php \
    && rm -f writable/cache/FactoriesCache_config writable/cache/FileLocatorCache

FROM ${RUNTIME_IMAGE}
COPY --from=app /app /app
COPY Caddyfile.bench /app/Caddyfile.bench
