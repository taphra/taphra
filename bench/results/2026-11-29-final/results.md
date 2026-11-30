# Benchmark results: 2026-11-29-final (final run)

PHP 8.4.28, nginx 1.26.3, wrk wrk-4.2.0-r2. AMD EPYC-Rome Processor, 8 CPUs, 15.2 GB RAM, kernel 6.8.0-151-generic, Docker 29.1.3.

App container on CPUs 0-3, wrk on CPUs 4-7 (4 threads, 32 connections). 8 php-fpm workers (static). 3 runs of 30 s per scenario after a 10 s warm-up; each value in the tables is the median over the runs. Load average at start 2.74 2.81 2.59, at end 3.38 7.30 8.84. Taphra 1.0.0 (composer.json version 1.0.0, console version 1.0.0, content sha256 84e6b18e7f343db6), with its skeleton starter.

## Requests per second

| Framework | Plain-text hello | JSON with a route parameter | One SQLite row as JSON | HTML page, layout and 20 escaped items |
|---|---:|---:|---:|---:|
| Plain PHP | 20,772 | 20,934 | 10,300 | 17,629 |
| Taphra 1.0 | 7,566 | 7,208 | 4,008 | 6,422 |
| Taphra 1.0, persistent DB handle | not measured | not measured | 5,128 | not measured |
| Laravel 13.44.1 | 1,230 | 1,439 | 974 | 1,277 |
| Symfony 8.1.12 | 3,427 | 3,184 | 1,900 | 2,820 |
| Slim 4.15.3 | 5,360 | 5,302 | 4,662 | 4,588 |
| CodeIgniter 4.7.6 | 3,752 | 3,575 | 2,562 | 3,474 |
| CodeIgniter 4.7.6, config cache filled at run time | 3,711 | 1,149 | 646 | 1,072 |

## Plain-text hello

| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |
|---|---:|---:|---:|---:|---:|---:|---:|
| Plain PHP | 20,772 | 18,610 to 22,050 | 1.46 | 2.83 | 0.177 | 187 | 0 |
| Taphra 1.0 | 7,566 | 6,939 to 7,654 | 4.14 | 6.08 | 0.513 | 320 | 0 |
| Slim 4.15.3 | 5,360 | 4,419 to 5,376 | 5.85 | 8.59 | 0.732 | 186 | 0 |
| CodeIgniter 4.7.6 | 3,752 | 3,617 to 3,933 | 8.40 | 11.32 | 1.055 | 233 | 0 |
| CodeIgniter 4.7.6, config cache filled at run time | 3,711 | 3,629 to 3,759 | 8.41 | 12.69 | 1.051 | 233 | 0 |
| Symfony 8.1.12 | 3,427 | 3,205 to 3,539 | 9.15 | 13.09 | 1.146 | 221 | 0 |
| Laravel 13.44.1 | 1,230 | 1,125 to 1,503 | 24.99 | 42.54 | 3.079 | 221 | 0 |

## JSON with a route parameter

| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |
|---|---:|---:|---:|---:|---:|---:|---:|
| Plain PHP | 20,934 | 18,695 to 20,954 | 1.46 | 2.78 | 0.176 | 193 | 0 |
| Taphra 1.0 | 7,208 | 5,728 to 7,434 | 4.34 | 6.44 | 0.532 | 341 | 0 |
| Slim 4.15.3 | 5,302 | 5,021 to 5,369 | 5.91 | 8.62 | 0.733 | 193 | 0 |
| CodeIgniter 4.7.6 | 3,575 | 3,569 to 3,621 | 8.76 | 11.62 | 1.109 | 254 | 0 |
| Symfony 8.1.12 | 3,184 | 3,161 to 3,314 | 9.71 | 14.25 | 1.200 | 227 | 0 |
| Laravel 13.44.1 | 1,439 | 1,400 to 1,580 | 21.56 | 33.09 | 2.674 | 227 | 0 |
| CodeIgniter 4.7.6, config cache filled at run time | 1,149 | 1,109 to 1,164 | 26.99 | 48.23 | 1.787 | 254 | 0 |

## One SQLite row as JSON

| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |
|---|---:|---:|---:|---:|---:|---:|---:|
| Plain PHP | 10,300 | 7,731 to 10,376 | 3.03 | 4.69 | 0.366 | 198 | 0 |
| Taphra 1.0, persistent DB handle | 5,128 | 4,534 to 5,151 | 6.12 | 8.68 | 0.772 | 346 | 0 |
| Slim 4.15.3 | 4,662 | 4,364 to 4,717 | 6.75 | 9.30 | 0.844 | 198 | 0 |
| Taphra 1.0 | 4,008 | 3,651 to 4,188 | 7.72 | 13.57 | 0.963 | 346 | 0 |
| CodeIgniter 4.7.6 | 2,562 | 2,439 to 2,665 | 12.21 | 17.73 | 1.550 | 259 | 0 |
| Symfony 8.1.12 | 1,900 | 1,866 to 1,915 | 16.47 | 25.09 | 2.075 | 232 | 0 |
| Laravel 13.44.1 | 974 | 949 to 1,023 | 32.36 | 45.05 | 4.035 | 232 | 0 |
| CodeIgniter 4.7.6, config cache filled at run time | 646 | 642 to 661 | 48.16 | 112.42 | 2.926 | 259 | 0 |

## HTML page, layout and 20 escaped items

| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |
|---|---:|---:|---:|---:|---:|---:|---:|
| Plain PHP | 17,629 | 14,320 to 17,739 | 1.73 | 3.31 | 0.205 | 2,115 | 0 |
| Taphra 1.0 | 6,422 | 5,823 to 6,504 | 4.87 | 7.23 | 0.602 | 2,248 | 0 |
| Slim 4.15.3 | 4,588 | 3,797 to 4,660 | 6.85 | 9.60 | 0.857 | 2,115 | 0 |
| CodeIgniter 4.7.6 | 3,474 | 3,412 to 3,528 | 9.07 | 12.24 | 1.142 | 2,161 | 0 |
| Symfony 8.1.12 | 2,820 | 2,595 to 2,845 | 10.99 | 17.49 | 1.384 | 2,149 | 0 |
| Laravel 13.44.1 | 1,277 | 1,249 to 1,347 | 24.57 | 35.01 | 3.103 | 2,149 | 0 |
| CodeIgniter 4.7.6, config cache filled at run time | 1,072 | 985 to 1,074 | 29.03 | 56.59 | 1.957 | 2,161 | 0 |

## Footprint

Peak memory is `memory_get_peak_usage()` at the end of the request; included files is `count(get_included_files())`. Both come from a separate pass (200 requests per scenario, median), not from the timed runs.

| Framework | Composer packages | vendor size | vendor PHP files | included files hello / json / db / html | peak memory KB hello / json / db / html |
|---|---:|---:|---:|---:|---:|
| Plain PHP | 0 | 0.0 MB | 0 | 1 / 1 / 1 / 3 | 348 / 349 / 350 / 368 |
| Taphra 1.0 | 26 | 6.1 MB | 1,407 | 56 / 55 / 75 / 64 | 396 / 397 / 420 / 428 |
| Taphra 1.0, persistent DB handle | 26 | 6.1 MB | 1,407 | n/a / n/a / 75 / n/a | n/a / n/a / 420 / n/a |
| Laravel 13.44.1 | 77 | 28.1 MB | 6,186 | 410 / 393 / 435 / 419 | 707 / 662 / 873 / 731 |
| Symfony 8.1.12 | 52 | 14.3 MB | 3,160 | 211 / 230 / 381 / 258 | 513 / 513 / 628 / 541 |
| Slim 4.15.3 | 20 | 2.1 MB | 578 | 156 / 156 / 156 / 163 | 391 / 392 / 392 / 419 |
| CodeIgniter 4.7.6 | 3 | 4.0 MB | 716 | 121 / 124 / 139 / 126 | 459 / 461 / 475 / 497 |
| CodeIgniter 4.7.6, config cache filled at run time | 3 | 4.0 MB | 716 | 118 / 122 / 137 / 125 | 456 / 480 / 510 / 501 |

## Notes

- Taphra: Package: Taphra 1.0 (raw/environment.json, taphra_src_sha256). Skeleton: the templates/skeleton starter of Taphra 1.0. Every page includes app/tmp/tphr_frozen.php and no YAML parser (raw/taphra/included-files-*.txt).
- Taphra, persistent DB handle: Same image as Taphra except persistent: true for the bench connection. Package: Taphra 1.0 (raw/environment.json, taphra_src_sha256). Skeleton: the templates/skeleton starter of Taphra 1.0. Every page includes app/tmp/tphr_frozen.php and no YAML parser (raw/taphra/included-files-*.txt).
- CodeIgniter: Measured right after the main run (16:00 to 16:08 UTC, same settings, raw/codeigniter/environment-rerun.json), with the image that serves each bench page once at build time so the config cache file is complete before OPcache compiles it. See bench/README.md, "CodeIgniter config cache".
- CodeIgniter, config cache filled at run time: First measurement, in the main run, with the image whose config cache file is filled by the first requests. OPcache kept a version without the configs of the json, db and html pages, so each of those requests rewrote the file. Kept to show the effect; not a valid CodeIgniter number.
