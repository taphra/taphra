# Package Compatibility Map

## Versioning model

Each `taphra/*` package has its own independent semver version. Packages are released only when they have changes; they do not bump in lockstep with the framework.

**Constraint convention used in framework `composer.json`:**

```json
"taphra/ai": "^1.0"
```

`^1.0` means ">=1.0.0 <2.0.0": compatible with any minor/patch release of the same major. When a package introduces a breaking change, its MAJOR increments and the framework `composer.json` constraint must be updated to match.

---

## Compatibility matrix

| Package | Package version | Compatible with framework | Notes |
|---|---|---|---|
| `taphra/ai` | 1.0.0 | `^1.0` | MCP, AgentLoop, providers, structured output |
| `taphra/db` | 1.0.0 | `^1.0` | DataStore, SqlQuery, SchemaBuilder, migrations |
| `taphra/validator` | 1.0.0 | `^1.0` | Validator, FormRequest, rules engine |
| `taphra/l10n` | 1.0.0 | `^1.0` | ICU message format, L10n, lang:scan |
| `taphra/crypt` | 1.0.0 | `^1.0` | libsodium XSalsa20-Poly1305 |
| `taphra/dev` | 1.0.0 | `^1.0` | upgrade:prep, upgrade:check |

> **Update this table on every release**: both when a package version changes and when framework compatibility bounds change. This is the authoritative source; it is not auto-generated.

---

## How to read this table

- **Package version**: the version to install when you `composer require` it directly, or the range in the framework's `require` block.
- **Compatible with framework**: the `^X.Y` range of `taphra/taphra` this package version is tested against.

If you are on framework `3.2.0` and the table shows `taphra/ai 1.0.0` is compatible with `^1.0`, `taphra/ai ^1.0` will work.

---

## PHP compatibility

All packages track the framework's PHP minimum (`>=8.2`). A package's PHP minimum may only be raised in a MAJOR release, and must not exceed the framework's own minimum at that time.

---

## How to update this table

When releasing a package:

1. Bump the package version in `packages/<name>/composer.json`
2. Update the row in this table: new version + extend or narrow the framework compat range as appropriate
3. Update the framework's `require` block if the constraint changes
4. Commit as part of the release commit

When releasing the framework (new MAJOR):

1. Review every package: does it compile and pass tests under the new MAJOR?
2. If yes: extend the compat range (e.g. `^1.0` → `^3.0 || ^4.0` or just `^4.0`)
3. If no: the package must release a new MAJOR version before the framework MAJOR ships

---

## Constraint philosophy

- Prefer wide constraints (`^1.0`) over pinned versions: let users resolve conflicts
- Never widen a constraint without actually testing the combination
- If a package does not interact with the framework directly (e.g. `taphra/crypt`), its compat range can be loose (`^1.0`) because there is no runtime coupling
- If a package depends on framework internals (e.g. `taphra/ai` uses `McpController` base class), test the exact combination before widening
