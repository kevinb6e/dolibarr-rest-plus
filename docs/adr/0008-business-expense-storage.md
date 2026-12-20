# ADR 0008: Business expenses — module-owned table

## Status

Accepted

## Context

Issue #33 asks for simple business expense tracking, distinct from the employee
expense report workflow in Dolibarr's `expensereport` module. The options were
the bank ledger (`llx_bank`), accounting entries, or a module-owned table.

## Decision

Store business expenses in the module-owned table `llx_restplus_businessexpense`,
with one row per expense and amounts as integer minor units.

Receipts stay in the module data directory under
`DOL_DATA_ROOT/restplus/receipts/business-expenses/<id>` and reuse
`RestplusReceiptStore` with a namespace so they cannot collide with employee
expense report receipts.

The module also declares its own `restplus` rights (`read`, `create`, `update`,
`delete`) because this resource owns its data and must not depend on a core
module being enabled. This amends ADR 0006 for module-owned resources.

## Consequences

- No dependency on `banque` or `accounting` being enabled.
- No core ledger or bank transaction is modified, preserving strictly additive behavior.
- Amounts are stored as integers and converted only at the API boundary.
- Receipts deleted with their expense, and deleting an expense removes its receipt directory.
- Webhook events `businessexpense.created`, `businessexpense.updated`, and
  `businessexpense.deleted` are enqueued directly by the API.
