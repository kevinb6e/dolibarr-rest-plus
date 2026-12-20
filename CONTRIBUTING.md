# Contributing to dolibarr-api-bridge

Thanks for your interest in contributing. This module follows Dolibarr project
conventions strictly — read `AGENTS.md` before writing any code.

## Development setup

1. Clone this repo into `htdocs/custom/dolibridge/` on a Dolibarr 20.0+ install.
2. Enable the module in **Home → Modules/Applications → Interface → Dolibridge**.
3. Run tests: `vendor/bin/phpunit test/phpunit/` (unit tests, no DB required).

## Running the integration suite

The hurl suite under `test/hurl/api/dolibridge/` runs against a real
Dolibarr instance spun up by the docker harness in `test/docker/`.
See `test/docker/README.md` for the full documentation.

```bash
# Oldest supported version
test/docker/run.sh

# Latest stable
test/docker/run.sh dolibarr/dolibarr:24.0.4-php8.5
```

Requirements: docker with the compose plugin, curl, and hurl. The harness
auto installs Dolibarr, activates the module, creates the fixtures (a
thirdparty, a draft invoice, a restricted user, a download fixture file),
then runs every hurl file and tears everything down. `KEEP=1` leaves the
containers running for debugging. CI runs the same script on the Dolibarr
20.0 and 24.0 images, so a green local run on both images matches CI.

## Pull request process

1. Branch from `main`. One issue per branch.
2. Work test-first (TDD): write the failing test (RED), then the minimum code (GREEN), then refactor.
3. Every acceptance criterion in the issue becomes a test.
4. Run `php -l` on every modified file. CI runs lint on PHP 8.1/8.2/8.3.
5. Comments carry the **reason**, not the description. 25-word sentence ceiling, 6-sentence block ceiling, no dash punctuation.
6. Update `CHANGELOG.md` with a Prometheus-format entry.
7. Reference the issue in the PR body with `Fixes #N`.

## Code standards

- PSR-12, TAB indentation, `declare(strict_types=1)` in every PHP file.
- `$db` abstraction only. `GETPOST*` for input. `getURLContent()` for HTTP.
- Dolibarr wrappers: `dol_now()`, `dol_strlen()`, etc.
- SQL escaping: `$db->escape()`, `((int))` casts. Prefix SQL fragments (`$sqlWhereClause`).
- Strictly additive: never shadow or patch core Dolibarr files.
- Stable APIs only: business classes, triggers, cron, `$db`, `GETPOST`, `getURLContent`, `DolibarrApi`.

## Reporting bugs

File an issue on this repo. Include Dolibarr version, PHP version, and steps to reproduce.
