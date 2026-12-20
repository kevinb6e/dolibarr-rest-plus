# dolibarr-rest-plus

Public Dolibarr module providing signed webhooks, fixed invoice create with nested lines,
idempotency keys, and raw document download. Built for the Dolibarr community.

v1 scope: webhooks, create-with-lines, idempotency, raw download.
v1.1 (planned): unified payments, credit notes.

- **Module ID:** 145330 (planned — wiki reservation pending)
- **Technical root:** `restplus` (directory, `modRestplus`, API class `api_restplus`, URL root `/restplus/v1/`)
- **License:** GPL-3.0

## The problem

Dolibarr's REST API has gaps and inconsistencies that make integration painful. Nine were
verified against current core:

| # | Gap | Handled |
|---|-----|---------|
| 1 | No proper webhooks — core modWebhook sends raw object dumps, no HMAC, no retry | **Fixed in-module** (signed, retried webhooks) + [upstream issue](docs/upstream-issues.md) |
| 2 | `POST /invoices` silently ignores nested `lines` — forces N+1 per-line creation | **Fixed in-module** + [upstream issue](https://github.com/Dolibarr/dolibarr/issues/44636) |
| 3 | Create returns only the rowid — forces a read-back GET for ref, totals, etc. | **Fixed in-module** (201 full resource) + [upstream issue](https://github.com/Dolibarr/dolibarr/issues/44636) |
| 4 | Zero-match inconsistency — lookup endpoints answer 404, list endpoints answer `200 []` | [Upstream issue](docs/upstream-issues.md) |
| 5 | Fragmented payment recording — `num_paiement` silently ignored, only `num_payment` works | [Upstream issue](docs/upstream-issues.md) |
| 6 | No idempotency keys — retries of POST creates can create duplicates | **Fixed in-module** (`Idempotency-Key`) |
| 7 | Document download returns a base64 JSON envelope instead of raw bytes | **Fixed in-module** + [upstream issue](docs/upstream-issues.md) |
| 8 | Date format inconsistency — some endpoints return epoch seconds, others datetime strings | [Upstream issue](docs/upstream-issues.md) |
| 9 | Credit notes are type-2 invoices — no dedicated endpoint | v1.1 candidate |

The module fixes gaps 1, 2, 3, 6, 7 **additively** on its own endpoint root: no core patches,
no shadowed core routes. Gaps that are core-wide behaviors (4, 5, 8) cannot be fixed without
forking core endpoints, so they are filed as upstream issues — see
[`docs/upstream-issues.md`](docs/upstream-issues.md).

## Requirements

| Component | Version |
|-----------|---------|
| Dolibarr | 20.0 → 24.0 stable (best-effort develop) |
| PHP | 8.1+ (`declare(strict_types=1)`, PSR-12) |

The CI matrix runs the lint suite on PHP 8.1 / 8.2 / 8.3. Only stable Dolibarr APIs are used
(business classes, triggers, cron, `$db`, `GETPOST`, `getURLContent`, `DolibarrApi`).

## Install

The repo root **is** the module directory. Copy it into `htdocs/custom/restplus/` on your
Dolibarr server, then enable the module in **Home → Modules/Applications** (search
"Restplus", module ID 145330).

```bash
cp -r dolibarr-rest-plus /var/www/html/htdocs/custom/restplus
# then enable "Restplus" in Home → Modules/Applications
```

Uninstalling leaves zero behavioral trace: the module only adds endpoints under
`/restplus/v1/` and its own tables (`llx_restplus_*`).

## Quick start

1. **Create an API key** in Dolibarr (user settings → API key), or reuse an existing one.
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

3. **Register a webhook target** in the module admin page (**Home → Modules → Restplus →
   setup**): add a target URL, subscribe it to event types, then press **Send test ping**.
   The ping is delivered immediately and the result is shown inline.
4. **Verify the signature** of the delivered ping with the PHP snippet from the
   [webhook guide](#verifying-signatures) below. You now have a verified signed webhook.

## Conventions shared by all endpoints

- **Authentication:** the standard Dolibarr API key (`DOLAPIKEY` header). Rights are the core
  rights of the mirrored operation (`facture->creer`, `facture->lire`, `societe->lire`, ...).
  External users only see their own thirdparty.
- **Money:** integer minor units (cents) in both directions. Send `1999` for 19.99. The single
  conversion to major units happens at the API edge.
- **Dates:** responses are ISO 8601 UTC. Input accepts epoch, `Y-m-d H:i:s`, or ISO 8601.
- **Null means omitted.** Send nothing rather than an empty string.
- **Errors** use the core format (`RestException` via Restler), so existing Dolibarr error
  handling keeps working. See the [error reference](#error-reference).

## Endpoint reference

All endpoints live under `https://example.com/api/index.php/restplus/v1/`.
A machine-readable OpenAPI 3.1 specification of every endpoint is committed as
[`openapi.yaml`](openapi.yaml) and [`openapi.json`](openapi.json).

### POST /restplus/v1/invoices

Creates an invoice with its lines in one call, atomically. Requires the same
rights as core create (`facture->creer` plus thirdparty access).

- Body: core `POST /invoices` header field names, plus an optional `lines` array
  whose items use core `POST /invoices/{id}/lines` field names.
- Unknown fields are rejected with 400. Every validation error (header and all
  lines) is collected into a single 400 response, in the `errors` detail array.
- A failing line rolls back the whole invoice. Core triggers (`BILL_CREATE`) fire
  normally inside the transaction.
- Response: 201 with the full serialized invoice, lines included. No read-back GET.
- Honors the `Idempotency-Key` header (see the [idempotency guide](#idempotency-guide)).

```bash
curl -X POST https://example.com/api/index.php/restplus/v1/invoices \
  -H "DOLAPIKEY: mykey" -H "Content-Type: application/json" \
  -H "Idempotency-Key: 7f3a9c2e-create-invoice-42" \
  -d '{
    "socid": 7,
    "date": "2026-12-20",
    "lines": [
      {"desc": "Consulting", "subprice": 1999, "qty": 2, "tva_tx": 20}
    ]
  }'
```

### GET /restplus/v1/invoices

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

### GET /restplus/v1/invoices/{id}

Returns one serialized invoice. `include=lines,thirdparty` embeds the
requested relationships. 404 when the invoice does not exist, 403 when the
API user cannot access it.

### GET /restplus/v1/thirdparties

Lists thirdparties with the same paging pattern. Requires `societe->lire`.

- Query params: `page`, `pageSize`, `status` (`active|inactive`),
  `sortfield` (`rowid|nom|name_alias|email|datec`), `sortorder`.
- No `include` on the list: embedding contacts would cost one query per row.
  Use the single read below.

### GET /restplus/v1/thirdparties/{id}

Returns one serialized thirdparty. `include=contacts` embeds its contacts.
404 when the thirdparty does not exist, 403 when access is denied.

### GET /restplus/v1/documents/download

Downloads a document as **raw bytes** with proper headers — a drop-in replacement
for core's `GET /documents/download`, which returns a base64 JSON envelope.
Parameters and access checks mirror core, so a consumer switches by changing one
path segment only.

- Query params: `modulepart` (e.g. `facture`), `original_file` (e.g. `FA2412-0001/FA2412-0001.pdf`),
  optional `subdir` (joined ahead of `original_file`).
- Response: 200 with the raw file bytes, `Content-Type` from the file mimetype,
  `Content-Disposition` and `Content-Length` headers. No JSON envelope, no base64.
- Errors: 400 (bad `modulepart`/`original_file`), 403 (access denied, including
  path traversal attempts), 404 (file not found).

```bash
curl -o invoice.pdf "https://example.com/api/index.php/restplus/v1/documents/download?modulepart=facture&original_file=FA2412-0001/FA2412-0001.pdf" \
  -H "DOLAPIKEY: mykey"
```

### GET /restplus/v1/recurring-invoices

Lists recurring invoices (templates) with the same paging pattern. Requires
`facture->lire`. External users only see their own thirdparty.

- Query params: `page`, `pageSize`, `status` (`draft|active|suspended`,
  mirroring the core template list: a draft has no frequency),
  `thirdparty_id`, `sortfield` (`rowid|title|date_when|total_ttc`),
  `sortorder`, `include` (comma separated: `lines`).
- Lines stay out of the list unless `include=lines` is requested.
- Response: `{data: [...], meta: {paging: {...}}}` like the invoice list.

### GET /restplus/v1/recurring-invoices/{id}

Returns one serialized recurring invoice with its lines. 404 when the
template does not exist, 403 when access is denied.

### POST /restplus/v1/recurring-invoices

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

### PUT /restplus/v1/recurring-invoices/{id}

Updates a recurring invoice. Requires `facture->creer` plus access.
Only the provided fields change. A provided `lines` array replaces the
existing lines wholesale inside the same transaction. `BILLREC_MODIFY`
fires once after every change, so one update produces one webhook event.

### DELETE /restplus/v1/recurring-invoices/{id}

Deletes a recurring invoice with its lines. Requires `facture->supprimer`
plus access. Core `FactureRec::delete` is reused, so `BILLREC_DELETE`
fires normally.

### GET /restplus/v1/orders

Lists orders with paging, filtering, sorting and on demand embeds. Requires
`commande->lire`. External users only see their own thirdparty.

- Query params: `page`, `pageSize`, `status` (`draft|validated|closed|cancelled`,
  mapped on the core constants 0, 1, 3 and -1), `thirdparty_id`,
  `sortfield` (`rowid|ref|ref_client|date|total_ht|total_ttc`),
  `sortorder`, `include` (comma separated: `lines`, `thirdparty`).
- Lines stay out of the list unless `include=lines` is requested.
- Response: `{data: [...], meta: {paging: {...}}}` like the invoice list.

### GET /restplus/v1/orders/{id}

Returns one serialized order. 404 when the order does not exist, 403 when
access is denied. `include=lines,thirdparty` embeds the lines and the
thirdparty.

### POST /restplus/v1/orders

Creates an order with its lines in one call, atomically, and returns the
full serialized resource (201). Requires `commande->creer` plus thirdparty
access. Honors `Idempotency-Key` like the invoice create.

- Body fields: `socid` is mandatory. Optional: `date_commande`,
  `delivery_date`, `ref_client`, `ref_ext`, `fk_project`, `source`,
  `note_private`, `note_public`, `model_pdf`, `cond_reglement_id`,
  `deposit_percent`, `mode_reglement_id`, `fk_account`, `availability_id`,
  `demand_reason_id`, `shipping_method_id`, `warehouse_id`,
  `fk_delivery_address`, `fk_incoterms`, `location_incoterms`,
  `multicurrency_code`, `multicurrency_tx`, `import_key`, `entity`,
  `caller`, and a `lines` array (`desc`, `label`, `subprice`, `qty`,
  `tva_tx`, `fk_product`, `remise_percent`, `date_start`, `date_end`, ...).
- Core `POST /orders` ignores the `lines` array and returns only the rowid.
  This endpoint creates header plus lines inside one transaction through
  the core `Commande::create` and `Commande::addline` methods, so
  `ORDER_CREATE` fires normally and a failing line rolls back all.
- Money fields are integer minor units, dates are liberal in and ISO 8601
  UTC out, like the invoice create.

### PUT /restplus/v1/orders/{id}

Updates an order. Requires `commande->creer` plus access. Only the provided
fields change. A provided `lines` array replaces the existing lines
wholesale inside the same transaction (draft orders only, like the core
card). `ORDER_MODIFY` fires once after every change, so one update produces
one webhook event.

### DELETE /restplus/v1/orders/{id}

Deletes an order with its lines. Requires `commande->supprimer` plus
access. Core `Commande::delete` is reused, so `ORDER_DELETE` fires normally.

### POST /restplus/v1/orders/{id}/validate

Validates a draft order through core `Commande::valid`, which renumbers a
provisional ref and fires `ORDER_VALIDATE`. Returns the full serialized
resource. Validating an already validated order answers the current
resource, so the call is safe to retry.

### POST /restplus/v1/orders/{id}/close

Closes a validated order through core `Commande::cloture`, which fires
`ORDER_CLOSE`. Returns the full serialized resource. Closing an already
closed order answers the current resource, so the call is safe to retry.

## Webhook guide

The module turns Dolibarr triggers into signed, retried webhook deliveries.

### Event types

29 trigger-derived event types, plus a `ping` test event sent from the admin page:

| Resource | Event types |
|----------|-------------|
| Invoice | `invoice.created`, `invoice.updated`, `invoice.deleted`, `invoice.validated`, `invoice.unvalidated`, `invoice.cancelled`, `invoice.paid`, `invoice.unpaid` |
| Thirdparty | `thirdparty.created`, `thirdparty.updated`, `thirdparty.deleted`, `thirdparty.linked`, `thirdparty.unlinked` |
| Contact | `contact.created`, `contact.updated`, `contact.deleted`, `contact.status-changed` |
| Recurring invoice | `recurringinvoice.created`, `recurringinvoice.updated`, `recurringinvoice.deleted` |
| Order | `order.created`, `order.updated`, `order.deleted`, `order.validated`, `order.unvalidated`, `order.reopened`, `order.closed`, `order.cancelled`, `order.billed` |
| Test | `ping` (admin "send test ping" button, not trigger-derived) |

### Envelope

Stripe-style envelope, stored once per occurrence and delivered as-is:

```json
{
  "id": "evt_9f2c7a41-b6d8-4c3e-8a1f-5d2e7c9a0b41",
  "type": "invoice.created",
  "created": "2026-12-20T14:03:22+00:00",
  "data": { "object": { "...": "same whitelist serializer as the REST responses" } }
}
```

`data.object` uses the same explicit-whitelist serializer as the REST responses, so a
consumer reuses one decoder. Internal Dolibarr properties never leak. Deleted events
shrink to identity fields (`id`, `ref`, `type`).

### Delivery model — at-least-once

Delivery is **at-least-once**: the same event can be delivered more than once (retries,
manual replay from the delivery log). **Ordering is not guaranteed.** Receivers must
deduplicate on the event `id` (also carried in the `X-Restplus-Event-Id` header),
which stays stable across retries.

Failed deliveries retry on a backoff schedule, default `+5m / +30m / +2h / +8h / +24h`
(constant `RESTPLUS_RETRY_SCHEDULE`, default `300,1800,7200,28800,86400`), delivered by
a cron running every 5 minutes by default (`RESTPLUS_CRON_FREQUENCY`). Each attempt's
outcome is logged on the delivery row and visible in the admin delivery log, which also
offers a manual **replay** button.

### Signature headers

Every delivery carries:

- `X-Restplus-Signature: t=<unix timestamp>,v1=<64 hex chars>` — HMAC-SHA256 of
  `"<timestamp>.<raw body>"` with the target's secret.
- `X-Restplus-Event-Id: <event id>` — stable across retries, use it to deduplicate.
- `Content-Type: application/json`.

Each target gets its own auto-generated secret at creation (masked in the list, rotatable).
Receivers should reject timestamps older than a tolerance window (default 300 seconds,
constant `RESTPLUS_SIGNATURE_TOLERANCE`) to block replayed captures.

### Verifying signatures

PHP example — compute the expected signature over the **raw** request body and compare
in constant time:

```php
<?php
$secret = 'the-target-secret-from-the-admin-page';
$header = $_SERVER['HTTP_X_RESTPLUS_SIGNATURE'] ?? '';

if (!preg_match('/t=(\d+),v1=([0-9a-f]{64})/', $header, $m)) {
    http_response_code(400);
    exit('Missing or malformed X-Restplus-Signature');
}

$timestamp = (int) $m[1];
$signature = $m[2];

// Reject captured requests older than the tolerance window (default 300 s).
if (abs(time() - $timestamp) > 300) {
    http_response_code(400);
    exit('Stale timestamp');
}

$payload = file_get_contents('php://input'); // the raw body, never a re-serialized copy
$expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

if (!hash_equals($expected, $signature)) {
    http_response_code(400);
    exit('Invalid signature');
}

$event = json_decode($payload, true);
// Deduplicate on $event['id'] (or the X-Restplus-Event-Id header): delivery is at-least-once.
```

### Admin pages

One setup page (**Home → Modules/Applications → Restplus → setup**), admin-only, three
sections:

1. **Targets** — CRUD (label, URL, active), secret lifecycle (auto-generated on create,
   masked in list, rotate button), event-type checkboxes grouped by resource, and a
   **Send test ping** button that delivers a signed `ping` event at once through the
   delivery worker with the result shown inline.
2. **Deliveries** — log list (event type, target, status, attempts, last HTTP code,
   created) with filters, detail view with full attempt history, and a **replay** button.
3. **Settings** — cron frequency, retry backoff schedule, timeout, idempotency TTL and
   signature tolerance, stored as Dolibarr constants with code defaults:

| Constant | Default | Meaning |
|----------|---------|---------|
| `RESTPLUS_CRON_FREQUENCY` | `5` | Delivery cron period, minutes |
| `RESTPLUS_RETRY_SCHEDULE` | `300,1800,7200,28800,86400` | Backoff delays in seconds between attempts |
| `RESTPLUS_TIMEOUT` | `10` | HTTP timeout per delivery attempt, seconds |
| `RESTPLUS_IDEMPOTENCY_TTL` | `86400` | Idempotency key lifetime, seconds |
| `RESTPLUS_SIGNATURE_TOLERANCE` | `300` | Accepted signature timestamp skew, seconds |

## Idempotency guide

All bridge POST endpoints accept an `Idempotency-Key` header, so network retries never
create duplicates.

- **Scope:** per (API user + endpoint route + key). The same key can be reused on different
  endpoints or by different API users without collision.
- **Same key + same payload:** the stored response is replayed with header
  `X-Restplus-Idempotent-Replay: true`. Safe to retry blindly.
- **Same key + different payload:** 422 — the key was already used for another request.
  This detects the bug instead of corrupting state.
- **Concurrent same key:** 409 — the first request is still in flight. Retry shortly.
- **TTL:** 24 h by default (`RESTPLUS_IDEMPOTENCY_TTL`). Expired rows are purged by cron.

The database decides: a unique index on `(user, endpoint, key_hash)` in
`llx_restplus_idempotencykey` enforces the semantics, so they hold across PHP processes.

```bash
# First attempt creates the invoice (201).
# A retry with the same key and body replays the stored 201 with
# X-Restplus-Idempotent-Replay: true — no duplicate invoice.
curl -X POST https://example.com/api/index.php/restplus/v1/invoices \
  -H "DOLAPIKEY: mykey" -H "Content-Type: application/json" \
  -H "Idempotency-Key: order-4242" \
  -d '{"socid": 7, "lines": [{"desc": "Consulting", "subprice": 1999, "qty": 2, "tva_tx": 20}]}'
```

## Rate limiting

Write endpoints (POST, PUT, DELETE) are rate limited per API key with a token bucket.
Read endpoints (GET) are not limited.

- **Limit:** 100 requests per minute by default (`RESTPLUS_RATELIMIT_PER_MINUTE`, tunable
  on the admin setup page). Tokens accrue continuously, so a burst never waits for a
  window boundary.
- **Exceeded:** 429 with a `Retry-After` header telling when one full token is available
  again.
- **Headers:** every write response carries `X-RateLimit-Limit` and
  `X-RateLimit-Remaining`.
- **Storage:** the bucket state lives in `llx_restplus_ratelimit`, keyed by the SHA-256
  hash of the API key. Only the hash is stored, never the raw key.

```bash
# A write beyond the limit answers 429 with the retry delay.
curl -i -X POST https://example.com/api/index.php/restplus/v1/invoices \
  -H "DOLAPIKEY: mykey" -H "Content-Type: application/json" \
  -d '{"socid": 7, "lines": [{"desc": "Consulting", "subprice": 1999, "qty": 1, "tva_tx": 20}]}'
# HTTP/1.1 429 Too Many Requests
# Retry-After: 1
# X-RateLimit-Limit: 100
# X-RateLimit-Remaining: 0
```

## Error reference

Errors throw `RestException` like core endpoints and inherit Restler's standard error
serialization — no custom envelope.

| Status | Meaning |
|--------|---------|
| 400 | Validation failed (detail `errors` array collects every invalid field), unknown field, bad `status`/`sortfield`/`sortorder`/`include` value, bad `modulepart`/`original_file` |
| 401 | Authentication required |
| 403 | Rights missing, or access denied on the object (core permission model reused) |
| 404 | Invoice / thirdparty / recurring invoice / file not found |
| 409 | Idempotency key already being processed (concurrent same key) |
| 422 | Idempotency key reused with a different payload |
| 429 | Rate limit exceeded on a write endpoint (`Retry-After` header tells when to retry) |
| 500 | Creation failed (core error detail carried) |
| 503 | Database error when retrieving a list |

A zero-match **list** answers 200 with an empty `data` array; a zero-match **single read**
answers 404.

## Docs

- [`openapi.yaml`](openapi.yaml) / [`openapi.json`](openapi.json) — OpenAPI 3.1 specification,
  generated from the `@OA` docblock annotations by `composer openapi`. The generator pins
  swagger-php 4 and its token analyser because the API class extends `DolibarrApi`, which only
  exists inside a Dolibarr install; the token analyser reads the docblocks without loading the
  class. Regenerate after touching the annotations — CI fails when the committed spec drifts.
- [`AGENTS.md`](AGENTS.md) — development conventions and invariants
- [`docs/SPEC.md`](docs/SPEC.md) — the approved spec
- [`docs/adr/`](docs/adr/) — settled decisions
- [`docs/upstream-issues.md`](docs/upstream-issues.md) — upstream Dolibarr issues filed by this project
- [`CHANGELOG.md`](CHANGELOG.md) — release notes
- [`CONTRIBUTING.md`](CONTRIBUTING.md) — how to contribute

## Issues

Implementation plan lives as [GitHub issues](https://github.com/kevinb6e/dolibarr-rest-plus/issues),
numbered #1–#13 in dependency order.

## License

GPL-3.0 — see [LICENSE](LICENSE).
