# ADR 0001: Strictly additive distribution

## Status

Accepted

## Context

Dolibarr's custom module directory (`htdocs/custom/`) is resolved first by `dol_buildpath()`,
which means a module *could* shadow core API classes or collide routes at `addAPIClass()`.
Both are unsupported and order-dependent.

## Decision

This module is **strictly additive**. It only ADDS endpoints under `/dolibridge/v1/`.
It never shadows, patches, or modifies core Dolibarr behavior. Uninstall leaves zero
behavioral trace.

Core consistency gaps (zero-match 404 vs 200 [], date formats, `num_paiement`) are filed
as upstream issues on `Dolibarr/dolibarr`, not worked around in-module.

## Consequences

- `Idempotency-Key` can only be honored on bridge endpoints, not core `POST /invoices`.
  This is acceptable: the bridge create-with-lines endpoint becomes the idempotent path.
- Core behavior changes require upstream PRs, not module-side patches.
- The module is Dolistore-acceptable (additive modules can be merged upstream later).

## Alternatives considered

- **Shadow core API classes**: rejected — breaks on core file renames (`api_facture` →
  `api_invoices` precedent), route collisions are undefined behavior, silent breaking
  change for existing integrations.
