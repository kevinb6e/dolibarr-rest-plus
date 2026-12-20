# ADR 0009: Payment multicurrency_amount precision deferred

## Status

Superseded by ADR 0012 (breaking change approved and shipped in 2.0.0)

## Context

Issue #43: `PAYMENT_WHITELIST.multicurrency_amount` is typed `money`
(integer minor units, 2 decimals) while the column is `double(24,8)`.
Currencies with more than 2 minor units (KWD, CLF, BTC) lose precision.

Changing the field from int to decimal string is a breaking change for
existing consumers (console.cyanet.fr parses payments today). It must ship
as an explicit, documented CHANGE in a versioned release, coordinated with
consumer updates, not silently inside a bugfix batch.

## Decision

Keep `multicurrency_amount` as integer minor units (2 decimals) in the
current release. Record the limitation in the OpenAPI Payment schema.
Plan the breaking change for the next versioned release: convert to a
decimal string (same pattern as accounting journal entries in #38), with
a CHANGELOG CHANGE entry and consumer migration notes.

## Consequences

- No response shape change in this release.
- Consumers handling KWD/CLF/BTC must accept 2-decimal rounding until the
  versioned release ships.
- The versioned release must bump the Payment schema and document the
  migration path.
