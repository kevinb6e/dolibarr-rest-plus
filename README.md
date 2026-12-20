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

## Endpoint reference

### POST /dolibridge/v1/invoices

Creates an invoice with its lines in one call, atomically. Requires the same
rights as core create (`facture->creer` plus thirdparty access).

- Body: core `POST /invoices` header field names, plus an optional `lines` array
  whose items use core `POST /invoices/{id}/lines` field names.
- Unknown fields are rejected with 400. Every validation error (header and all
  lines) is collected into a single 400 response, in the `errors` detail array.
- Money fields (`total_ht`, `total_tva`, `total_ttc`, `subprice`, `pa_ht`, ...)
  are **integer minor units** (cents) in both directions. Send `1999` for 19.99.
  The single conversion to major units happens at the API edge.
- Dates accept epoch, `Y-m-d H:i:s`, or ISO 8601. Responses are ISO 8601 UTC.
- Null means the field is omitted. Send nothing rather than an empty string.
- Response: 201 with the full serialized invoice, lines included. No read-back GET.
- A failing line rolls back the whole invoice. Core triggers (`BILL_CREATE`) fire
  normally inside the transaction.

```bash
curl -X POST https://example.com/api/index.php/dolibridge/v1/invoices \
  -H "DOLAPIKEY: mykey" -H "Content-Type: application/json" \
  -d '{
    "socid": 7,
    "date": "2026-12-20",
    "lines": [
      {"desc": "Consulting", "subprice": 1999, "qty": 2, "tva_tx": 20}
    ]
  }'
```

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
