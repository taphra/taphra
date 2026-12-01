# Contributing to Taphra

Thank you for helping. Bug reports, fixes, docs and new features are all welcome.

## Before you start

- **Bugs:** open an issue with the Taphra and PHP versions, what you did, what you expected and what happened. A failing test or a minimal script is the fastest way to a fix.
- **Security problems:** do not open a public issue. See [SECURITY.md](SECURITY.md).
- **New features or API changes:** open an issue first so we can agree on the shape before you write the code.

## Setting up

```bash
git clone https://github.com/taphra/taphra.git
cd taphra
composer install
```

Taphra needs PHP 8.2 or later with `mbstring`, `intl`, `sodium` and `pdo_sqlite` for the full test suite.

## Running the tests

```bash
php vendor/bin/phpunit --configuration test/phpunit.xml --testsuite unit,integration
```

The PostgreSQL suite needs a running server; `bin/test.sh pg` starts a throwaway one in Docker.

Every change needs tests: a bug fix comes with a test that fails before the fix and passes after it.

## Pull requests

- Keep each pull request to one change, with a clear title and a short description of why.
- Follow the existing style: PHP 8.2+, strict types where the file already uses them, typed signatures, PSR-4 autoloading, PSR-12 formatting.
- Keep public APIs backward compatible. If a change has to break one, say so in the description; it then waits for the next major version.
- Update the docs and `CHANGELOG.md` when behaviour changes.
- Make sure the test suite passes locally before you push. CI runs it on PHP 8.2, 8.3 and 8.4.
- A pull request merges once CI passes and the maintainer has approved it.

## How bugs are fixed

1. **Report:** an issue on this repository (security problems privately, as [SECURITY.md](SECURITY.md) explains).
2. **Triage:** the maintainer labels it by severity: **P0** for security or data loss, **P1** for a broken feature, **P2** for the rest.
3. **Fix:** every fix comes with a test that fails without it, and CI must pass.
4. **Release:** P0 and P1 fixes ship in a patch release as soon as they are merged. P2 fixes are grouped into the next patch release.

## Releases

Taphra follows [semantic versioning](https://semver.org/). Within 1.x, a release never breaks a public API: patch releases (1.0.1, 1.0.2, and so on) contain fixes only, and minor releases add features. Each release is tagged here, described in `CHANGELOG.md`, and published to Packagist, so apps that require `taphra/taphra: ^1.0` receive fixes with `composer update "taphra/*"`.

## Packages

The repository is a monorepo. The framework lives in `taphra/`, and the standalone packages (`taphra/ai`, `taphra/db`, `taphra/validator` and the others) live in `packages/`. Changes to a package go in its folder here; the package repositories on GitHub are read-only copies published from this one.

## Licence

Taphra is released under the [MIT License](LICENSE). By contributing, you agree that your contribution is released under the same licence.

## Code of conduct

Everyone taking part in the project is expected to follow the [code of conduct](CODE_OF_CONDUCT.md).
