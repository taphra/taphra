# Framework benchmark

This folder compares Taphra with other PHP frameworks on the same machine and
the same PHP version, in two server setups: nginx with php-fpm, where the app
boots on every request, and FrankenPHP in worker mode, where it boots once. Every framework runs in its
own production mode, serves the same four pages with the same output, and is
measured the same way. The harness, the app code for every framework and the
raw output of every run are in this folder, so each number can be traced back
to a file and reproduced.

Results: [`results/`](results/). Each run has its own folder with
`results.md` (tables), `results.json` (every computed value), `raw/` (the
files the tables are computed from) and `build/` (the image build logs).

## Results

Run of 1 December 2026,
[`results/2026-12-01-worker/results.md`](results/2026-12-01-worker/results.md),
on PHP 8.4.28. Each value is the median of 3 runs of 30 s, with wrk on 4 CPUs
and the app on 4 others, 32 connections. Taphra is 1.0.0: the run measured the
main branch, whose framework code is identical to the 1.0.0 tag (only
documentation changed since), identified in `raw/environment.json` by the
SHA-256 of its source (`taphra_src_sha256`). The run of 29 November 2026 with
php-fpm only is kept in [`results/2026-11-29-final/`](results/2026-11-29-final/).

### php-fpm

nginx 1.26.3 and php-fpm with 8 static workers; the app boots on every request.

Requests per second:

| Framework | hello | json | db | html |
|---|---:|---:|---:|---:|
| Plain PHP | 22,320 | 21,678 | 10,795 | 17,878 |
| Taphra 1.0.0 | 7,670 | 7,675 | 4,241 | 6,518 |
| Slim 4.15.3 | 5,757 | 5,579 | 4,729 | 4,895 |
| CodeIgniter 4.7.6 | 3,919 | 3,705 | 2,600 | 3,535 |
| Symfony 8.1.12 | 3,593 | 3,356 | 1,926 | 2,929 |
| Laravel 13.44.1 | 1,413 | 1,510 | 917 | 1,345 |

With its default persistent database handle, Taphra serves the `db` page at
5,137 requests per second. The main row opens a new connection per request,
like the other frameworks (see "Same database work" below).

Latency in ms, p50 / p99:

| Framework | hello | json | db | html |
|---|---:|---:|---:|---:|
| Plain PHP | 1.4 / 2.5 | 1.4 / 2.7 | 2.9 / 4.4 | 1.7 / 3.0 |
| Taphra 1.0.0 | 4.1 / 5.9 | 4.0 / 5.9 | 7.4 / 10.0 | 4.8 / 6.9 |
| Slim 4.15.3 | 5.5 / 7.4 | 5.6 / 8.3 | 6.6 / 9.1 | 6.4 / 8.9 |
| CodeIgniter 4.7.6 | 8.0 / 10.7 | 8.5 / 11.8 | 12.1 / 16.9 | 8.9 / 12.2 |
| Symfony 8.1.12 | 8.8 / 12.1 | 9.4 / 12.5 | 16.3 / 23.1 | 10.7 / 14.7 |
| Laravel 13.44.1 | 22.2 / 31.0 | 20.7 / 29.4 | 34.5 / 47.1 | 23.2 / 33.4 |

Footprint (ranges over the four pages):

| Framework | Composer packages | vendor size | files included per request | peak memory per request |
|---|---:|---:|---:|---:|
| Plain PHP | 0 | 0.0 MB | 1 to 3 | 348 to 368 KB |
| Taphra 1.0.0 | 26 | 6.3 MB | 55 to 77 | 396 to 428 KB |
| Slim 4.15.3 | 20 | 2.1 MB | 156 to 163 | 391 to 419 KB |
| CodeIgniter 4.7.6 | 3 | 4.0 MB | 121 to 139 | 459 to 497 KB |
| Symfony 8.1.12 | 52 | 14.3 MB | 211 to 381 | 513 to 628 KB |
| Laravel 13.44.1 | 77 | 28.1 MB | 393 to 435 | 662 to 873 KB |

### Worker mode

FrankenPHP 1.14.0 (PHP 8.4.28, thread-safe build) with 8 PHP workers; the app
boots once per worker and stays in memory between requests. Every framework
with an official worker mode is included; Slim has none. Each worker image
runs the same app as its php-fpm image (see "Worker mode" under Method).

Requests per second:

| Framework | hello | json | db | html |
|---|---:|---:|---:|---:|
| Plain PHP, worker mode | 16,561 | 15,302 | 7,010 | 14,064 |
| Taphra 1.0.0, worker mode | 10,753 | 10,424 | 5,406 | 8,939 |
| Symfony 8.1.12, worker mode | 7,758 | 7,266 | 5,786 | 6,848 |
| Laravel 13.44.1, worker mode (Octane 2.26.0) | 2,812 | 2,945 | 2,421 | 2,586 |
| CodeIgniter 4.7.6, worker mode | 2,692 | 2,564 | 1,996 | 2,378 |

Latency in ms, p50 / p99:

| Framework | hello | json | db | html |
|---|---:|---:|---:|---:|
| Plain PHP, worker mode | 1.9 / 5.2 | 2.0 / 6.0 | 4.4 / 9.2 | 2.2 / 6.2 |
| Taphra 1.0.0, worker mode | 2.9 / 7.3 | 3.0 / 7.7 | 5.8 / 11.3 | 3.6 / 8.5 |
| Symfony 8.1.12, worker mode | 4.1 / 9.4 | 4.4 / 9.9 | 5.5 / 12.0 | 4.7 / 10.3 |
| Laravel 13.44.1, worker mode (Octane 2.26.0) | 11.0 / 23.6 | 10.5 / 23.1 | 12.9 / 25.3 | 12.0 / 24.6 |
| CodeIgniter 4.7.6, worker mode | 11.5 / 23.5 | 12.1 / 24.5 | 15.7 / 27.6 | 13.1 / 24.7 |

Worker mode against php-fpm, the same framework in the same run (requests per
second in worker mode divided by requests per second on php-fpm, from the
rounded values in the tables above):

| Framework | hello | json | db | html |
|---|---:|---:|---:|---:|
| Plain PHP | 0.74x | 0.71x | 0.65x | 0.79x |
| Taphra 1.0.0 | 1.40x | 1.36x | 1.27x | 1.37x |
| Symfony 8.1.12 | 2.16x | 2.17x | 3.00x | 2.34x |
| Laravel 13.44.1 | 1.99x | 1.95x | 2.64x | 1.92x |
| CodeIgniter 4.7.6 | 0.69x | 0.69x | 0.77x | 0.67x |

How to read it: worker mode saves the work of booting the framework on every
request, and FrankenPHP itself costs more per request than nginx with php-fpm
on these small pages (plain PHP, which boots nothing, is slower in worker
mode). A framework gains in worker mode when its boot costs more than that
difference. Taphra does little at boot, so it has less to save than Symfony and Laravel,
and it is still the fastest framework in worker mode on three of the four
pages; Symfony is faster on the `db` page. On the hello, json and html pages,
Taphra on php-fpm serves within 6% of Symfony in worker mode (Symfony is 27%
faster on `db`), and on every page more than Laravel with Octane.
CodeIgniter is slower in worker mode than on php-fpm here; its worker mode
requires turning off two caches its php-fpm setup uses (below).

Peak memory and included files per request are not measured in worker mode:
the app stays loaded between requests, so they do not mean the same thing.
Laravel's worker image adds Octane: 80 Composer packages and 28.6 MB of
`vendor/`; the other worker images have the same packages as their php-fpm
images.

No request failed in any run. Per-scenario tables with the lowest and highest
run, CPU time per request and bytes per response are in `results.md`.

**Load on the machine.** The machine was not reserved: other projects' idle
containers ran on it. The 1-minute load average was 2.86 before the run
started and 5.2 to 11.1 at the end of the measured runs, most of it the
benchmark itself (the app's workers, the web server and 4 wrk threads on 8
CPUs). `raw/<framework>/uptime.txt` holds `uptime` before and after each
framework in each round, and every run file holds the load average at its end.
In 41 of the 45 measured cells all 3 runs are within 10% of the median; the
lowest single run is 12% below its median (Laravel on php-fpm, `json`).

## Reproduce

Requirements: Linux, Docker, bash, GNU tar, and a machine with at least 8
CPUs that runs nothing else during the measurement.

```bash
bench/run.sh
```

This builds every image, checks every app's output, runs the full matrix and
writes `bench/results/<run id>/`. With the defaults it takes about an hour and a half.
Other commands: `bench/run.sh build`, `bench/run.sh verify` (start each app
and check its output, no load), `bench/run.sh measure`, and
`OUT=<run folder> bench/run.sh report` (recompute the tables from `raw/`).

Settings are environment variables, all optional:

| Variable | Default | Meaning |
|---|---|---|
| `FRAMEWORKS` | `plain taphra taphra-pconn laravel symfony slim codeigniter plain-worker taphra-worker laravel-worker symfony-worker codeigniter-worker` | apps to measure; `<name>-worker` is the same app in FrankenPHP worker mode |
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

**Worker mode.** Each `<name>-worker` image copies the finished `/app` of
`<name>`'s php-fpm image (same code, same Composer install, same production
steps) onto a FrankenPHP base ([`docker/frankenphp/`](docker/frankenphp/)):
`dunglas/frankenphp:1-php8.4-trixie`, FrankenPHP 1.14.0 with PHP 8.4.28, the
same `php.ini` settings and the same SQLite file as the php-fpm base, plus
`intl` and `pcntl`. The server settings are shared
([`Caddyfile.common`](docker/frankenphp/Caddyfile.common)): no admin API, no
HTTPS, no access log, and 8 PHP threads, all of them workers. Each framework
runs in worker mode the way its own documentation sets it up, with its
defaults:

- **Taphra:** the skeleton's `app/Static/frankenphp-worker.php`. It resets
  per-request state and drops its database handles before each request, so
  the `db` page opens a new SQLite connection per request, as on php-fpm.
  Workers are never restarted.
- **Symfony:** `public/index.php` as the worker file; `symfony/runtime`
  switches to its FrankenPHP worker runner. It restarts each worker after 500
  requests (its default).
- **Laravel:** Octane 2.26.0, added with Composer, started with
  `php artisan octane:frankenphp --workers=8 --max-requests=500 --log-level=WARN`.
  The log level turns off the per-request access log, which no other app
  writes; the rest are Octane's defaults: a worker reloads after 500 requests,
  and database connections stay open between requests (Octane's
  `DisconnectFromDatabases` listener is off by default).
- **CodeIgniter:** the worker entry point from `php spark worker:install`. Its
  worker mode refuses to start with the config cache and the file-locator
  cache on, so the two flags `php spark optimize` turned on are turned off
  again ([`apps/codeigniter-worker/Dockerfile`](apps/codeigniter-worker/Dockerfile));
  its generated Caddyfile, which compresses responses and watches files, is
  replaced by the shared one. It calls `reconnect()` on its database
  connections and collects garbage after every request (its defaults).
- **Plain PHP:** the same `index.php`, required for each request inside
  FrankenPHP's worker loop.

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
