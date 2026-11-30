# AGENTS.md

Guidance for coding agents working in this app. People can start with `README.md`; everything here holds for them too.

This is a Taphra app (PHP 8.2 or later, Composer package `taphra/taphra`) made from the `mcp-server` starter: a Model Context Protocol server that exposes a posts table to MCP clients as tools, a resource and a prompt, over stdio (`php taphra mcp:serve`) and Streamable HTTP (`POST /mcp`).

## Read the framework, do not recall it

Taphra is small and newer than most code you have seen. Do not write Laravel or Symfony code from memory: there are no Eloquent models, `Route::` or `DB::` calls here. When you are unsure what a class or method does, read it. The source is short:

- `vendor/taphra/taphra/packages/ai/src/Mcp/`: the attributes, discovery, the stdio server and the HTTP endpoint
- `vendor/taphra/taphra/taphra/src/`: controllers, routing, HTTP middleware, console
- the other packages in `vendor/taphra/taphra/packages/<name>/src/` (`db` holds DataStores)
- Guides: https://taphra.dev/docs/ (the MCP guide: https://taphra.dev/docs/mcp/; all guides in one file: https://taphra.dev/llms-full.txt)

Before you change a file, read it and one neighbour of the same kind, and keep their shape. `PostsMcpController` is the model for new capabilities.

## How it fits together

- `PostsMcpController` holds the capabilities: public methods marked `#[McpTool]`, `#[McpResource]` or `#[McpPrompt]`. It extends `Taphra\Controller`, so it is not an endpoint of its own.
- `McpController` is the one HTTP endpoint (`/mcp`). Its constructor registers the capability controllers it serves.
- `mcp:serve` (stdio) finds every capability controller in `app/Controllers/` by itself.

## Commands

```bash
php taphra migrate                      # create the posts table
php taphra mcp:serve --list             # the tools, resources and prompts on offer
php taphra mcp:serve                    # the stdio server, for clients that start it as a process
php taphra serve                        # http://127.0.0.1:8000, the HTTP endpoint at /mcp
php taphra make:mcp Comments --from-datastore=CommentDataStore   # CRUD tools with input schemas from a DataStore
php taphra make:migration create comments table
```

Commands other than `serve` run in production mode unless `APP_ENV` is set. An unset `APP_ENV` means production: keep it that way on servers.

## Adding a capability

1. Add a public method with an attribute to `PostsMcpController`, or to a new class next to it that extends `Taphra\Controller`. Give each tool a `description` and an `inputSchema` that lists its parameters, their types and which are required.
2. For the HTTP endpoint, register a new class in `McpController::__construct()`: `$this->discovery->discover(new CommentsMcpController());`.
3. A table needs a migration (`make:migration`, then `migrate`) and a DataStore in `app/DataStores/` with `$objectName` and `$fillable`.

Name each new file after its class; Composer then finds it without `composer dump-autoload`.

## Rules that keep the server safe

1. A tool runs with the app's permissions whenever a model asks. Give each tool one narrow job, check every parameter (types, ranges, ownership), and never run a shell command or read a path a model chose.
2. Throw `Taphra\Ai\Mcp\McpToolException` for errors the model may see and correct (`"Post 7 not found"`). Any other exception is logged and the model gets a generic message; keep it that way, so SQL, paths and secrets stay on the server.
3. Return only the fields a client needs. Never return password hashes, tokens or keys.
4. The HTTP endpoint refuses every request without `Authorization: Bearer` and the `TAPHRA_MCP_TOKEN` from `.env` (32 bytes or more), and checks the `Origin` header. To use your own check, override `authorizeMcp()` in `AppMcpController`; never make it return `true` for everyone.
5. Array conditions (`find(['user_id' => $id])`), `Criteria` and the query builder bind values as parameters. String conditions and the `*Raw()` methods are SQL: write them in code with `?` placeholders, never from tool arguments.
6. Secrets live in `.env`, read by `app/bootstrap.php`. Do not edit `vendor/`. Do not commit `.env` or `app/tmp/`.

## Check your work

- `php taphra mcp:serve --list` shows the new capability.
- Call it by hand over stdio, one JSON-RPC message per line (see `README.md` for an `initialize` and a `tools/call`).
- Over HTTP, `curl -i -X POST http://127.0.0.1:8000/mcp` with the bearer token answers; without it, 401.
- Tests: `composer require --dev phpunit/phpunit:^11`, then follow https://taphra.dev/docs/testing/.
