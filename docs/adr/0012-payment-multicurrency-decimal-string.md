# ADR 0012: Payment multicurrency_amount becomes a decimal string (breaking)

## Status

Accepted — supersedes ADR 0009, shipped in 2.0.0

## Context

Issue #43, approved by the maintainer. `PAYMENT_WHITELIST.multicurrency_amount`
was typed `money` (integer minor units, 2 decimals) while the column is
`double(24,8)`: currencies with more than 2 minor units (KWD 3, CLF 4, BTC 8)
lose precision. ADR 0009 deferred the fix because changing the response shape
is breaking for existing consumers (console.cyanet.fr parses payments today).
The maintainer approved the breaking change and the versioned release.

## Decision

- `multicurrency_amount` serializes as a **major-unit decimal string** with up
  to 8 fractional digits, using the same `toDecimalString()` conversion as the
  accounting journal entries (#38). Null stays null.
- The payment **input** boundary is unchanged: it accepts no multicurrency
  fields, so only responses change.
- The module version bumps to **2.0.0** and the CHANGELOG carries a BREAKING
  entry, per the versioned-release requirement of the issue.

## Consumer migration path

Before (1.x): `multicurrency_amount` was integer minor units of the payment
currency, e.g. `1234` for 12.34 KWD (already rounded to 2 decimals).

After (2.0.0): `multicurrency_amount` is a decimal string in major units, e.g.
`"12.345"` for 12.345 KWD. Consumers must parse it as a decimal (string or
float), not as integer minor units. Divide-by-100 logic must be removed for
this field only; every other money field keeps integer minor units.

## Consequences

- Consumers still on the 1.x parsing see wrong amounts (100x too small) until
  they migrate — the reason this ships as a major version with a CHANGELOG
  BREAKING entry, not inside a bugfix batch.
- Precision for >2-decimal currencies is preserved end to end.
