# dolibarr-rest-plus

Public Dolibarr module providing signed webhooks, fixed invoice create with nested lines,
idempotency keys, rate limiting, raw document download, and full CRUD for proposals,
payments, products, expenses, tax rates, and thirdparties. Built for the Dolibarr community.

PHP 8.1+ / Dolibarr 20.0+. Repo root **is** the module directory — deploy = copy into
`htdocs/custom/restplus/` on the Dolibarr server.

Technical root word: `restplus` (dir, descriptor `modRestplus`, API class `api_restplus`,
URL root `/restplus/v1/`). Repo/brand name: `dolibarr-rest-plus`.
Module numeric ID: **145330** (wiki reservation pending, see issue #02).

## Repo state

v1.0+ implemented. 38 API paths covering: invoices (CRUD + actions), orders (CRUD + validate/close),
proposals (CRUD + convert-to-invoice), payments (CRUD + send), products (CRUD), thirdparties
(CRUD + stats), recurring-invoices (CRUD), expenses (CRUD + receipts), tax-rates (CRUD),
documents/download. Signed webhooks with 40+ event types. OpenAPI 3.1 + Swagger UI at
`/custom/restplus/api-doc.php`. 365 PHPUnit tests.

## Working relationship

- The developper drives: they set tempo and direction. I advise and write code with them, not autonomously.
- Simplest method wins — shortest path to the target. Reuse Dolibarr core before adding.
- Minimize thinking tokens. Reason only as much as necessary. Do not loop, re-evaluate correct
  ideas, or generate long theoretical discussions. Prefer action and verification over endless
  deliberation. Be concise in both thinking and final response.
- This is a **public** module: every decision must be defensible to the Dolibarr community.
  Code quality, documentation, and backward compatibility are not optional.

## Non-negotiable Dolibarr rules

- **DB abstraction only**: `$db` for all queries. Never native PDO/MySQLi. Always `$db->prefix()`.
- **Input handling**: `GETPOST()` / `GETPOSTINT()` / `GETPOSTARRAY()`. Never `$_GET`/`$_POST`.
  One documented exception: `getSingleValueParam()` reads `$_GET`/`$_POST` raw **only to detect
  and reject array input** (`?name[]=x`) before GETPOST sanitization — most GETPOST filters cast
  arrays to the string "Array", so the check must happen on the raw value. The parameter value
  itself still flows through GETPOST.
- **HTTP calls**: `getURLContent()`. Never native curl.
- **Dolibarr wrappers**: `dol_now()`, `dol_strlen()`, etc. Check `htdocs/core/lib/` first.
- **SQL escaping**: `$db->escape()` for strings, `((int) $var)` for integers.
- **PSR-12**, TAB indentation, English comments, `declare(strict_types=1)` in every PHP file.
- **Action/View separation**: action logic separate from rendering.
- **Hooks first**: check `$hookmanager->executeHooks()` before adding core-touching logic.
- **Strictly additive**: this module only ADDS endpoints under `/restplus/v1/`. It never shadows,
  patches, or modifies core Dolibarr behavior. Uninstall leaves zero behavioral trace.
- **Stable APIs only**: depend on business classes (`Facture`, `Societe`, `Contact`), triggers,
  cron, `$db`, `GETPOST`, `getURLContent`, `DolibarrApi` + Restler annotations. Never reference
  core API classes (they get renamed). Never reference Restler internals.

## Invariants

**Strictly additive.** The module adds endpoints under its own root. Core behavior is untouched.
Consistency gaps in core (zero-match 404 vs 200 [], date formats, `num_paiement`) are filed as
upstream issues, not worked around in-module by shadowing core.

**Money — cents at rest.** Integer count of the smallest unit. Never a float for storage or
arithmetic. One conversion boundary at the API edge.

**Provider I/O — never inside a DB transaction.** Webhook triggers insert into the queue table
(same transaction as the Dolibarr action). The cron delivers outside any transaction.

**Idempotency — the database decides.** Unique index on `(user, endpoint, key_hash)`. Same key +
same request hash → replay. Same key + different hash → 422. Concurrent same key → 409.

**Webhook delivery — at-least-once.** Receivers dedup on event `id`. Ordering not guaranteed.
Stripe-style envelope: `{id, type, created, data: {object}}`.

**Serializer — one whitelist, two surfaces.** Same serializer builds webhook payloads and REST
responses. Explicit whitelist. Internal Dolibarr properties never leak.

**Errors — core-standard.** Throw `RestException` like core endpoints. Inherit Restler's error
serialization. Document specific statuses: 400, 404, 409, 422.

**Dates — ISO 8601 UTC out, liberal in.** All response dates ISO 8601 UTC. Input accepts epoch,
`Y-m-d H:i:s`, or ISO 8601.

**Cross-version compat — 20.0 → current stable.** Depend only on stable APIs. Avoid
version-conditional code; if unavoidable, isolate in one documented compat helper class covered
by tests. CI matrix: oldest supported + latest stable.

**Schema — one source of truth.** The per-table `sql/llx_*.sql` + `.key.sql` files (loaded at
activation by `_load_tables`) are the ONLY schema definition. Do not add a `dolibarr_allversions.sql`
mirror (deleted: it duplicated the schema, and core `upgrade.php` re-ran its non-idempotent
CREATE TABLEs once per core migration file). When the schema changes, existing installs get the
change via version-gated ALTERs in the descriptor `init()` (compare a stored module version
constant, run the ALTER, bump it) — Dolibarr has no per-module migration runner.

## Security patterns (learned from review)

**Entity isolation — every query, every fetch.** All SQL queries MUST filter on entity:
`$sql .= ' AND t.entity IN ('.getEntity('module').')'`. For single-row fetches by rowid,
add `AND t.entity IN (0, '.((int) $conf->entity).')'` (the `0` covers shared reference data
like tax rates). A missing entity clause on a fetch-by-id is a cross-entity data leak.
Found in review: `fetchTaxRateRow()` lacked this — fixed.

**Accountancy tables are NEVER shared.** `llx_accounting_bookkeeping` and
`llx_accounting_account` must use `entity = <current>`, NOT the `IN (0, current)`
shared-reference pattern above — core repeats "Do not use getEntity for accounting
features" throughout `bookkeeping.class.php` and uses strict equality in
`accountingaccount.class.php`. Found in review: the accounting read API used
`IN (0, current)`, leaking entity-0 ledger rows and summing entity-0 movements into
other entities' balances in multicompany — fixed.

**Access control — two layers.** (1) Rights check: `$user->hasRight('module', 'perms')`.
(2) Resource-level check: `DolibarrApi::_checkAccessToResource('module', $id)` — prevents
external users (user->socid > 0) from accessing other thirdparties' resources. Both required
on single-read, update, and delete endpoints. List endpoints filter via SQL instead.

**Input validation — whitelist, not blacklist.** `RestplusResourceInput` defines allowed fields
per resource with type maps. Unknown fields are rejected. Types checked at the boundary.
Never accept raw `$_POST` arrays into business objects.

**File uploads — sanitize, confine, limit.** `RestplusReceiptStore` pattern: `basename()` +
regex to prevent traversal, store under `DOL_DATA_ROOT` (never web-accessible), enforce
size limit, validate encoding (base64 strict mode).

**Delete guards.** Before deleting, check for dependent records. Return 409 if in use.
Pattern: thirdparty delete checks for invoices/orders; tax rate delete checks line tables.

**SQL injection — escape everything.** `$db->escape()` for strings, `((int) $var)` for integers,
`$db->order()` for sort fields (never raw interpolation). No exceptions.

## Reverse proxy awareness

Dolibarr often runs behind Traefik/nginx which terminates SSL. `$_SERVER['HTTPS']` is NOT set
inside the container. When generating absolute URLs (OpenAPI servers, webhook callbacks):

```php
$protocol = 'http';
if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
	|| (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
	|| (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on')
	|| (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
) {
	$protocol = 'https';
}
```

Same logic as Dolibarr's `isHTTPS()` in `blockedlog/lib/securitycore.lib.php`.
For browser-side URL construction, prefer `window.location.origin` over server-detected URLs.

## Module descriptor patterns

**`getDescLong()` override.** The parent `DolibarrModules::getDescLong()` wraps README.md
content in `<div class="moduledesclong">` and `admin/modulehelp.php` wraps it AGAIN.
Double-wrapped nested HTML renders as escaped text in some contexts. Override to return
plain text from `$this->descriptionlong` — let modulehelp.php provide the single wrapper.

**`config_page_url` for external modules.** Use full path: `"/custom/restplus/admin/setup.php"`.
The `'setup.php@restplus'` syntax resolves to `/restplus/admin/setup.php` which is wrong
for modules under `custom/`.

**Menu entries.** Set `'menus' => 1` in `$module_parts` and define `$this->menu[]` array.
Requires module reactivation to register.

**Admin page includes.** External module admin pages need 4 levels of `main.inc.php`
include attempts (not 3 like core modules).

## Issue tracker

GitHub is the tracker. Drive it with the `gh` CLI.

- Read: `gh issue list`, `gh issue view <N>`
- Write: `gh issue create`, `gh issue close <N>`, `gh pr create`
- An issue is the unit of work: branch from it, close it from the PR body with `Fixes #N`.

## Spec-driven development

The plan is produced with Matt Pocock's skills: `grilling` → `to-spec` → `to-tickets`.
The spec lives at `docs/SPEC.md`. Tickets are published as GitHub issues.

Rules that keep it honest:

- The spec is reviewed before code is written. A spec change is a diff, reviewed like code.
- Every acceptance criterion becomes a test.
- Code that disagrees with the spec is a bug in one of them.

## Testing

Three layers:

1. **PHPUnit** (pure logic, no DB): 365 tests covering HMAC signature computation, payload
   envelope builder, event-type mapping, idempotency hashing, retry-schedule computation,
   input validation (ResourceInput), receipt storage (ReceiptStore), serializers, list queries.
   Logic lives in small testable classes, not inline in the API class.
2. **REST integration tests**: against a real Dolibarr (core prior art: `AbstractRestAPITest`
   and/or hurl). Webhook delivery tested via a capture script.
3. **CI (GitHub Actions)**: lint + phpstan + PHPUnit on PHP 8.1/8.2/8.3. Integration suite on
   Dolibarr docker matrix: minimum oldest (20.0) + latest stable (24.0).

Work test-first (TDD): RED then GREEN. No implementation lands without a test that failed first.

**OpenAPI spec**: run `composer openapi` after changing annotations. CI fails on drift.
The spec is generated from `@OA` annotations on API methods — keep them in sync with code.

## Comments

Comments carry the **reason** behind the code and the failure that motivated it, not a description
of what the code shows. One idea per sentence. 25-word sentence ceiling. Six-sentence block
ceiling. No dash punctuation. Long rationale belongs in `docs/` or the tracking issue.

## CHANGELOG

`CHANGELOG.md` imitates the Prometheus changelog: one line per entry,
`- [TAG] Component: sentence. #PR`, under a `## <version> / <date>` heading.
TAG: `NEW`, `FIX`, `CHANGE`, `PERF`, `SEC`, `DEPRECATE`, `REMOVE`.

## Docs structure

- `README.md` — the pitch (9 gaps, which fixed in-module vs upstream), install, quickstart,
  endpoint reference, webhook guide with PHP signature-verification example, idempotency guide,
  error reference, compatibility matrix.
- `docs/SPEC.md` — the approved spec.
- `docs/adr/` — settled decisions, one page each.
- `docs/upstream-issues.md` — live tracker of upstream Dolibarr issues filed by this project.
- `CHANGELOG.md`, `LICENSE` (GPL-3.0), `CONTRIBUTING.md`.

## Upstream contribution

This project files upstream issues on `Dolibarr/dolibarr` for core gaps it cannot fix
additively: (1) `POST /invoices` ignores lines + returns only rowid, (2) zero-match 404-vs-200[]
inconsistency, (3) date-format inconsistency, (4) `num_paiement` silently ignored, (5) documents
download base64 envelope, (6) modWebhook lacks HMAC + retry + clean payloads.

Issues-only in v1. PRs later if maintainers are receptive — the module itself is the prototype.

## Style

Chat responses default to caveman **full** mode: no filler, no hedging, fragments OK.
Prose written *to files* (comments, docs, commits, issue/PR bodies) stays normal English.

## Development Process

### Ponytail (lazy senior dev)
- Smallest complete change. Reuse existing patterns before writing new code.
- No abstraction, wrapper, or boilerplate nobody asked for. No "for later" code.
- Comment only the WHY in one line, not the what.
- Never cut: validation at trust boundaries, error handling, security.
- New non-trivial logic gets one small test. Trivial changes need none.

### Caveman (terse communication)
- Commit messages: short, intent only. No fluff.
- Code comments: one line, why not what.
- Reports: answer first, then facts. No greeting, no recap, no closer.

## Code review checklist

When reviewing implementations (own or subagent), verify:

1. **Entity isolation**: every SQL query has `entity IN (getEntity(...))` or
   `entity IN (0, current)`. Check single-row fetches by rowid — easy to miss.
2. **Access control**: single-read/update/delete have both `hasRight()` AND
   `_checkAccessToResource()`. List endpoints filter via SQL.
3. **SQL injection**: no raw variable interpolation. `$db->escape()` for strings,
   `((int))` for integers, `$db->order()` for sort.
4. **Input validation**: whitelist pattern (ResourceInput), unknown fields rejected.
5. **File handling**: basename sanitization, confined storage path, size limits.
6. **Delete guards**: dependent record check before delete, 409 if in use.
7. **Idempotency**: all POST endpoints use `idempotentPost()` wrapper.
8. **Rate limiting**: all write endpoints call `checkRateLimit()` first.
9. **Webhook events**: new resources have created/updated/deleted events registered.
10. **OpenAPI**: annotations match code, `composer openapi` produces no drift.
11. **Tests**: new logic has tests, full suite passes.
