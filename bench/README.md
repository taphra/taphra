# Framework benchmark

This folder compares Taphra with other PHP frameworks on the same machine,
the same PHP build and the same web server setup. Every framework runs in its
own production mode, serves the same four pages with the same output, and is
measured the same way. The harness, the app code for every framework and the
raw output of every run are in this folder, so each number can be traced back
to a file and reproduced.

Results: [`results/`](results/). Each run has its own folder with
`results.md` (tables), `results.json` (every computed value), `raw/` (the
files the tables are computed from) and `build/` (the image build logs).

## Results

Run of 29 November 2026,
[`results/2026-11-29-final/results.md`](results/2026-11-29-final/results.md):
PHP 8.4.28, nginx 1.26.3 and php-fpm with 8 static workers on 4 CPUs, wrk on
4 other CPUs, 32 connections. Each value is the median of 3 runs of 30 s.
Taphra is 1.0.0, identified in raw/environment.json by the SHA-256 of its source (taphra_src_sha256).

Requests per second:

| Framework | hello | json | db | html |
|---|---:|---:|---:|---:|
| Plain PHP | 20,772 | 20,934 | 10,300 | 17,629 |
| Taphra 1.0.0 | 7,566 | 7,208 | 4,008 | 6,422 |
| Slim 4.15.3 | 5,360 | 5,302 | 4,662 | 4,588 |
| CodeIgniter 4.7.6 | 3,752 | 3,575 | 2,562 | 3,474 |
| Symfony 8.1.12 | 3,427 | 3,184 | 1,900 | 2,820 |
| Laravel 13.44.1 | 1,230 | 1,439 | 974 | 1,277 |

With its default persistent database handle, Taphra serves the `db` page at
5,128 requests per second. The main row opens a new connection per request,
like the other frameworks (see "Same database work" below).

Latency in ms, p50 / p99:

| Framework | hello | json | db | html |
|---|---:|---:|---:|---:|
| Plain PHP | 1.5 / 2.8 | 1.5 / 2.8 | 3.0 / 4.7 | 1.7 / 3.3 |
| Taphra 1.0.0 | 4.1 / 6.1 | 4.3 / 6.4 | 7.7 / 13.6 | 4.9 / 7.2 |
| Slim 4.15.3 | 5.8 / 8.6 | 5.9 / 8.6 | 6.8 / 9.3 | 6.9 / 9.6 |
| CodeIgniter 4.7.6 | 8.4 / 11.3 | 8.8 / 11.6 | 12.2 / 17.7 | 9.1 / 12.2 |
| Symfony 8.1.12 | 9.1 / 13.1 | 9.7 / 14.3 | 16.5 / 25.1 | 11.0 / 17.5 |
| Laravel 13.44.1 | 25.0 / 42.5 | 21.6 / 33.1 | 32.4 / 45.0 | 24.6 / 35.0 |

Footprint (ranges over the four pages):

| Framework | Composer packages | vendor size | files included per request | peak memory per request |
|---|---:|---:|---:|---:|
| Plain PHP | 0 | 0.0 MB | 1 to 3 | 348 to 368 KB |
| Taphra 1.0.0 | 26 | 6.1 MB | 55 to 75 | 396 to 428 KB |
| Slim 4.15.3 | 20 | 2.1 MB | 156 to 163 | 391 to 419 KB |
| CodeIgniter 4.7.6 | 3 | 4.0 MB | 121 to 139 | 459 to 497 KB |
| Symfony 8.1.12 | 52 | 14.3 MB | 211 to 381 | 513 to 628 KB |
| Laravel 13.44.1 | 77 | 28.1 MB | 393 to 435 | 662 to 873 KB |

No request failed in any run. Per-scenario tables with the lowest and
highest run, CPU time per request and bytes per response are in
`results.md`.

**Load on the machine.** The machine was not reserved: another process ran
unit tests from time to time. The 1-minute load average was 2.74 before the
run started. During the runs it was 8 to 17, most of it the benchmark itself
(8 php-fpm workers, 2 nginx workers and 4 wrk threads on 8 CPUs).
`raw/<framework>/uptime.txt` holds `uptime` before and after each framework
in each round, and every run file holds the load average at its end. In 17 of
the 25 measured cells all 3 runs are within 10% of the median; the lowest
single run is 25% below its median (Plain PHP, `db`). The median leaves such
runs out, but the spread is listed for every cell.

**CodeIgniter was measured twice.** The first measurement exposed a cache
problem in the CodeIgniter image (below); the fixed image was measured right
after the main run with the same settings. Both are in the run folder.

## Reproduce

Requirements: Linux, Docker, bash, GNU tar, and a machine with at least 8
CPUs that runs nothing else during the measurement.

```bash
bench/run.sh
```

This builds every image, checks every app's output, runs the full matrix and
writes `bench/results/<run id>/`. With the defaults it takes about an hour.
Other commands: `bench/run.sh build`, `bench/run.sh verify` (start each app
and check its output, no load), `bench/run.sh measure`, and
`OUT=<run folder> bench/run.sh report` (recompute the tables from `raw/`).

Settings are environment variables, all optional:

| Variable | Default | Meaning |
|---|---|---|
| `FRAMEWORKS` | `plain taphra taphra-pconn laravel symfony slim codeigniter` | apps to measure |
| `SCENARIOS` | `hello json db html` | pages to measure |
| `RUNS` / `DURATION` / `WARMUP` | `3` / `30` / `10` | measured runs, seconds per run, seconds of warm-up before each run |
| `CONNECTIONS` | `32` | open connections held by wrk |
| `SERVER_CPUS` / `CLIENT_CPUS` | `0-3` / `4-7` | CPUs for the app container and for wrk |
| `CPU_LIMIT` | none | extra `--cpus` cap on every container (only for trial runs on a shared machine) |
| `FPM_WORKERS` | `8` | static php-fpm workers, the same for every framework |
| `TAPHRA_SRC` | this repository | the `taphra/taphra` package to install: an export made with `git archive` (what Packagist serves), or a checkout; files marked `export-ignore` in its `.gitattributes` are left out either way |
| `TAPHRA_SKELETON` | `$TAPHRA_SRC/templates/skeleton`, else this repository's | the app skeleton, used unchanged |
| `TAPHRA_COMMIT` | `git rev-parse HEAD` of `TAPHRA_SRC` | commit to record when `TAPHRA_SRC` is an export |
| `OUT` | `bench/results/<UTC time>` | where the run is written |

To measure another Taphra version, for example a release candidate:

```bash
git -C /path/to/checkout archive --format=tar HEAD | tar -x -C /path/to/export
TAPHRA_SRC=/path/to/export TAPHRA_COMMIT=$(git -C /path/to/checkout rev-parse HEAD) \
TAPHRA_SKELETON=/path/to/checkout/templates/skeleton bench/run.sh
```

The run records the commit, a SHA-256 of the package content that went
into the image, and the skeleton's commit.

## What is measured

Four pages, the same URL in every framework, each written the way that
framework's documentation writes it (its router, controllers, response
objects, database layer and template engine):

| Scenario | URL | Response |
|---|---|---|
| `hello` | `/hello` | `Hello, World!` as `text/plain` |
| `json` | `/json/bench` | `{"message":"Hello, bench!"}`, the name taken from the route parameter |
| `db` | `/db` | one row of a 10,000-row SQLite table, chosen with `mt_rand(1, 10000)`, as `{"id":…,"random_number":…}`, read through the framework's database layer |
| `html` | `/html` | an HTML page from a layout and a view: title and a list of 20 items, each item text containing `< > & " '`, escaped by the template layer |

For each framework and scenario the tables report: requests per second,
latency at the 50th and 99th percentile, CPU time the app container used per
request (nginx and php-fpm together, from the container's cgroup), bytes per
response, and errors. For each framework they also report: peak PHP memory
per request (`memory_get_peak_usage()`), number of PHP files included per
request (`count(get_included_files())`), Composer packages in the production
install, and the size of `vendor/` on disk.

## Method

**Same runtime for everyone.** One base image
([`docker/php/Dockerfile`](docker/php/Dockerfile)) built from
`php:8.4.28-fpm-trixie`, with the `intl` extension (CodeIgniter needs it) and
nginx from Debian. Every framework image is built from it.

- `php.ini-production`, plus [`docker/php/php.ini`](docker/php/php.ini):
  OPcache on with `validate_timestamps=0`, 256 MB, 50,000 files, JIT off,
  `realpath_cache_size=4096K`. No preloading for any framework.
- php-fpm: one static pool of 8 workers (`pm = static`), unix socket, no
  access log ([`docker/php/fpm-pool.conf`](docker/php/fpm-pool.conf)).
- nginx 1.26 in the same container: 2 workers, keep-alive, no access log
  ([`docker/php/nginx.conf`](docker/php/nginx.conf)). The only per-framework
  nginx part is the document root and the front-controller rule, taken from
  each framework's nginx example (`apps/*/bench-nginx.conf`).
- Composer: `composer install --no-dev --classmap-authoritative` for every
  framework, then that framework's own production step (below).

**Same load.** wrk 4.2.0 in its own container
([`docker/wrk/`](docker/wrk/)), sharing the app container's network
namespace (loopback, no Docker bridge), pinned to other CPUs than the app
(`--cpuset-cpus`). 4 threads, 32 keep-alive connections. Each scenario gets
a 10 s warm-up (not counted), then a 30 s measured run. This repeats in 3
rounds; in each round every framework is started fresh, warmed up and
measured on all scenarios, one framework at a time, so slow drift on the
machine spreads over all frameworks instead of landing on one. The tables
show the median of the 3 runs and the lowest and highest run.

**Same output, checked.** Before any load,
[`docker/php/verify.php`](docker/php/verify.php) requests every page of every
framework and checks status, content type and body: exact text and JSON,
that the database row matches the SQLite file and that the id changes from
request to request, and for the HTML page the doctype, the layout elements,
the title and exactly 20 items, each escaped. A framework that fails is not
measured. During the runs wrk counts every non-2xx response, timeout and
socket error, and the tables show them. The HTML page is 1,940 bytes in
every framework.

**Stateless pages.** No scenario starts a session, sets a cookie or checks a
CSRF token, in any framework. In Laravel this means the routes are in
`routes/api.php` (the `api` middleware group, with no URL prefix), not in the
`web` group, which would start a session on every request.

**Same database work.** Every framework opens a new SQLite connection per
request, the default of PDO, Laravel, Doctrine and CodeIgniter. Taphra's
default is a persistent PDO handle (`persistent` defaults to `true` in
`DatabaseConnection::load()`); the main rows use `persistent: false` so the
comparison holds the connection policy equal, and the row "Taphra,
persistent DB handle" shows Taphra with its default.

**Memory and included files** come from a separate pass, not the timed runs:
the app is started with an `auto_prepend_file`
([`docker/php/probe.php`](docker/php/probe.php)) that records
`memory_get_peak_usage()` and `count(get_included_files())` at the very end
of each request (after the framework's own shutdown functions), and each
page is requested 50 times to warm up and then 200 times to measure. The
tables show the median. Peak memory counts the PHP heap of one request;
compiled code lives in OPcache shared memory and is not part of it.

**Footprint** ([`docker/php/sizes.php`](docker/php/sizes.php)) counts the
packages in `vendor/composer/installed.json` of the production install and
the bytes of every file under `vendor/`.

## Frameworks

Each app folder holds the full app source (without `vendor/`). Laravel,
Symfony and CodeIgniter were created with `composer create-project`; what was
added for the benchmark is the four routes, their controllers and templates,
and the production steps in the `Dockerfile` (the table below). Each folder's
`composer.lock` pins every dependency to the version that was measured.

| App | Created with | Production steps (in its `Dockerfile`) | Database layer | Templates |
|---|---|---|---|---|
| Plain PHP ([`apps/plain`](apps/plain)) | written by hand, no Composer | none | PDO | PHP files with `htmlspecialchars()` |
| Taphra ([`apps/taphra`](apps/taphra)) | the repository's `templates/skeleton`, unchanged (see below) | production mode (no `APP_ENV`), `php taphra optimize` | DataStore, `WorldsDataStore::findById()` | `.tpl.php` view in a `.lyt.php` layout, `e()` |
| Laravel ([`apps/laravel`](apps/laravel)) | `composer create-project laravel/laravel` | `APP_ENV=production`, `APP_DEBUG=false`, `php artisan optimize` (config, event, route and view caches) | Eloquent, `World::find()` | Blade, `@extends` layout |
| Symfony ([`apps/symfony`](apps/symfony)) | `composer create-project symfony/skeleton`, then `composer require symfony/twig-bundle symfony/orm-pack` | `APP_ENV=prod`, `composer dump-env prod`, `cache:clear` (warms the prod cache) | Doctrine ORM, repository `find()` | Twig, `{% extends %}` layout |
| Slim 4 ([`apps/slim`](apps/slim)) | `composer require slim/slim slim/psr7 php-di/php-di slim/twig-view` | compiled PHP-DI container, FastRoute cache file, Twig cache, error details off | PDO from the container (Slim has no database layer) | Twig-View, `{% extends %}` layout |
| CodeIgniter 4 ([`apps/codeigniter`](apps/codeigniter)) | `composer create-project codeigniter4/appstarter` | `CI_ENVIRONMENT=production`, `php spark optimize` (config and file locator caches), each bench page served once at build time to fill the config cache (see below) | CodeIgniter Model, `find()`, SQLite3 driver | View layouts, `extend()` / `section()`, `esc()` |

Files left out of the committed skeletons because they play no part at
runtime: tests, front-end build files, editor settings, readme files.
`.env` files are not committed; each `Dockerfile` writes the production one.

### CodeIgniter config cache

With `spark optimize`, CodeIgniter keeps its config objects in
`writable/cache/FactoriesCache_config`, a PHP file it writes at run time and
grows each time a request needs a config class the file does not hold yet.
With `opcache.validate_timestamps=0`, OPcache keeps the first version of that
file it compiles. In the first full run the first page measured was `hello`,
so the cached version lacked the configs the other pages need, and every
`json`, `db` and `html` request rewrote the file (it stayed at about 2 of the
4 CPUs, waiting on the writes). The CodeIgniter image now serves each bench
page once during the build, so it ships with a complete cache file, as a
deploy that warms its caches before taking traffic would. The run folder
keeps both: the row "CodeIgniter" is the warmed image, measured right after
the main run in the same conditions, and "CodeIgniter, config cache filled at
run time" is the first measurement. A check after the fix found no framework
writing any file during steady load.

### Taphra

Taphra is installed from `TAPHRA_SRC`, the `taphra/taphra` package as
Composer gets it from Packagist (an export of the repository without the
files `.gitattributes` marks `export-ignore`). The app is the repository's
`templates/skeleton`, unchanged, with the four bench pages added from
[`apps/taphra/overlay`](apps/taphra/overlay): two controllers, a DataStore, a
view, a layout, and `routes.yml` / `databases.yml` with the skeleton's own
entries plus the bench ones. `run.sh` streams the package, the skeleton and
`apps/taphra/` as one Docker build context.

The build ([`apps/taphra/Dockerfile`](apps/taphra/Dockerfile)) changes one
thing in the skeleton's `composer.json`: a path repository for
`taphra/taphra` with `symlink: false`, so the package is copied into
`vendor/` as a Packagist install would put it there. Then it runs
`composer install --no-dev --classmap-authoritative`, the skeleton's
`post-create-project-cmd` (what `composer create-project` runs: secret key in
`.env`, writable `app/tmp/` folders) and `php taphra optimize`. `APP_ENV` is
not set, which the skeleton documents as production mode. The nginx rule is
the one in the skeleton's README (`try_files $uri /index.php$is_args$args`).
Taphra's third-party dependencies resolve at build time; the versions used
are in each run's `results.json`.

The compiled file from `php taphra optimize` is what the app runs on: in the
probe pass every Taphra page includes `app/tmp/tphr_frozen.php` and no file
of `symfony/yaml` or of `app/tmp/config_cache/`
(`results/2026-11-29-final/raw/taphra/included-files-*.txt`).

Taphra adds four security headers to every response by default
(`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`,
`X-XSS-Protection`); they are counted in its bytes per response.

## Limits

- Client and server run on one machine. They use separate CPUs but share the
  L3 cache, memory bandwidth and kernel. The machine is a virtual machine;
  results from another machine will differ, and only the ratios between
  frameworks on the same run should be compared.
- wrk holds a fixed number of connections and sends the next request when a
  response arrives (closed loop). Latency here is latency at saturation, with
  requests queuing for a free php-fpm worker; it is not the latency of a
  lightly loaded server.
- The SQLite file is small and sits in the page cache, so the `db` scenario
  measures the database layer, not disk or network I/O. A networked database
  adds round trips that are the same for every framework.
- No OPcache preloading, no JIT, no APCu, for any framework. FrankenPHP
  worker mode, Laravel Octane and similar long-running modes are not part of
  this run; they need a different server per framework and are left for a
  later run.
- Cold start (the first request after a deploy) is not measured; every run
  starts after a warm-up.
