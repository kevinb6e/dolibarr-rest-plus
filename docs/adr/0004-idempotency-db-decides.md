# ADR 0004: Idempotency — database decides via unique index

## Status

Accepted

## Context

Dolibarr has no idempotency support on POST endpoints. Retries can create duplicates.
Console.cyanet.fr works around this with `ref_ext` breadcrumbs + search-before-create,
which is fragile.

## Decision

`Idempotency-Key` header on all bridge POST endpoints. Table `llx_dolibridge_idempotencykey`
with **unique index on (user, endpoint, key_hash)** — the database decides, not an
in-process check.

- Same key + same request hash → replay stored response with `X-Dolibridge-Idempotent-Replay: true`.
- Same key + different request hash → 422.
- Concurrent in-flight same key → 409 (caught by unique index).
- TTL 24h, expired rows purged by cron.

## Consequences

- Idempotency is scoped per (API user + endpoint + key).
- The bridge create-with-lines endpoint becomes the idempotent creation path.
- Core `POST /invoices` remains non-idempotent (filed as upstream issue).

## Alternatives considered

- **In-process check**: rejected — race conditions, doesn't survive multiple PHP processes.
- **ref_ext breadcrumbs** (Console pattern): rejected — fragile, requires search-before-create,
  doesn't prevent concurrent duplicates.
