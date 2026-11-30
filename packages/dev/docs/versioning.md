# Versioning Rules

## Semver definitions

Taphra follows [semver 2.0](https://semver.org). Every component of the version number has a precise meaning:

| Increment | Meaning | Examples |
|---|---|---|
| **MAJOR** | Breaking change: existing code must be modified to upgrade | Removed class/method, changed method signature, raised PHP minimum, renamed namespace, changed config key shape |
| **MINOR** | New capability: fully backward compatible | New command, new facade method, new config key with default, new optional constructor param |
| **PATCH** | Bug fix or internal change: no API impact | Wrong return value, incorrect exception type, documentation fix, dependency patch |

**When in doubt, increment MAJOR.** A wrong PATCH or MINOR that breaks a user's app is far more harmful than a conservative MAJOR bump.

---

## What counts as a breaking change

**Always MAJOR:**
- Removing a public class, method, property, or constant
- Changing a method's parameter types, count, or order (unless purely additive via defaults)
- Changing a method's return type in a non-widening way
- Changing the shape of an array returned by a public API
- Renaming or moving a class to a different namespace
- Changing an event name, config key name, or YAML structure consumed by apps
- Raising `php` minimum in `composer.json`
- Removing or renaming a CLI command, or changing its required arguments
- Changing how a `#[Attribute]` is read (different constructor signature)

**Not breaking (MINOR or PATCH):**
- Adding a new public method to an existing class
- Adding a new optional parameter with a default value
- Adding a new class, trait, interface, or attribute
- Adding a new command, option, or flag
- Widening a return type (`string` → `string|null`)
- Changing internal `private`/`protected` implementation

---

## Framework versioning (`taphra/taphra`)

The framework version is the canonical release signal. All framework releases follow this process:

### Patch release (3.0.x)

- Triggers: bug fixes only, no API changes
- Branch: fix directly on `main`, tag immediately
- Upgrade notes: no upgrade note required; optionally add one if the fix was hard to find
- Packages: only release affected packages (bump their patch version)

### Minor release (3.x.0)

- Triggers: new features, new commands, new config options, new optional APIs
- Requires: completed upgrade note in `docs/upgrade/` (`upgrade:prep <version>`)
- Compatibility: must pass full test suite (`phpunit --configuration test/phpunit.xml`)
- All packages that changed must be released; unchanged packages stay at their current version

### Major release (x.0.0)

- Triggers: any breaking change, OR accumulation of deprecation removals
- Requires: upgrade note with every breaking change documented with before/after examples
- Requires: deprecation removals are only allowed on MAJOR boundaries
- Consider: any deprecated API from the previous MAJOR must be removed (clean slate rule)
- Announce: update README "What makes Taphra different" section if major capabilities changed

---

## Deprecation policy

1. Mark the old API `@deprecated since X.Y.Z: use NewThing instead` in a docblock
2. Add it to the Deprecations table in the next release's upgrade note
3. Remove it in the **next MAJOR** release (not before)
4. Never remove a deprecated API in a MINOR or PATCH release

---

## Release workflow

```bash
# 1. Scaffold upgrade note and bump version pointer
php taphra upgrade:prep <new-version>

# 2. Fill in docs/upgrade/<from>-<to>.md

# 3. Bump Application::VERSION in taphra/src/Console/Application.php
# 4. Bump "version" in composer.json (root)
# 5. Bump "version" in each changed package's composer.json

# 6. Run full test suite
php vendor/bin/phpunit --configuration test/phpunit.xml

# 7. Commit and tag
git add -A
git commit -m "Release v<new-version>"
git tag -a "v<new-version>" -m "v<new-version>"
git push && git push --tags
```

---

## Branch and tag conventions

| Pattern | Purpose |
|---|---|
| `main` | Stable, always releasable |
| `feature/<name>` | New feature work |
| `fix/<name>` | Bug fix |
| `v1.0.0`, `v1.1.0` | Annotated tags: one per release |

No release branches. All releases are tagged from `main`.
