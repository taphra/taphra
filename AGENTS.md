# AGENTS.md

Guidance for coding agents (and people) changing the Taphra framework itself. For building an app on Taphra, use the starter's own `AGENTS.md` and https://taphra.dev/llms-full.txt instead.

## The repository

- `taphra/src/`: the framework core, namespace `Taphra\`.
- `packages/<name>/`: the seven libraries (ai, billing, container, crypt, db, l10n, validator) and `dev` (developer commands). Each library is published as its own read-only repository; change it here.
- `templates/<name>/`: the four starters (skeleton, api-starter, ai-chat, mcp-server), also published as read-only repositories.
- `docs/`: the guides. They are the source of https://taphra.dev/docs/, so a behaviour change updates them in the same pull request.
- `test/`: `unit`, `integration`, `pg` (PostgreSQL), `pest`, plus `templates/` and `tutorials/` checks.

## Commands

```bash
bin/test.sh                    # unit and integration suites on PHP 8.2, in Docker
bin/test.sh pg                 # PostgreSQL suite against a throwaway server
bin/check-templates.sh         # installs each starter and runs its end-to-end checks
bin/check-tutorials.sh         # follows each tutorial in docs/tutorials step by step
php vendor/bin/phpstan analyse # static analysis (level 5)
```

## Rules

- **A fix comes with a test** that fails without the fix. Name regression tests `<Subject>FixTest.php` in `test/unit/`.
- **No breaking changes in 1.x.** Keep public method signatures, config keys and defaults. Deprecate before removing, and only remove in a major version.
- **Every function and method has a doc comment** saying what it does, its parameters and what it returns or throws.
- **Safe by default stays the default.** Do not weaken CSRF checks, query binding, column-name checks or escaping to make a change pass.
- **Update `CHANGELOG.md`** under `[Unreleased]` for anything a user would notice.
- **Docs style:** plain words and short sentences; no em or en dashes; no claims the code does not back up.
