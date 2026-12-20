# dolibarr-rest-plus

[![CI](https://github.com/kevinb6e/dolibarr-rest-plus/actions/workflows/lint.yml/badge.svg)](https://github.com/kevinb6e/dolibarr-rest-plus/actions/workflows/lint.yml)
[![Integration](https://github.com/kevinb6e/dolibarr-rest-plus/actions/workflows/integration.yml/badge.svg)](https://github.com/kevinb6e/dolibarr-rest-plus/actions/workflows/integration.yml)
[![License: GPL-3.0](https://img.shields.io/badge/License-GPL--3.0-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php)](https://www.php.net/)

Public Dolibarr module providing signed webhooks, atomic create-with-lines,
idempotency keys, rate limiting, and raw document download. Built for the Dolibarr community.

- **Module ID:** 145330 (wiki reservation pending)
- **Technical root:** `restplus` (directory, `modRestplus`, URL root `/restplus/v1/`)
- **License:** GPL-3.0
- **OpenAPI spec:** [`openapi.yaml`](openapi.yaml) · [`openapi.json`](openapi.json)

## Table of contents

- [Quick start](#quick-start)
- [The problem](#the-problem)
- [Requirements](#requirements)
- [Install](#install)
- [API overview](#api-overview)
- [Webhooks](#webhooks)
- [Idempotency](#idempotency)
- [Rate limiting](#rate-limiting)
- [Error reference](#error-reference)
- [Admin pages](#admin-pages)
- [Docs](#docs)
- [Contributing](#contributing)
- [License](#license)

## Quick start

1. **Create an API key** in Dolibarr (user settings → API key).
2. **Create an invoice with lines in one call:**

```bash
curl -X POST https://example.com/api/index.php/restplus/v1/invoices \
  -H "DOLAPIKEY: mykey" -H "Content-Type: application/json" \
  -d '{
    "socid": 7,
    "date": "2026-12-20",
    "lines": [
      {"desc": "Consulting", "subprice": 1999, "qty": 2, "tva_tx": 20}
    ]
  }'
# → 201 with the full serialized invoice, lines included
```

3. **Register a webhook target** in **Home → Modules → Restplus → setup**: add a
   target URL, subscribe to event types, press **Send test ping**.
4. **Verify the signature** with the [PHP snippet](#verifying-signatures) below.

## The problem

Dolibarr's REST API has gaps that make integration painful. Nine verified against current core:

| # | Gap | Handled |
|---|-----|---------|
| 1 | No proper webhooks — core modWebhook sends raw dumps, no HMAC, no retry | **Fixed in-module** + [upstream](docs/upstream-issues.md) |
| 2 | `POST /invoices` silently ignores nested `lines` — forces N+1 | **Fixed in-module** + [upstream](https://github.com/Dolibarr/dolibarr/issues/44636) |
| 3 | Create returns only rowid — forces read-back GET | **Fixed in-module** (201 full resource) |
| 4 | Zero-match inconsistency — 404 vs `200 []` | [Upstream](docs/upstream-issues.md) |
| 5 | `num_paiement` silently ignored | [Upstream](docs/upstream-issues.md) |
| 6 | No idempotency keys — retries create duplicates | **Fixed in-module** (`Idempotency-Key`) |
| 7 | Document download returns base64 JSON envelope | **Fixed in-module** (raw bytes) |
| 8 | Date format inconsistency — epoch vs datetime strings | [Upstream](docs/upstream-issues.md) |
| 9 | Credit notes are type-2 invoices — no dedicated endpoint | **Fixed in-module** (dedicated `/credit-notes` endpoints) |

The module fixes gaps 1, 2, 3, 6, 7, 9 **additively** on its own endpoint root: no core patches,
no shadowed routes. Core-wide gaps (4, 5, 8) are filed as upstream issues.

## Requirements

| Component | Version |
|-----------|---------|
| Dolibarr | 20.0 → 24.0 stable |
| PHP | 8.1+ (`declare(strict_types=1)`, PSR-12) |

CI matrix: PHP 8.1/8.2/8.3 × Dolibarr 20.0/24.0. Only stable Dolibarr APIs used.

## Install

The repo root **is** the module directory:

```bash
cp -r dolibarr-rest-plus /var/www/html/htdocs/custom/restplus
# then enable "Restplus" in Home → Modules/Applications
```

Uninstalling leaves zero behavioral trace.

## API overview

All endpoints live under `https://example.com/api/index.php/restplus/v1/`.

**Full reference:** [`openapi.yaml`](openapi.yaml) — OpenAPI 3.1, generated from code
annotations by `composer openapi`. CI fails on drift.

**Interactive explorer:** once the module is enabled, any logged-in user can browse
and test the API at `/custom/restplus/api-doc.php` (also linked from the Tools menu
and the admin setup page). The page serves Swagger UI with the spec URL rewritten
to the current Dolibarr instance, and prompts for your `DOLAPIKEY` to enable
"Try it out" directly from the browser.

**Resources:** invoices (with actions, draft-only delete) · credit-notes (with actions) · proposals · payments · products · thirdparties (with stats, search filters) · contacts (CRUD, search filters) · expenses (employee reports, with receipts) · business-expenses (simple tracking, with receipts) · tax-rates · recurring-invoices · orders · accounting (journal entries read + balanced manual piece creation, chart of accounts, balances, trial balance) · documents (download and build)

**Conventions shared by all endpoints:**

- **Auth:** `DOLAPIKEY` header. Core rights reused (`facture->creer`, `societe->lire`, ...). Module-owned business expenses use `restplus` rights (`read`, `create`, `update`, `delete`). Accounting read endpoints require `accounting->mouvements->lire`, the journal entry write endpoint requires `accounting->mouvements->creer`, and both refuse external portal users (`socid > 0`).
- **Money:** integer minor units (cents). Send `1999` for 19.99. Exception since 2.0.0 (BREAKING, ADR 0012): payment `multicurrency_amount` is a major-unit **decimal string** with up to 8 fractional digits, keeping the `double(24,8)` column precision (KWD, CLF, BTC); it was integer minor units before.
- **Dates:** ISO 8601 UTC for datetimes, `Y-m-d` for pure DATE columns. Input accepts epoch, `Y-m-d H:i:s`, or ISO 8601; day-granularity filters keep the calendar day written in the input offset.
- **Errors:** core `RestException` format via Restler.
- **Lists:** `{data: [...], meta: {paging: {firstUrl, nextUrl, ...}}}` with absolute nav URLs.
- **Embeds:** `?include=lines,thirdparty,payments,creditnotes` on the invoice single read (`contacts` on the thirdparty single read). `payments` embeds the payment list for any caller holding `facture->lire`, the same right `GET /payments` requires (ADR 0010). `creditnotes` embeds the credit notes linked to the invoice, so consumers navigate source ↔ credit note; the credit note read exposes the reverse link through `fk_facture_source`.
- **Search-before-create filters:** `GET /thirdparties` accepts exact-match `ref_ext`, `email` and `vat` filters, AND-combined with each other and with `status`. `GET /contacts` accepts exact-match `ref_ext`, `email` and `thirdparty_id` filters. Values are trimmed; a zero match answers `200 {data: []}`. Email matching is case-insensitive under the default MySQL collations (plain equality, so the email index stays usable) and case-sensitive on PostgreSQL.
- **Thirdparty vocabulary:** responses expose the mirrorable billing fields accepted on write (`tva_intra`, `address`, `zip`, `town`, `country_id`, `country_code`, `ref_ext`, `client`, `fournisseur`, `code_client`, `phone`, `email`) plus the creation timestamp, so a consumer that mirrored a billing identity reads back what it wrote. Both vocabulary twins are exposed like the core API does: `nom` and `name`, `country_id` and `country_code`. The creation timestamp travels as `date_creation`, the property core actually sets on `Societe`; `datec` is still serialized when the underlying object carries it. On write, `name` is accepted as an alias of `nom` (send only one of the two), and `country_code` is resolved to `country_id` when `country_id` is absent, like core `POST /thirdparties`; an unknown code answers 400. The creation timestamp is provider-managed and read-only. `POST /thirdparties` and `PUT /thirdparties/{id}` echo the complete stored record.
- **External reference filters:** `GET /invoices` and `GET /credit-notes` accept an exact-match `ref_ext` filter, trimmed and AND-combined with the other list filters (`status`, `thirdparty_id`, `source_invoice_id`). A zero match answers `200 {data: []}` and array input is rejected with 400, like every single-value parameter.
- **Payment allocations:** every payment shape carries `allocations`, the per-invoice shares read from the payment-invoice allocation table: `[{invoice_id, amount}]` with `amount` in integer minor units. Present on `GET /payments`, `GET /payments/{id}`, `POST /payments`, `POST /invoices/{id}/register-payment`, the invoice `include=payments` embed and `payment.*` webhook payloads, so a split payment shows how much belongs to each invoice. The payment `amount` total is unchanged.

**Key examples:**

```bash
# List invoices with paging and embedded lines
curl "https://example.com/api/index.php/restplus/v1/invoices?page=0&pageSize=20&include=lines" \
  -H "DOLAPIKEY: mykey"

# Download a document as raw bytes (core returns base64 JSON)
curl -o invoice.pdf "https://example.com/api/index.php/restplus/v1/documents/download?modulepart=facture&original_file=FA2412-0001/FA2412-0001.pdf" \
  -H "DOLAPIKEY: mykey"

# Download an invoice PDF by object id (read-only, never generates a file,
# 404 when the document is absent)
curl -o invoice.pdf "https://example.com/api/index.php/restplus/v1/documents/download?modulepart=facture&object_id=42" \
  -H "DOLAPIKEY: mykey"

# Create an order with lines, idempotent
curl -X POST https://example.com/api/index.php/restplus/v1/orders \
  -H "DOLAPIKEY: mykey" -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-4242" \
  -d '{"socid": 7, "lines": [{"desc": "Consulting", "subprice": 1999, "qty": 2, "tva_tx": 20}]}'

# Create a credit note linked to its source invoice (source is validated:
# same entity, same thirdparty, not a credit note, visible to the caller)
curl -X POST https://example.com/api/index.php/restplus/v1/credit-notes \
  -H "DOLAPIKEY: mykey" -H "Content-Type: application/json" \
  -d '{"socid": 7, "fk_facture_source": 42, "lines": [{"desc": "Refund", "subprice": -1999, "qty": 1, "tva_tx": 20}]}'

# Delete a draft invoice (validated, paid or cancelled invoices answer 409,
# credit notes answer 404 and keep their own endpoint)
curl -X DELETE https://example.com/api/index.php/restplus/v1/invoices/42 \
  -H "DOLAPIKEY: mykey"

# Generate a PDF on demand and stream it (write right required, like core builddoc)
curl -o invoice.pdf -X POST "https://example.com/api/index.php/restplus/v1/documents/build?modulepart=facture&original_file=FA2412-0001/FA2412-0001.pdf" \
  -H "DOLAPIKEY: mykey"

# Create a balanced manual journal entry (piece) in one atomic call.
# Amounts are integer minor units; the piece must balance and each line is
# one-sided. doc_date must fall on an open fiscal period, accounts and
# journal must be active in the entity (core rules, ADR 0013).
curl -X POST https://example.com/api/index.php/restplus/v1/accounting/journal-entries \
  -H "DOLAPIKEY: mykey" -H "Content-Type: application/json" \
  -H "Idempotency-Key: od-2026-0001" \
  -d '{"doc_date": "2026-12-20", "doc_ref": "OD-2026-0001", "code_journal": "OD",
       "lines": [
         {"account_number": "411000", "label": "Client X", "debit": 120000},
         {"account_number": "707000", "label": "Sale", "credit": 100000},
         {"account_number": "445710", "label": "VAT", "credit": 20000}
       ]}'
```

**Accounting writes:** `POST /accounting/journal-entries` creates a whole balanced piece in **one transaction** — any line failure rolls every line back, so the API can never leave an unbalanced journal behind (the core UI commits line by line). Invariants mirror the core bookkeeping card: balanced piece (total debit = total credit), one-sided lines, accounts and journal active in the entity, `doc_date` on an open fiscal period (`ACCOUNTANCY_FISCAL_PERIOD_MODE` honored, ADR 0013). The core `BOOKKEEPING_CREATE` trigger fires per line. `piece_num` defaults to `MAX+1` and is refused when already used; `ref` defaults to the piece number. Update and delete of journal entries are intentionally not exposed.

**Documents:** `POST /documents/build` generates the document when absent (or when `regenerate=1` is passed) and streams the raw bytes, so the generate-then-download chain lives under the restplus root. Generation requires the **write** right on the module, mirroring the core `builddoc` endpoint; `GET /documents/download` requires the read right only (ADR 0011). Generation goes through the core business objects, never the core API class. Both endpoints accept an `object_id` input variant that derives the document path from the object ref and covers the moduleparts whose documents live in the ref-named directory (invoices, orders, proposals, contracts, shipments, expense reports, interventions); for the other moduleparts pass `original_file`. On the download endpoint the variant is strictly read-only: it never generates or modifies a file, a missing document answers 404 and an invalid id answers 400, with the same read rights, entity scoping and external-user rules as the `original_file` path. Supported moduleparts: `facture`, `supplier_invoice`, `order`, `proposal`, `contract`, `shipment`, `expensereport`, `intervention` and their core aliases. Invoice reads also carry `last_main_doc`, the persisted column `Facture::fetch` loads with the relative path of the last main generated document (empty when none was ever generated), so a consumer mirroring documents sees what exists without calling build.

**Contacts:** `GET /contacts`, `GET /contacts/{id}`, `POST /contacts`, `PUT /contacts/{id}` and `DELETE /contacts/{id}` expose the contact resource the webhooks already emit. Rights are the core contact permissions (`societe->contact->lire`, `creer`, `supprimer`), and the ownership rules mirror the core contact access: external users only see and create contacts of their own thirdparty, a private contact stays visible to its creator, and any supplied `socid` is validated against the thirdparties visible to the caller. `POST /contacts` honors the `Idempotency-Key` header. The serializer and the input carry `ref_ext`, `socid`, `lastname`, `firstname`, `email` and the three phone fields, so a consumer can search by `ref_ext` before it creates and round-trip every field.

## Webhooks

Dolibarr triggers → signed, retried webhook deliveries. 64 event types + `ping`.

**Event types:** `invoice.*` (9) · `creditnote.*` (9) · `proposal.*` (7) · `payment.*` (4) · `product.*` (3) ·
`expense.*` (6) · `businessexpense.*` (3) · `thirdparty.*` (5) · `contact.*` (4) · `recurringinvoice.*` (3) · `order.*` (9) · `bankline.*` (2 emitted) · `ping`

**Credit notes:** core fires the `BILL_*` triggers for credit notes too (a credit note is a type=2 invoice). Restplus relabels the event from the observed object, so a credit note write publishes `creditnote.*`, never a mislabeled `invoice.*` event. Consumers subscribing to `invoice.*` only receive standard invoices.

**Bank lines:** `bankline.updated` and `bankline.deleted` are emitted. Core fires no trigger on bank line insert and fires `BANKACCOUNTLINE_MODIFY` for both edits and reconciliation, so no `bankline.created` or `bankline.reconciled` events exist (see `docs/upstream-issues.md`).

**Envelope** (Stripe-style):

```json
{
  "id": "evt_9f2c7a41-b6d8-4c3e-8a1f-5d2e7c9a0b41",
  "type": "invoice.created",
  "created": 1766401402,
  "data": { "object": { "...": "same whitelist serializer as REST" } }
}
```

**Delivery:** at-least-once, ordering not guaranteed. Deduplicate on `id` /
`X-Restplus-Event-Id`. Backoff: `+5m/+30m/+2h/+8h/+24h` (configurable). Cron every 5 min.

**Signature:** `X-Restplus-Signature: t=<ts>,v1=<hmac-sha256>` over `"<ts>.<raw body>"`.

### Verifying signatures

```php
<?php
$secret = 'the-target-secret-from-the-admin-page';
$header = $_SERVER['HTTP_X_RESTPLUS_SIGNATURE'] ?? '';

if (!preg_match('/t=(\d+),v1=([0-9a-f]{64})/', $header, $m)) {
    http_response_code(400); exit('Missing or malformed signature');
}
if (abs(time() - (int)$m[1]) > 300) {
    http_response_code(400); exit('Stale timestamp');
}
$payload = file_get_contents('php://input');
$expected = hash_hmac('sha256', $m[1].'.'.$payload, $secret);
if (!hash_equals($expected, $m[2])) {
    http_response_code(400); exit('Invalid signature');
}
$event = json_decode($payload, true);
// Deduplicate on $event['id'].
```

## Idempotency

All POST endpoints accept `Idempotency-Key`. Network retries never create duplicates.

- **Same key + same payload:** stored response replayed with `X-Restplus-Idempotent-Replay: true`.
- **Same key + different payload:** 422.
- **Concurrent same key:** 409.
- **Abandoned claim:** a key claimed but never answered is reaped after 5 minutes, so a killed process cannot block retries for a day.
- **TTL:** 24h (`RESTPLUS_IDEMPOTENCY_TTL`). DB-decides via unique index.

## Rate limiting

Write endpoints (POST/PUT/DELETE) rate limited per API user. GET endpoints not limited. The bucket identity derives from the authenticated user id, never from a request parameter.

- **Limit:** 100 req/min default (`RESTPLUS_RATELIMIT_PER_MINUTE`, admin-tunable).
- **Exceeded:** 429 + `Retry-After` header.
- **Headers:** `X-RateLimit-Limit`, `X-RateLimit-Remaining` on write responses.
- **Storage:** DB token bucket, hash of the bucket identity only.

## Error reference

| Status | Meaning |
|--------|---------|
| 400 | Validation failed (collected `errors` array), unknown field, bad param value |
| 401 | Authentication required |
| 403 | Rights missing or access denied |
| 404 | Resource not found (single read) |
| 409 | Idempotency key concurrent, state conflict (non draft delete, delete guard) |
| 422 | Idempotency key reused with different payload |
| 429 | Rate limit exceeded (`Retry-After` header) |
| 500 | Creation failed |
| 503 | Database error on list |

Zero-match **list** → 200 `[]`. Zero-match **single read** → 404.

## Admin pages

**Home → Modules/Applications → Restplus → setup** (admin-only):

1. **Targets** — CRUD, secret lifecycle (auto-generated, masked, rotatable), event subscriptions, test ping.
2. **Deliveries** — log with filters, attempt history, replay button.
3. **Settings** — cron frequency, retry schedule, timeout, idempotency TTL, signature tolerance, rate limit.

## Docs

- [`openapi.yaml`](openapi.yaml) / [`openapi.json`](openapi.json) — OpenAPI 3.1 spec
- [`AGENTS.md`](AGENTS.md) — development conventions (ponytail + caveman principles)
- [`docs/SPEC.md`](docs/SPEC.md) — approved specification
- [`docs/adr/`](docs/adr/) — architecture decision records (13)
- [`docs/upstream-issues.md`](docs/upstream-issues.md) — upstream Dolibarr issues filed
- [`CHANGELOG.md`](CHANGELOG.md) — release notes
- [`CONTRIBUTING.md`](CONTRIBUTING.md) — how to contribute

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Read [AGENTS.md](AGENTS.md) first.
Issues: [github.com/kevinb6e/dolibarr-rest-plus/issues](https://github.com/kevinb6e/dolibarr-rest-plus/issues).

## License

GPL-3.0 — see [LICENSE](LICENSE).
