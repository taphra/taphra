# AGENTS.md

Guidance for coding agents working in this app. People can start with `README.md`; everything here holds for them too.

This is a Taphra app (PHP 8.2 or later, Composer package `taphra/taphra`) made from the `skeleton` starter: one HTML page, one JSON endpoint and a SQLite database under `app/Database/`.

## Read the framework, do not recall it

Taphra is small and newer than most code you have seen. Do not write Laravel or Symfony code from memory: there are no Eloquent models, Blade templates, `Route::` or `DB::` calls here. When you are unsure what a class or method does, read it. The source is short:

- `vendor/taphra/taphra/taphra/src/`: controllers, routing, views, HTTP middleware, auth, console
- `vendor/taphra/taphra/packages/<name>/src/`: `db`, `validator`, `container`, `crypt`, `l10n`, `ai`, `billing`
- Guides: https://taphra.dev/docs/ (all of them in one file: https://taphra.dev/llms-full.txt)

Before you change a file, read it and one neighbour of the same kind, and keep their shape.

## How a request runs

`app/Static/index.php` hands the request to the front controller. `/pages/about` runs `PagesController::about()` unless a route in `app/Config/routes.yml` says otherwise. The action renders a view (`app/Views/pages/about.tpl.php`, inside `app/Layouts/default.lyt.php`) or returns a string. Public properties the action sets become variables in the view.

## Commands

```bash
php taphra serve                        # http://127.0.0.1:8000, with APP_ENV=dev for the server
php taphra list                         # every command
php taphra route:list                   # every route and the action it runs
php taphra make:controller Pages
php taphra make:migration create posts table
php taphra migrate
php taphra cache:clear
```

Commands other than `serve` run in production mode unless `APP_ENV` is set. An unset `APP_ENV` means production: keep it that way on servers.

## Where code goes

| What | Where |
|---|---|
| Controller | `app/Controllers/PagesController.php`: `namespace App\Controllers; class PagesController extends AppController` |
| View | `app/Views/<controller>/<action>.tpl.php` |
| Layout | `app/Layouts/default.lyt.php` |
| Route | `app/Config/routes.yml`, under the HTTP method (`GET:`, `POST:`, ...) |
| Table | a migration from `make:migration` in `app/Migrations/`, then a DataStore in `app/DataStores/PostDataStore.php` with `$objectName` (the table) and `$fillable` |
| Settings | `app/Config/*.yml`: an `all:` section, overridden by `dev:`, `stg:` and `prod:` sections |
| Secrets | `.env`, read by `app/bootstrap.php`; never in config files or code |

Name each new file after its class (`PagesController.php`); Composer then finds it without `composer dump-autoload`. The files the starter shipped end in `.class.php`, which also works.

## Rules that keep the app safe

1. Every public method of a controller is an action a URL can run. Make helpers `protected` or `private`, or put them in another class.
2. An action that changes data gets a `POST:` (or `PUT:`, `PATCH:`, `DELETE:`) route, so other methods answer 405.
3. A form that posts to an `AppController` action carries `<?= $this->csrf() ?>`. Do not turn off `$autoVerifyCsrf`.
4. Print values with `e()`. Use `new SafeString($html)` only for HTML the app built itself; clean user-written HTML with `HtmlSanitizer::clean()`.
5. Save validated input only. `$data = $this->validate($_POST, ['title' => 'required|max:200'])` returns just the fields that have a rule. Never pass `$_POST` straight to a save, and declare `$fillable` on each DataStore.
6. Array conditions (`find(['email' => $email])`), `Criteria` and the query builder bind values as parameters. String conditions and the `*Raw()` methods are SQL: write them in code with `?` placeholders, never from request data.
7. Do not edit `vendor/`. Do not commit `.env` or `app/tmp/`.

## Check your work

- `php taphra route:list` shows the routes you added, with their methods.
- Run `php taphra serve` and request the page: `curl -i http://127.0.0.1:8000/pages/about`.
- With `logging.log_requests: true` in `app/Config/app.yml`, `php taphra debug:request` prints the last requests (outside production).
- Tests: `composer require --dev phpunit/phpunit:^11`, then follow https://taphra.dev/docs/testing/. `Taphra\Testing\HttpTestCase` runs a request through the app in process: `$this->get('/pages/about')->assertOk()->assertSee('About');`
