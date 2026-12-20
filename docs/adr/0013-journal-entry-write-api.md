# ADR 0013: Journal entry write API — manual bookkeeping pieces

## Status

Accepted (issue #37, un-parked by maintainer approval)

## Context

Issue #37 was parked: bookkeeping writes can corrupt fiscal data, and no
consumer need existed. The maintainer approved it. Core exposes no write
endpoint for the ledger (its accountancy API is export-only), and the core UI
commits manual pieces line by line — a failure mid-piece leaves an unbalanced
journal, which is exactly what double-entry bookkeeping must never do.

## Decision

`POST /restplus/v1/accounting/journal-entries` creates a whole balanced piece
(manual journal entry) in **one module-owned database transaction**, mirroring
the core `BookKeeping::create()` insert column for column.

Invariants enforced at the boundary, all mirroring core UI rules:

- Internal users only (`socid > 0` refused) and the core right
  `accounting->mouvements->creer` — the same right the core bookkeeping card
  checks.
- **Balanced piece**: sum(debit) = sum(credit) > 0, compared in integer minor
  units before any float conversion.
- **One-sided lines**: each line carries exactly one non-zero amount (debit
  or credit), never both, never neither.
- **Accounts**: every `account_number` must exist in `llx_accounting_account`
  with `entity = current` and `active = 1`; `label_compte` is copied from the
  chart, never trusted from the payload.
- **Journal**: `code_journal` must exist in `llx_accounting_journal` with
  `entity = current` and `active = 1` — the core UI only offers active
  journals.
- **Fiscal periods**: mirrors core `validBookkeepingDate()`. With
  `ACCOUNTANCY_FISCAL_PERIOD_MODE=blockedonclosed`, a date inside a closed
  fiscal year (statut = 1) is refused; otherwise the date must fall inside an
  open fiscal year (statut = 0). Instances with no fiscal year configured
  refuse writes, exactly like the core UI.
- `doc_ref` (piece reference) is required, like the core UI's "Piece" field;
  `ref` is capped at 30 chars (database limit the core UI also checks).

Deliberate deviations from core, recorded here:

- **Atomicity**: the whole piece commits or rolls back together. Core commits
  line by line; the API must not be able to leave a half-written piece.
- **`ref` default**: when absent, `ref` defaults to the piece number as a
  string instead of core's `BOOKKEEPING_ADDON` numbering module, so the
  behavior does not depend on which numbering module the install activated.
  `piece_num` defaults to `MAX(piece_num)+1` entity-scoped, like core.
- **`doc_type`** defaults to `manual`; the payload may override it with any
  string, like the core UI free field.
- Core's per-line duplicate detection (keyed on doc_type/fk_doc/account/
  label) is **not** reproduced: it exists to protect document-generated
  entries (fk_doc > 0). Manual pieces carry fk_doc = 0 and are protected by
  the Idempotency-Key header instead, like every other restplus write.

Other conventions: input amounts are integer minor units (module standard),
stored as major units like core; the core `BOOKKEEPING_CREATE` trigger is
fired per line after insert so other modules react as on UI-created entries,
and a trigger failure rolls back the piece; Idempotency-Key and rate
limiting apply like on every write endpoint; the response is 201 with the
piece header and the serialized lines (same serializer as the read side).

Update and delete of journal entries are **out of scope** for this ticket:
core delete interacts with lettering and closed periods and needs its own
design. The read side already exists (#34).

## Consequences

- Console.cyanet.fr (or any consumer) can post balanced manual pieces
  Billy.dk-style without touching the core UI.
- A rejected payload never reaches the database: all pure rules are checked
  before the transaction opens.
- Concurrent creates can still collide on `piece_num` (core has the same
  race); the idempotency key covers retries, not distinct concurrent pieces.
