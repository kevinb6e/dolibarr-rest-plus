# ADR 0006: Permissions — reuse core rights, zero new endpoint rights

## Status

Accepted

## Context

The module could declare its own permission rights, or reuse the core rights that guard
the operations it mirrors.

## Decision

Bridge endpoints check the **same rights as the core operation they mirror**:

- Create invoice → `facture->creer` + thirdparty access checks.
- Document download → core's document access checks.

Admin UI → `$user->admin`.

API authentication is identical to core (`DOLAPIKEY` header / Bearer, `{@requires user,external}`).

No module-specific right gating endpoints in v1.

## Consequences

- Least surprise for Dolibarr admins — existing user permissions work unchanged.
- No new permission matrix to manage.
- A future `dolibridge->use` master right is a v1.1 candidate if defense-in-depth is needed.

## Alternatives considered

- **Module-specific rights** (`dolibridge->read`, `dolibridge->write`): rejected for v1 —
  adds a permission matrix without clear benefit; core rights already guard the operations.
