# dolibarr-api-bridge

Public Dolibarr module providing signed webhooks, fixed invoice create with nested lines,
idempotency keys, and raw document download. Built for the Dolibarr community.

v1 scope: webhooks, create-with-lines, idempotency, raw download.
v1.1 (planned): unified payments, credit notes.

## The problem

Dolibarr's REST API has gaps that make integration painful:

1. **No proper webhooks** — core modWebhook sends raw object dumps, no HMAC, no retry.
2. **POST /invoices ignores nested `lines`** — forces N+1 per-line creation.
3. **Create returns only rowid** — forces a read-back GET for ref, totals, etc.
4. **No idempotency keys** — retries can create duplicates.
5. **Document download returns base64 JSON** — not raw bytes.

This module fixes gaps 1–5 additively (no core patches). Gaps in core consistency
(zero-match 404 vs 200 [], date formats, `num_paiement`) are filed as upstream issues.

## Install

Copy this repo into `htdocs/custom/dolibridge/` on your Dolibarr server, then enable
the module in **Home → Modules/Applications**.

Requires: Dolibarr 20.0+, PHP 8.1+.

## Quick start

See `docs/SPEC.md` for the full specification and `README.md` (v1.0.0) for the
complete endpoint reference, webhook guide, and idempotency guide.

## Docs

- [`AGENTS.md`](AGENTS.md) — development conventions and invariants
- [`docs/SPEC.md`](docs/SPEC.md) — the approved spec
- [`docs/adr/`](docs/adr/) — settled decisions
- [`docs/upstream-issues.md`](docs/upstream-issues.md) — upstream Dolibarr issues filed by this project

## Issues

Implementation plan lives as [GitHub issues](https://github.com/kevinb6e/dolibarr-api-bridge/issues),
numbered #1–#13 in dependency order.

## License

GPL-3.0 — see [LICENSE](LICENSE).
