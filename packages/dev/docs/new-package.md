# Creating a New Package

## When to create a package vs. adding to core

Create a new package when **all** of the following are true:

1. The feature has a clear, bounded responsibility with its own API surface
2. It has an external dependency that not all apps need (e.g. a third-party SDK)
3. It can be tested independently of the rest of the framework
4. You can give it a one-line description without "and"

**Add to core** (`taphra/src/`) when the feature is:
- Small and has no external dependencies
- Tightly coupled to the request lifecycle, router, or DataStore
- Something every app will use (helpers, sessions, events, config)

Packages that exist today exist because of optional dependencies: `taphra/ai` requires curl and a provider SDK; `taphra/crypt` requires libsodium; `taphra/db` can require PDO drivers. If your feature has no optional dependency, it probably belongs in core.

---

## Package structure

```
packages/<name>/
  composer.json          # required: see template below
  README.md              # standalone use: requirements, install, main API
  LICENSE
  src/                   # PSR-4 root: Taphra\<Name>\
    <MainClass>.php
  tests/                 # optional but expected for non-trivial packages
    <NameTest>.php
```

A short `README.md` at the package level covers standalone use (requirements, installation, the main API); the framework guide stays in the main `README.md` at the repo root. No `CHANGELOG.md`: upgrade notes in `docs/upgrade/` cover this.

---

## `composer.json` template

```json
{
    "name": "taphra/<name>",
    "description": "One sentence. No 'and'.",
    "type": "library",
    "license": "MIT",
    "version": "1.0.0",
    "require": {
        "php": ">=8.2"
    },
    "autoload": {
        "psr-4": {
            "Taphra\\<Name>\\": "src/"
        }
    }
}
```

Rules:
- `"name"`: always `taphra/<lowercase-kebab>`
- `"version"`: always starts at `"1.0.0"`: never `"0.x"`, never match the framework version
- `"type"`: always `"library"`
- PSR-4 namespace: always `Taphra\<PascalCase>\` mapping to `src/`
- Do not add `"minimum-stability"`: the root `composer.json` controls stability

---

## Namespace conventions

| Package | Namespace |
|---|---|
| `taphra/ai` | `Taphra\Ai\` |
| `taphra/db` | `Taphra\Db\` |
| `taphra/crypt` | `Taphra\Crypt\` |
| `taphra/validator` | `Taphra\Validator\` |
| `taphra/l10n` | `Taphra\L10n\` |
| `taphra/dev` | `Taphra\Dev\` |
| `taphra/<name>` | `Taphra\<PascalName>\` |

Keep the namespace shallow: one level below `Taphra\`. Sub-namespacing inside a package (`Taphra\Ai\Mcp\`, `Taphra\Ai\Providers\`) is fine.

---

## Wiring the package into the monorepo

**Step 1: Add to root `composer.json`:**

```json
"repositories": [
    ...
    {"type": "path", "url": "packages/<name>"}
],
"require": {
    "taphra/<name>": "@dev"
}
```

Use `require` (not `require-dev`) for packages that production apps need. Use `require-dev` for tooling-only packages like `taphra/dev`.

**Step 2: Add to the `autoload.classmap` or PSR-4 if the package needs to be autoloaded from the test harness.** Most packages are picked up via their own `composer.json` autoload block; no changes to the root autoload section are needed.

**Step 3: Run `composer update taphra/<name>` to install the symlink.**

---

## Package versioning rules

Packages version independently from the framework. Start at `1.0.0`. Apply semver exactly as documented in `versioning.md`.

**Additional rules specific to packages:**

- A package MAJOR bump does **not** force a framework MAJOR bump, but it does require a framework MINOR that updates the constraint in `require`
- If a package changes its PSR-4 namespace (e.g. restructuring), that is a MAJOR
- If a package adds a new required external dependency, that is a MINOR (additive) **unless** the dependency has a conflicting constraint in the ecosystem; in that case treat it as MAJOR
- A package can have its own internal deprecation cycle, but it must honor the same deprecation-removal-on-MAJOR-only rule as the framework

---

## Releasing a package

1. Bump `"version"` in `packages/<name>/composer.json`
2. Update the row in `packages/dev/docs/compatibility.md`
3. If the framework's `require` constraint changes, update root `composer.json`
4. Include in the framework release commit (packages and framework tag together)
5. Tag: `v<framework-version>` covers the whole monorepo; there are no per-package tags

> **One tag per release, always on `main`.** The tag `v3.1.0` means "the state of the entire monorepo at framework 3.1.0, including whatever package versions were current at that point." Packagist reads per-package `"version"` fields from the individual `composer.json` files, not from git tags.
