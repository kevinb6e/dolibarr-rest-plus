# dolibarr-rest-plus

Public Dolibarr module providing signed webhooks, fixed invoice create with nested lines,
idempotency keys, and raw document download. Built for the Dolibarr community.
v1 scope: webhooks, create-with-lines, idempotency, raw download. v1.1: unified payments, credit notes.

PHP 8.1+ / Dolibarr 20.0+. Repo root **is** the module directory — deploy = copy into
`htdocs/custom/restplus/` on the Dolibarr server.

Technical root word: `restplus` (dir, descriptor `modRestplus`, API class `api_restplus`,
URL root `/restplus/v1/`). Repo/brand name: `dolibarr-rest-plus`.
Module numeric ID: **145330** (planned — wiki reservation pending, see issue #02).

## Repo state

Work happens on `main`. The module is not yet written — only the plan exists.
Implementation starts at the first ticket.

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

## Issue tracker

GitHub is the tracker. Drive it with the `gh` CLI.

- Read: `gh issue list`, `gh issue view <N>`
- Write: `gh issue create`, `gh issue close <N>`, `gh pr create`
- An issue is the unit of work: branch from it, close it from the PR body with `Fixes #N`.

## Spec-driven development

The plan is produced with Matt Pocock's skills: `grilling` → `to-spec` → `to-tickets`.
The spec lives at `docs/SPEC.md`. Tickets are staged as local files under `.scratch/api-bridge/issues/`
and published as GitHub issues.

Rules that keep it honest:

- The spec is reviewed before code is written. A spec change is a diff, reviewed like code.
- Every acceptance criterion becomes a test.
- Code that disagrees with the spec is a bug in one of them.

## Testing

Three layers:

1. **PHPUnit** (pure logic, no DB): HMAC signature computation, payload envelope builder,
   event-type mapping, idempotency hashing, retry-schedule computation. Logic lives in small
   testable classes, not inline in the API class.
2. **REST integration tests**: against a real Dolibarr (core prior art: `AbstractRestAPITest`
   and/or hurl). Webhook delivery tested via a capture script.
3. **CI (GitHub Actions)**: lint + phpstan + PHPUnit on PHP 8.1/8.2/8.3. Integration suite on
   Dolibarr docker matrix: minimum oldest (20.0) + latest stable (24.0).

Work test-first (TDD): RED then GREEN. No implementation lands without a test that failed first.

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
