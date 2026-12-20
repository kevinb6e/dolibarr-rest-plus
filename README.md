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
  The response carries every changed record: the invoice and the lines created
  with it, so a consumer never re-reads what it just wrote.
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

### GET /dolibridge/v1/invoices

Lists invoices with paging, filtering, sorting and on demand embeds. Requires
`facture->lire`. External users only see their own thirdparty.

- Query params: `page` (default 0), `pageSize` (default 100, max 1000),
  `status` (`draft|validated|paid|cancelled`), `thirdparty_id`,
  `sortfield` (`rowid|ref|date|total_ht|total_ttc`), `sortorder` (`ASC|DESC`),
  `include` (comma separated: `lines`, `thirdparty`).
- Unknown `status`, `sortfield`, `sortorder` or `include` values are rejected
  with 400. Sort fields reach SQL only through the whitelist.
- Response: `{data: [...], meta: {paging: {...}}}`. `paging` carries `page`,
  `pageSize`, `total`, `pageCount` and absolute `firstUrl`, `previousUrl`,
  `nextUrl`, `lastUrl` that preserve the active query params. `previousUrl`
  and `nextUrl` are null at the edges.
- A zero match list answers 200 with an empty `data` array.

### GET /dolibridge/v1/invoices/{id}

Returns one serialized invoice. `include=lines,thirdparty` embeds the
requested relationships. 404 when the invoice does not exist, 403 when the
API user cannot access it.

### GET /dolibridge/v1/thirdparties

Lists thirdparties with the same paging pattern. Requires `societe->lire`.

- Query params: `page`, `pageSize`, `status` (`active|inactive`),
  `sortfield` (`rowid|nom|name_alias|email|datec`), `sortorder`.
- No `include` on the list: embedding contacts would cost one query per row.
  Use the single read below.

### GET /dolibridge/v1/thirdparties/{id}

Returns one serialized thirdparty. `include=contacts` embeds its contacts.
404 when the thirdparty does not exist, 403 when access is denied.

### GET /dolibridge/v1/recurring-invoices

Lists recurring invoices (templates) with the same paging pattern. Requires
`facture->lire`. External users only see their own thirdparty.

- Query params: `page`, `pageSize`, `status` (`draft|active|suspended`,
  mirroring the core template list: a draft has no frequency),
  `thirdparty_id`, `sortfield` (`rowid|title|date_when|total_ttc`),
  `sortorder`, `include` (comma separated: `lines`).
- Lines stay out of the list unless `include=lines` is requested.
- Response: `{data: [...], meta: {paging: {...}}}` like the invoice list.

### GET /dolibridge/v1/recurring-invoices/{id}

Returns one serialized recurring invoice with its lines. 404 when the
template does not exist, 403 when access is denied.

### POST /dolibridge/v1/recurring-invoices

Creates a recurring invoice with its lines in one call, atomically, and
returns the full serialized resource (201). Requires `facture->creer` plus
thirdparty access. Honors `Idempotency-Key` like the invoice create.

- Body fields: `socid` and `title` are mandatory. Optional: `frequency`,
  `unit_frequency` (`d|m|y`, mandatory when `frequency` is set), `date_when`,
  `nb_gen_max`, `auto_validate`, `generate_pdf`, `suspended`, `usenewprice`,
  `subtype`, `note_private`, `note_public`, `model_pdf`, `fk_projet`,
  `fk_account`, `fk_cond_reglement`, `fk_mode_reglement`, `fk_societe_rib`,
  `date_lim_reglement`, `rule_for_lines_dates`, `entity`, `caller`, and a
  `lines` array (`desc`, `label`, `subprice`, `qty`, `tva_tx`, `fk_product`,
  `date_start_fill`, `date_end_fill`, ...).
- Core only creates a template from an existing invoice. This endpoint
  creates one from scratch: the header row is inserted with an explicit
  column list, then the core `FactureRec::addline` method adds each line,
  so no customer invoice number is burned. A failing line rolls back all.
- Core triggers fire normally (`BILLREC_CREATE`) inside the transaction.
- Money fields are integer minor units, dates are liberal in and ISO 8601
  UTC out, like the invoice create.

### PUT /dolibridge/v1/recurring-invoices/{id}

Updates a recurring invoice. Requires `facture->creer` plus access.
Only the provided fields change. A provided `lines` array replaces the
existing lines wholesale inside the same transaction. `BILLREC_MODIFY`
fires once after every change, so one update produces one webhook event.

### DELETE /dolibridge/v1/recurring-invoices/{id}

Deletes a recurring invoice with its lines. Requires `facture->supprimer`
plus access. Core `FactureRec::delete` is reused, so `BILLREC_DELETE`
fires normally.

### Webhook events for recurring invoices

`BILLREC_CREATE`, `BILLREC_MODIFY` and `BILLREC_DELETE` map to
`recurringinvoice.created`, `recurringinvoice.updated` and
`recurringinvoice.deleted`. The payload `data.object` uses the same
whitelist serializer as the REST responses. Deleted events shrink to
identity fields (`id`, `ref`, `type`).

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
