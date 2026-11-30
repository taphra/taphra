# AGENTS.md

Guidance for coding agents working in this app. People can start with `README.md`; everything here holds for them too.

This is a Taphra app (PHP 8.2 or later, Composer package `taphra/taphra`) made from the `api-starter` starter: a JSON REST API with sign-up and login (signed tokens, JWT), a posts resource only its author can change, rate limits, CORS and RFC 7807 error documents, on a SQLite database under `app/Database/`.

## Read the framework, do not recall it

Taphra is small and newer than most code you have seen. Do not write Laravel or Symfony code from memory: there are no Eloquent models, `Route::` or `DB::` calls here. When you are unsure what a class or method does, read it. The source is short:

- `vendor/taphra/taphra/taphra/src/`: controllers (`RestController`), routing, HTTP middleware, auth, console
- `vendor/taphra/taphra/packages/<name>/src/`: `db`, `validator`, `container`, `crypt`, `l10n`, `ai`, `billing`
- Guides: https://taphra.dev/docs/ (all of them in one file: https://taphra.dev/llms-full.txt)

Before you change a file, read it and one neighbour of the same kind, and keep their shape. `PostsController` is the model for a new resource.

## How a request runs

`app/Static/index.php` runs the request through PSR-15 middleware (problem documents, CORS, security headers, rate limit, JSON body) and then the route from `app/Config/routes.yml`: `POST /api/posts` runs `PostsController::create()`. A `{id:\d+}` in a path is passed to the action as its argument. JSON bodies are readable through `$this->input()`.

## Commands

```bash
php taphra migrate                      # create the tables
php taphra serve                        # http://127.0.0.1:8000, with APP_ENV=dev for the server
php taphra list                         # every command
php taphra route:list                   # every route and the action it runs
php taphra make:migration create comments table
php taphra cache:clear
```

Commands other than `serve` run in production mode unless `APP_ENV` is set. An unset `APP_ENV` means production: keep it that way on servers.

## Where code goes

| What | Where |
|---|---|
| Controller | `app/Controllers/CommentsController.php`: `namespace App\Controllers; class CommentsController extends AppController` |
| Route | `app/Config/routes.yml`, under the HTTP method (`GET:`, `POST:`, `PUT:`, `PATCH:`, `DELETE:`) |
| Table | a migration from `make:migration` in `app/Migrations/`, then a DataStore in `app/DataStores/CommentDataStore.php` with `$objectName` (the table) and `$fillable` |
| Middleware | `app/Http/`, added to the pipeline in `app/Static/index.php` |
| Settings | `app/Config/*.yml`: CORS origins and the rate limit are in `app.yml` |
| Secrets | `.env` (`JWT_SECRET`, `APP_SECRET_KEY`), read by `app/bootstrap.php`; never in config files or code |

Name each new file after its class (`CommentsController.php`); Composer then finds it without `composer dump-autoload`. The files the starter shipped end in `.class.php`, which also works.

## Rules that keep the API safe

1. Every public method of a controller is an action a URL can run. Make helpers `protected` or `private`, or put them in another class.
2. Every action gets a route under its HTTP method; an action that changes data gets `POST`, `PUT`, `PATCH` or `DELETE`, so other methods answer 405.
3. An action that needs a signed-in user starts with `$user = $this->requireUser();` (a 401 without a valid access token). The user id is `$user['sub']`. Check ownership before a change and answer `$this->apiError(403, ...)` when it fails, as `PostsController::update()` does.
4. Validate before writing: `Validator::make($data, $rules)`, then `apiError(422, 'Validation failed', ['errors' => $v->errors()])`. Write only the fields you validated, and declare `$fillable` on each DataStore.
5. Answer with `json()`, `created()`, `noContent()` and `apiError()`. Never return password hashes or secrets; list the columns a response may show.
6. Tokens travel in the `Authorization` header only, never in cookies or URLs. Keep the 60 requests per minute limit and the login lockout.
7. Array conditions (`find(['user_id' => $id])`), `Criteria` and the query builder bind values as parameters. String conditions and the `*Raw()` methods are SQL: write them in code with `?` placeholders, never from request data.
8. Do not edit `vendor/`. Do not commit `.env` or `app/tmp/`.

## Check your work

- `php taphra route:list` shows the routes you added, with their methods.
- Run `php taphra serve` and call the API with `curl -i` (see `README.md` for a token).
- Errors come back as `application/problem+json`; server errors are logged in `app/tmp/Log/`.
- Tests: `composer require --dev phpunit/phpunit:^11`, then follow https://taphra.dev/docs/testing/. `Taphra\Testing\HttpTestCase` runs a request through the app in process: `$this->postJson('/api/comments', [])->assertStatus(401);`
