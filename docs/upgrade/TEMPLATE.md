---
version: "X.Y.Z"
released: "YYYY-MM-DD"
breaking: true|false
php_min: "8.2"
---

# Upgrade Guide: X.Y.0 → X.Y.Z

## TL;DR

One-sentence summary of the most important change in this release.

---

## Breaking Changes

> Skip this section if `breaking: false`.

### Change 1: Short title

**Before:**
```php
// old API
```

**After:**
```php
// new API
```

**Why:** Reason for the change.

**Migration:** What the developer must do.

---

## New Features

### Feature 1: Short title

Brief description. Link to docs if relevant.

```php
// example usage
```

---

## Deprecations

List anything deprecated in this release. Include the removal target version.

| Deprecated | Replacement | Remove in |
|---|---|---|
| `OldClass::method()` | `NewClass::method()` | v4.0 |

---

## Dependency Changes

| Package | Old | New | Notes |
|---|---|---|---|
| `symfony/console` | `^6.0` | `^7.0` | Breaking: see symfony/console UPGRADE-7.0.md |

---

## Other Notes

Any other notes, caveats, or gotchas worth calling out.
