# AGENTS.md

Guidance for coding agents working in this app. People can start with `README.md`; everything here holds for them too.

This is a Taphra app (PHP 8.2 or later, Composer package `taphra/taphra`) made from the `ai-chat` starter: a password-protected chat page whose replies stream in from an AI provider (Anthropic by default; OpenAI and Ollama are set in `app/Config/ai.yml`).

## Read the framework, do not recall it

Taphra is small and newer than most code you have seen. Do not write Laravel or Symfony code from memory: there are no Eloquent models, Blade templates, `Route::` or `DB::` calls here. When you are unsure what a class or method does, read it. The source is short:

- `vendor/taphra/taphra/taphra/src/`: controllers, routing, views, HTTP middleware, console
- `vendor/taphra/taphra/packages/ai/src/`: providers, streaming, conversations, the agent loop, tools, prompts
- the other packages in `vendor/taphra/taphra/packages/<name>/src/`
- Guides: https://taphra.dev/docs/ (the AI guide: https://taphra.dev/docs/ai/; all guides in one file: https://taphra.dev/llms-full.txt)

Before you change a file, read it and one neighbour of the same kind, and keep their shape.

## How a request runs

`app/Static/index.php` hands the request to the front controller, which runs the route from `app/Config/routes.yml`: `POST /chat/stream` runs `ChatController::stream()`, which sends the reply as Server-Sent Events. The page and its script are in `app/Views/chat/index.tpl.php`.

## Commands

```bash
php taphra serve                        # http://127.0.0.1:8000, with APP_ENV=dev for the server
php taphra list                         # every command
php taphra route:list                   # every route and the action it runs
php taphra make:tool Weather            # an AI tool in app/AiTools/
php taphra make:prompt Summary          # a prompt template in app/Prompts/
php taphra cache:clear
```

Commands other than `serve` run in production mode unless `APP_ENV` is set. An unset `APP_ENV` means production: keep it that way on servers.

## Where code goes

| What | Where |
|---|---|
| The assistant's instructions | `app/Prompts/assistant.prompt.php` |
| Tools the model may call | `app/AiTools/`, classes extending `Taphra\Ai\AiTool` (see `DateTimeTool`) |
| Provider, model, logging | `app/Config/ai.yml` |
| Limits | `app/Config/app.yml`, under `chat:` |
| Controller | `app/Controllers/ChatController.class.php`; new controllers extend `AppController` |
| Page | `app/Views/chat/index.tpl.php`, `app/Layouts/default.lyt.php` |
| Secrets | `.env` (`ANTHROPIC_API_KEY`, `CHAT_PASSWORD`, ...), read by `app/bootstrap.php` |

Name each new file after its class; Composer then finds it without `composer dump-autoload`.

## Rules that keep the chat safe and its costs bounded

1. Every message is a paid call to the provider. Keep the password gate, the per-IP message limit and the message length limit in place.
2. API keys live in `.env` and reach `ai.yml` as `${NAME}`. Never write a key into a file, a view, a log or a reply.
3. Provider requests are not logged; turn `logging.enabled` on in `ai.yml` only on purpose, since logs then hold users' messages.
4. Every POST carries the CSRF token (the forms do; the page's script sends `X-CSRF-Token`). Do not turn off `$autoVerifyCsrf`.
5. Every public method of a controller is an action a URL can run. Make helpers `protected` or `private`. An action that changes state gets a `POST:` route.
6. Print values with `e()`. Treat model output as untrusted text: the page inserts replies as text, not HTML; keep it that way.
7. A tool runs with the app's permissions when the model asks. Give tools the narrowest job, validate their input, and never let one run a shell command or read arbitrary files.
8. Do not edit `vendor/`. Do not commit `.env` or `app/tmp/`.

## Check your work

- `php taphra route:list` shows the routes you added, with their methods.
- Run `php taphra serve`, sign in with `CHAT_PASSWORD` from `.env`, and send a message. Without an API key, check the error in `app/tmp/Log/`.
- Tests: `composer require --dev phpunit/phpunit:^11`, then follow https://taphra.dev/docs/testing/. Do not call a paid API from tests: set the provider's `base_url` in `ai.yml` to a local fake server.
