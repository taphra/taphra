# Benchmark results: 2026-12-01-worker

PHP 8.4.28, nginx 1.26.3, wrk wrk-4.2.0-r2. AMD EPYC-Rome Processor, 8 CPUs, 15.2 GB RAM, kernel 6.8.0-151-generic, Docker 29.1.3.

App container on CPUs 0-3, wrk on CPUs 4-7 (4 threads, 32 connections). 8 php-fpm workers (static). 3 runs of 30 s per scenario after a 10 s warm-up; each value in the tables is the median over the runs. Load average at start 2.86 3.08 1.87, at end 3.24 6.39 7.56. Taphra package from taphra-main, commit 09d279876735 (composer.json version 1.0.0, console version 1.0.0, content sha256 5b78b393ed19e2be), skeleton from commit 855331cdb1ac.

## Requests per second

| Framework | Plain-text hello | JSON with a route parameter | One SQLite row as JSON | HTML page, layout and 20 escaped items |
|---|---:|---:|---:|---:|
| Plain PHP | 22,320 | 21,678 | 10,795 | 17,878 |
| Taphra (commit 09d2798) | 7,670 | 7,675 | 4,241 | 6,518 |
| Taphra (commit 09d2798), persistent DB handle | not measured | not measured | 5,137 | not measured |
| Laravel 13.44.1 | 1,413 | 1,510 | 917 | 1,345 |
| Symfony 8.1.12 | 3,593 | 3,356 | 1,926 | 2,929 |
| Slim 4.15.3 | 5,757 | 5,579 | 4,729 | 4,895 |
| CodeIgniter 4.7.6 | 3,919 | 3,705 | 2,600 | 3,535 |
| Plain PHP, worker mode | 16,561 | 15,302 | 7,010 | 14,064 |
| Taphra (commit 09d2798), worker mode | 10,753 | 10,424 | 5,406 | 8,939 |
| Laravel 13.44.1, worker mode (Octane) | 2,812 | 2,945 | 2,421 | 2,586 |
| Symfony 8.1.12, worker mode | 7,758 | 7,266 | 5,786 | 6,848 |
| CodeIgniter 4.7.6, worker mode | 2,692 | 2,564 | 1,996 | 2,378 |

## Plain-text hello

| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |
|---|---:|---:|---:|---:|---:|---:|---:|
| Plain PHP | 22,320 | 21,887 to 23,494 | 1.37 | 2.53 | 0.166 | 187 | 0 |
| Plain PHP, worker mode | 16,561 | 16,316 to 16,839 | 1.88 | 5.21 | 0.182 | 156 | 0 |
| Taphra (commit 09d2798), worker mode | 10,753 | 10,303 to 11,982 | 2.94 | 7.33 | 0.278 | 289 | 0 |
| Symfony 8.1.12, worker mode | 7,758 | 7,193 to 7,908 | 4.11 | 9.41 | 0.430 | 190 | 0 |
| Taphra (commit 09d2798) | 7,670 | 7,542 to 8,165 | 4.07 | 5.92 | 0.496 | 320 | 0 |
| Slim 4.15.3 | 5,757 | 5,708 to 5,949 | 5.48 | 7.44 | 0.686 | 186 | 0 |
| CodeIgniter 4.7.6 | 3,919 | 3,849 to 4,013 | 8.04 | 10.70 | 1.014 | 233 | 0 |
| Symfony 8.1.12 | 3,593 | 3,520 to 3,642 | 8.76 | 12.12 | 1.097 | 221 | 0 |
| Laravel 13.44.1, worker mode (Octane) | 2,812 | 2,765 to 2,935 | 11.03 | 23.63 | 1.331 | 190 | 0 |
| CodeIgniter 4.7.6, worker mode | 2,692 | 2,582 to 2,749 | 11.55 | 23.53 | 1.446 | 202 | 0 |
| Laravel 13.44.1 | 1,413 | 1,309 to 1,458 | 22.22 | 30.99 | 2.805 | 221 | 0 |

## JSON with a route parameter

| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |
|---|---:|---:|---:|---:|---:|---:|---:|
| Plain PHP | 21,678 | 20,187 to 22,993 | 1.41 | 2.65 | 0.172 | 193 | 0 |
| Plain PHP, worker mode | 15,302 | 14,366 to 17,765 | 2.03 | 6.04 | 0.186 | 161 | 0 |
| Taphra (commit 09d2798), worker mode | 10,424 | 9,885 to 11,211 | 3.03 | 7.75 | 0.285 | 309 | 0 |
| Taphra (commit 09d2798) | 7,675 | 7,652 to 8,386 | 4.05 | 5.86 | 0.495 | 341 | 0 |
| Symfony 8.1.12, worker mode | 7,266 | 7,134 to 7,512 | 4.40 | 9.86 | 0.465 | 195 | 0 |
| Slim 4.15.3 | 5,579 | 5,436 to 5,773 | 5.61 | 8.25 | 0.699 | 193 | 0 |
| CodeIgniter 4.7.6 | 3,705 | 3,553 to 3,774 | 8.49 | 11.82 | 1.064 | 254 | 0 |
| Symfony 8.1.12 | 3,356 | 3,351 to 3,486 | 9.36 | 12.55 | 1.169 | 227 | 0 |
| Laravel 13.44.1, worker mode (Octane) | 2,945 | 2,814 to 3,097 | 10.54 | 23.10 | 1.264 | 195 | 0 |
| CodeIgniter 4.7.6, worker mode | 2,564 | 2,518 to 2,584 | 12.08 | 24.46 | 1.520 | 222 | 0 |
| Laravel 13.44.1 | 1,510 | 1,322 to 1,565 | 20.75 | 29.35 | 2.637 | 227 | 0 |

## One SQLite row as JSON

| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |
|---|---:|---:|---:|---:|---:|---:|---:|
| Plain PHP | 10,795 | 10,555 to 11,193 | 2.90 | 4.41 | 0.354 | 198 | 0 |
| Plain PHP, worker mode | 7,010 | 6,323 to 7,522 | 4.43 | 9.24 | 0.497 | 166 | 0 |
| Symfony 8.1.12, worker mode | 5,786 | 5,561 to 5,903 | 5.47 | 12.01 | 0.614 | 200 | 0 |
| Taphra (commit 09d2798), worker mode | 5,406 | 5,041 to 5,477 | 5.76 | 11.25 | 0.691 | 314 | 0 |
| Taphra (commit 09d2798), persistent DB handle | 5,137 | 4,745 to 5,316 | 6.14 | 8.33 | 0.772 | 346 | 0 |
| Slim 4.15.3 | 4,729 | 4,669 to 4,961 | 6.62 | 9.14 | 0.825 | 198 | 0 |
| Taphra (commit 09d2798) | 4,241 | 4,236 to 4,528 | 7.41 | 10.02 | 0.933 | 346 | 0 |
| CodeIgniter 4.7.6 | 2,600 | 2,426 to 2,658 | 12.09 | 16.90 | 1.512 | 259 | 0 |
| Laravel 13.44.1, worker mode (Octane) | 2,421 | 2,417 to 2,599 | 12.91 | 25.27 | 1.612 | 200 | 0 |
| CodeIgniter 4.7.6, worker mode | 1,996 | 1,975 to 2,021 | 15.74 | 27.57 | 1.985 | 227 | 0 |
| Symfony 8.1.12 | 1,926 | 1,779 to 2,029 | 16.31 | 23.07 | 2.065 | 232 | 0 |
| Laravel 13.44.1 | 917 | 876 to 987 | 34.48 | 47.09 | 4.334 | 232 | 0 |

## HTML page, layout and 20 escaped items

| Framework | req/s | lowest to highest run | p50 ms | p99 ms | app CPU ms per request | bytes per response | errors |
|---|---:|---:|---:|---:|---:|---:|---:|
| Plain PHP | 17,878 | 17,654 to 18,024 | 1.73 | 3.04 | 0.204 | 2,115 | 0 |
| Plain PHP, worker mode | 14,064 | 13,929 to 16,632 | 2.22 | 6.17 | 0.205 | 2,084 | 0 |
| Taphra (commit 09d2798), worker mode | 8,939 | 8,578 to 9,518 | 3.57 | 8.50 | 0.357 | 2,217 | 0 |
| Symfony 8.1.12, worker mode | 6,848 | 6,502 to 6,856 | 4.67 | 10.34 | 0.504 | 2,118 | 0 |
| Taphra (commit 09d2798) | 6,518 | 6,353 to 6,759 | 4.82 | 6.91 | 0.595 | 2,248 | 0 |
| Slim 4.15.3 | 4,895 | 4,659 to 4,953 | 6.43 | 8.85 | 0.807 | 2,115 | 0 |
| CodeIgniter 4.7.6 | 3,535 | 3,423 to 3,645 | 8.91 | 12.23 | 1.120 | 2,161 | 0 |
| Symfony 8.1.12 | 2,929 | 2,906 to 3,064 | 10.74 | 14.66 | 1.352 | 2,149 | 0 |
| Laravel 13.44.1, worker mode (Octane) | 2,586 | 2,495 to 2,604 | 12.03 | 24.58 | 1.503 | 2,141 | 0 |
| CodeIgniter 4.7.6, worker mode | 2,378 | 2,262 to 2,380 | 13.15 | 24.67 | 1.662 | 2,130 | 0 |
| Laravel 13.44.1 | 1,345 | 1,214 to 1,407 | 23.19 | 33.37 | 2.958 | 2,149 | 0 |

## Footprint

Peak memory is `memory_get_peak_usage()` at the end of the request; included files is `count(get_included_files())`. Both come from a separate pass (200 requests per scenario, median), not from the timed runs.

| Framework | Composer packages | vendor size | vendor PHP files | included files hello / json / db / html | peak memory KB hello / json / db / html |
|---|---:|---:|---:|---:|---:|
| Plain PHP | 0 | 0.0 MB | 0 | 1 / 1 / 1 / 3 | 348 / 349 / 350 / 368 |
| Taphra (commit 09d2798) | 26 | 6.3 MB | 1,412 | 56 / 55 / 77 / 64 | 396 / 398 / 421 / 428 |
| Taphra (commit 09d2798), persistent DB handle | 26 | 6.3 MB | 1,412 | n/a / n/a / 77 / n/a | n/a / n/a / 421 / n/a |
| Laravel 13.44.1 | 77 | 28.1 MB | 6,186 | 410 / 393 / 435 / 419 | 707 / 662 / 873 / 731 |
| Symfony 8.1.12 | 52 | 14.3 MB | 3,160 | 211 / 230 / 381 / 258 | 513 / 513 / 628 / 541 |
| Slim 4.15.3 | 20 | 2.1 MB | 578 | 156 / 156 / 156 / 163 | 391 / 392 / 392 / 419 |
| CodeIgniter 4.7.6 | 3 | 4.0 MB | 716 | 121 / 124 / 139 / 126 | 459 / 461 / 475 / 497 |
| Plain PHP, worker mode | 0 | 0.0 MB | 0 | n/a / n/a / n/a / n/a | n/a / n/a / n/a / n/a |
| Taphra (commit 09d2798), worker mode | 26 | 6.3 MB | 1,412 | n/a / n/a / n/a / n/a | n/a / n/a / n/a / n/a |
| Laravel 13.44.1, worker mode (Octane) | 80 | 28.6 MB | 6,411 | n/a / n/a / n/a / n/a | n/a / n/a / n/a / n/a |
| Symfony 8.1.12, worker mode | 52 | 14.3 MB | 3,160 | n/a / n/a / n/a / n/a | n/a / n/a / n/a / n/a |
| CodeIgniter 4.7.6, worker mode | 3 | 4.0 MB | 716 | n/a / n/a / n/a / n/a | n/a / n/a / n/a / n/a |
