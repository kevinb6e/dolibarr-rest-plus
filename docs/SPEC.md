# dolibarr-rest-plus — Specification

- **Status:** ready-for-agent (design settled via grilling rounds 1–3, 2026-12-20; aligned with root `AGENTS.md` same day)
- **Module:** `dolibarr-rest-plus` (brand) / technical root word `restplus` — module ID **145330**
- **License:** GPL-3.0 (matches Dolibarr)
- **Targets:** Dolibarr **20.0 → 24.0** stable (+ best-effort develop), PHP **8.1+** with `declare(strict_types=1)`, PSR-12, TAB indentation, English comments
- **Nature:** PUBLIC community module, strictly additive
- **Repo layout:** the repo root IS the module directory — deploy = copy the repo into `htdocs/custom/restplus/` on the Dolibarr server. Engineering conventions live in root `AGENTS.md`.

---

## Problem Statement

Dolibarr's REST API has gaps and inconsistencies that make integration painful for every consumer, verified against current core (develop, post-24.0.4, Dec 2026):

1. **No proper webhooks.** Core `modWebhook` sends raw `json_encode($object)` dumps via `getURLContent()` — no HMAC signature, no retry logic, no clean payload format.
2. **`POST /invoices` silently drops nested `lines`** (the lines-handling code is commented out in the source) — consumers must create the invoice empty, then POST each line individually (N+1 problem), and a failed line leaves a partial invoice behind.
3. **Create returns only the integer rowid** (`return ((int) $this->invoice->id);`) — consumers must do a read-back GET to obtain ref, totals, etc.
4. **Inconsistent zero-match behavior** — third party search returns 404 for zero matches; contact search returns `200 []`.
5. **Fragmented payment recording** — partial payments and full settlement use different endpoints; the field `num_paiement` is silently ignored while `num_payment` works.
6. **No idempotency keys** — retries of POST creates can create duplicates.
7. **Document download returns a base64 JSON envelope** instead of raw bytes with a proper `Content-Type`.
8. **Date format inconsistency** — some endpoints return epoch seconds, others datetime strings.
9. **Credit notes are type-2 invoices** — no dedicated endpoint.

Gaps 4, 5 (the `num_paiement` quirk), and 8 are **core-wide behaviors** that a module cannot fix without forking core endpoints — they are handled via upstream issues (see Implementation Decisions), not in-module.

## Solution

A **strictly additive** public Dolibarr module that ADDS endpoints under its own root `/restplus/v1/...` and new capabilities (signed, retried webhooks; idempotency keys) **without modifying any core behavior**. Uninstalling leaves zero behavioral trace. Consistency (ISO 8601 dates, documented error format, strict validation) is delivered on the module's **own** endpoints; core-wide consistency gaps are addressed by filing upstream issues as this project's community contribution.

**v1 scope:**
- Webhook engine: 17 trigger-derived event types + `ping`, Stripe-style event envelope, HMAC-SHA256 signatures with per-target secrets, asynchronous cron delivery with exponential backoff retry, delivery log + manual replay, admin setup UI.
- `POST /restplus/v1/invoices` — create an invoice **with lines atomically** in one call, strict validation, returns the **full resource** (201).
- `Idempotency-Key` support on all bridge POST endpoints (24h TTL, replay / 422 / 409 semantics).
- `GET /restplus/v1/documents/download` — raw-byte document download, drop-in replacement for core's base64 envelope endpoint.

**v1.1 fast-follow (out of v1):** unified payments endpoint, credit-notes alias endpoint, REST management API for webhook targets.

## User Stories

1. As an API integrator, I want to create an invoice with all its lines in a single POST request, so that I avoid N+1 round trips.
2. As an API integrator, I want the create response to return the full invoice resource (id, ref, totals, lines), so that I don't need a read-back GET.
3. As an API integrator, I want invoice creation to be atomic, so that a rejected line never leaves a partial invoice behind.
4. As an API integrator, I want one validation error response listing every invalid field, so that I can fix my payload in a single iteration.
5. As an API integrator, I want unknown fields rejected with a 400, so that typos are caught instead of silently ignored.
6. As an API integrator, I want to send an `Idempotency-Key` header with creates, so that network retries never create duplicate invoices.
7. As an API integrator, I want a retried request with the same key and payload to return the original response, so that my retry logic stays simple.
8. As an API integrator, I want a 422 when a key is reused with a different payload, so that I detect the bug instead of corrupting state.
9. As an API integrator, I want a 409 when the same key is already in flight, so that concurrent retries don't double-create.
10. As an API integrator, I want to download invoice PDFs as raw bytes with a proper Content-Type, so that I can stream files without base64 decoding.
11. As an API integrator, I want the raw download endpoint to accept the same parameters as core's download endpoint, so that switching is a one-line change.
12. As an API integrator, I want all dates on bridge endpoints in ISO 8601, so that I never guess between epoch and datetime strings.
13. As an API integrator, I want bridge errors in the same format as core API errors, so that my existing error handling keeps working.
14. As an API integrator, I want bridge endpoints to enforce the same core rights as the operations they mirror, so that my permission model is unchanged.
15. As a webhook receiver developer, I want every event signed with HMAC-SHA256 over a timestamp and the raw body, so that I can verify authenticity and reject forgeries.
16. As a webhook receiver developer, I want a documented signature tolerance window, so that captured requests can't be replayed.
17. As a webhook receiver developer, I want a Stripe-style event envelope (id, type, created, data.object), so that I can route on event type without parsing the object.
18. As a webhook receiver developer, I want a stable event id across delivery retries, so that I can dedupe and process events effectively exactly once.
19. As a webhook receiver developer, I want `data.object` in the same shape as the REST API resource, so that I can reuse my existing serializers.
20. As a webhook receiver developer, I want failed deliveries retried with exponential backoff over roughly 24 hours, so that short outages on my side don't lose events.
21. As a webhook receiver developer, I want at-least-once delivery clearly documented, so that I know deduplication on event id is my responsibility.
22. As a Dolibarr admin, I want to manage webhook targets (URL, secret, subscribed event types) from a setup page, so that I never edit the database by hand.
23. As a Dolibarr admin, I want secrets generated by the module, masked in lists, and rotatable, so that credential handling is safe.
24. As a Dolibarr admin, I want a "send test ping" button, so that I can verify connectivity and signature checking end-to-end before going live.
25. As a Dolibarr admin, I want a delivery log with attempt history and a replay button, so that I can diagnose and recover failed deliveries without SQL.
26. As a Dolibarr admin, I want retry, timeout, TTL and tolerance settings exposed with sane defaults, so that I can tune behavior without code changes.
27. As a Dolibarr admin, I want the module to be strictly additive, so that uninstalling it leaves zero behavioral trace on my instance.
28. As a Dolibarr admin, I want support for Dolibarr 20.0 through current stable, so that I can deploy it on my existing instances.
29. As a community member, I want the module's good ideas filed as upstream Dolibarr issues, so that core improves for everyone.
30. As a contributor, I want CI running lint, static analysis and unit tests on PHP 8.1–8.3 plus integration tests on Dolibarr 20.0 and 24.0, so that regressions are caught before release.
31. As a new integrator, I want a README with quickstart curl examples and a PHP signature-verification example, so that I can integrate within minutes.

## Implementation Decisions

### Distribution strategy

- **Strictly additive.** The module only ADDS endpoints under its own root plus new features. No core file is shadowed, no core route is collided, no core behavior changes. Uninstall removes the module's tables (via descriptor) and leaves zero behavioral trace.
- **Module ID 145330** (range 145330–145349 to be reserved on the Dolibarr wiki "List of modules id" page — a manual maintainer step, tracked as a ticket). Range verified as a free hole on 2026-12-20.
- Rationale (agreed): community trust (existing integrations depend on core behavior *including quirks*), fragility of shadowing via `dol_buildpath` custom-first resolution, upstream acceptability.

### Naming and namespace

- Brand/project name: **`dolibarr-rest-plus`** (GitHub repo). Technical root word: **`restplus`**.
- One root word drives the whole Dolibarr discovery chain: module directory `custom/restplus/` (the repo root, copied there at deploy time), descriptor `modRestplus`, API class `Restplus` (in `api_restplus.class.php`, extends `DolibarrApi`), endpoint root `/restplus`, signature header `X-Restplus-Signature`.
- Chosen to avoid collisions verified on 2026-12-20: core `htdocs/ai/tools/api_bridge.class.php` (class `ToolApiBridge`, MCP "API bridge" tooling) and the external module `caos30/dolibarr-aibridge` ("AI-Bridge"). Root words ending in `api` are mangled by the API dispatcher and are avoided.
- All endpoints carry an explicit **`/v1/` prefix** (`/restplus/v1/...`) so a future v2 can change contracts without breaking v1 consumers.

### REST API contracts (v1)

- **Authentication:** identical to core — `DOLAPIKEY` header (or Bearer / `api_key` param); API class annotation `{@requires user,external}` per the modulebuilder template.
- **Shared serializer:** one helper class with an **explicit field whitelist** per resource type produces the clean resource shape used by BOTH REST responses and webhook `data.object` — **one whitelist, two surfaces**; internal Dolibarr properties never leak. Dates: **ISO 8601 UTC out, liberal in** (input accepts epoch, `Y-m-d H:i:s`, or ISO 8601).

**`POST /restplus/v1/invoices`** — create invoice with lines:
- Request: same JSON body as core `POST /invoices` (all header fields, same names) **plus** an optional `lines` array whose items use core `POST /invoices/{id}/lines` field names.
- Strict validation: unknown fields → 400; **all** validation errors (header + every line) collected into a single error response; nothing is created on validation failure.
- Atomicity: invoice + all lines created inside **one DB transaction**; any failure rolls back everything (all-or-nothing).
- Core triggers fire normally (`BILL_CREATE`, …) so webhooks and other modules see the creation.
- Response: **201 Created** + the full cleaned invoice resource (same shape as core `GET /invoices/{id}`, via the shared serializer) including `lines` and totals; all dates ISO 8601 UTC. No `pdf_url` in v1 (PDF may not exist yet; the raw download endpoint covers retrieval).
- Rights: same as core create (`facture->creer` + thirdparty access checks).
- Honors `Idempotency-Key` (below).
- Money per AGENTS.md invariant: integer minor units at module boundaries, one conversion at the API edge; accepted input format documented in the README endpoint reference.

**`GET /restplus/v1/documents/download`** — raw document download:
- Accepts **exactly the same query parameters as core `GET /documents/download`** (`modulepart`, `original_file`, `subdir`, …) — a drop-in replacement (one path segment changes).
- Response: raw bytes with `Content-Type` from `dol_mimetype()`, `Content-Disposition: attachment; filename="…"`, `Content-Length`.
- Same access checks as core; failures returned as standard JSON 4xx errors. No base64 variant.

**Idempotency** (all bridge POST endpoints):
- Header `Idempotency-Key: <client-generated unique string, e.g. UUID>`.
- Scope: per **(API user + endpoint route + key)**. Storage: table `llx_restplus_idempotencykey` (user, endpoint, key hash SHA-256, request hash SHA-256 of raw body, response code + body snapshot, created/expires) with a **unique index on (user, endpoint, key hash)** — the database decides.
- TTL **24h**; expired rows purged by a module cron job.
- Same key + identical request → stored response replayed with header `X-Restplus-Idempotent-Replay: true`.
- Same key + different payload → **422**. Concurrent in-flight same key → **409** (caught by the unique index).

**Errors:** throw `RestException` exactly like core endpoints and inherit Restler's standard error serialization — no custom envelope, so consumers' existing Dolibarr error handling keeps working. Documented statuses: `400` (validation, with collected error list), `404`, `409` (idempotency in-flight), `422` (idempotency key reused with different payload).

### Webhooks

- **Own engine**, built only on stable Dolibarr APIs (trigger system, cron, `$db` abstraction, `getURLContent`). **Not** built on core `modWebhook` (crude, schema varies by version, no signing/retry).
- **Events:** 17 trigger-derived types + `ping` (admin test button only, not trigger-derived). Mapping:

  | Trigger code | Event type | Trigger code | Event type |
  |---|---|---|---|
  | `BILL_CREATE` | `invoice.created` | `COMPANY_CREATE` | `thirdparty.created` |
  | `BILL_MODIFY` | `invoice.updated` | `COMPANY_MODIFY` | `thirdparty.updated` |
  | `BILL_DELETE` | `invoice.deleted` | `COMPANY_DELETE` | `thirdparty.deleted` |
  | `BILL_VALIDATE` | `invoice.validated` | `COMPANY_LINK` | `thirdparty.linked` |
  | `BILL_UNVALIDATE` | `invoice.unvalidated` | `COMPANY_UNLINK` | `thirdparty.unlinked` |
  | `BILL_CANCEL` | `invoice.cancelled` | `CONTACT_CREATE` | `contact.created` |
  | `BILL_PAYED` | `invoice.paid` | `CONTACT_MODIFY` | `contact.updated` |
  | `BILL_UNPAYED` | `invoice.unpaid` | `CONTACT_DELETE` | `contact.deleted` |
  | — | — | `CONTACT_ENABLEDISABLE` | `contact.status-changed` |
  | — | `ping` (test only) | | |

- **Envelope** (JSON POST body): `{"id": "evt_…", "type": "invoice.created", "created": <epoch seconds>, "data": {"object": {…}}}`. `data.object` = clean resource in the same shape as REST responses (invoice **with lines** for `BILL_*`), built by the shared whitelist serializer. No event-specific extras in v1 (additive fields later don't break consumers).
- **Cardinality:** one occurrence → one event row → one delivery per subscribed target, all deliveries sharing the same event `id` (stable across retries → receiver dedupe).
- **Subscriptions:** each target subscribes to a set of event types (normalized table `llx_restplus_target_event`).
- **Signature:** headers `X-Restplus-Signature: t=<unix seconds>,v1=<64 hex>` where `v1 = HMAC-SHA256(per-target secret, t + "." + raw request body)`; plus `X-Restplus-Event-Id` mirroring the envelope id. Documented receiver verification tolerance: **300s** (replay protection). Secret: 32 random bytes per target, generated by the module, stored server-side (plain in DB — Dolibarr convention, DB is trusted), masked in UI lists, rotatable from the admin UI.
- **Delivery model:** the trigger handler **never performs HTTP** (Dolibarr triggers run inside the object's DB transaction; provider I/O never inside a transaction) — it only inserts event + delivery rows in the same transaction (atomic with the object change). A module-declared **cron job** (descriptor `cronjobs`, default every 5 minutes, configurable) performs deliveries outside any transaction.
- **Retry policy:** attempt timeout 10s (configurable); success = any 2xx; on failure retry with backoff **+5min, +30min, +2h, +8h, +24h** (5 retries, ~24h window; configurable constants). Semantics: **at-least-once, ordering not guaranteed** — receivers must dedupe on event `id` (documented prominently in README).
- **Exhaustion:** delivery marked `failed` with full attempt history (HTTP code, error, duration) retained; **manual replay** from the admin UI re-queues the delivery, sending the **stored payload with a fresh signature timestamp**.
- **Schema** — 5 tables, all `llx_restplus_*` prefix, SQL files per modulebuilder convention (`llx_*.sql` + `.key.sql`, loaded at activation by `_load_tables`):
  1. `llx_restplus_target` — rowid, entity, label, url, secret, active, date fields.
  2. `llx_restplus_target_event` — fk_target, event_type; unique (fk_target, event_type).
  3. `llx_restplus_event` — event_id (PK), entity, type, payload (JSON, stored once per occurrence), date_creation.
  4. `llx_restplus_delivery` — fk_event, fk_target, status (pending/sent/failed), attempts, next_attempt_at, last_http_code, last_error, last_attempt_at, date fields; unique (fk_event, fk_target). Serves as both queue and log.
  5. `llx_restplus_idempotencykey` — see Idempotency above.
- **Admin UI:** one setup page, admin-only (`$user->admin`), three sections: (1) **Targets** — CRUD (label, URL, active), secret lifecycle (auto-generated on create, masked in list, rotate button), event-type checkboxes grouped by resource, "send test ping" button; (2) **Deliveries** — log list (event type, target, status, attempts, last HTTP code, created) with filters, detail view with full attempt history, replay button; (3) **Settings** — cron frequency, retry backoff schedule, timeout, idempotency TTL, signature tolerance, stored as Dolibarr constants with code defaults. **No REST config endpoints in v1** (v1.1 candidate: `/restplus/v1/webhooks`).

### Permissions

- Bridge endpoints **reuse core rights** for the operation they mirror (invoice create → `facture->creer` + thirdparty access; document download → core document access checks). No module-specific master right in v1 (least surprise).
- Admin setup page → `$user->admin` only.

### Compatibility policy

- Support **Dolibarr 20.0 → 24.0 stable** + best-effort develop; PHP 8.1+.
- Depend **only on stable APIs**: business classes (`Facture`, `Societe`, `Contact`, `Paiement`), trigger system, cron, `$db` abstraction, `GETPOST`, `getURLContent`, `DolibarrApi` base class + Restler `@url` annotations.
- **Never reference core API classes** (they get renamed — `api_facture` → `api_invoices` precedent) or Restler internals beyond annotations.
- Avoid version-conditional code; if unavoidable, isolate it in **one** documented compat helper class covered by tests.
- Module upgrades via descriptor version bump; schema changes on existing installs run as version-gated ALTERs in the descriptor `init()` (compared against a stored module version constant). The per-table `llx_*.sql` files are the single source of truth for the schema — no duplicated migration mirror file. Every release runs the full CI matrix and updates the README compatibility table.

### Upstream contribution track

Six issues on `Dolibarr/dolibarr`, **issues-only in v1** (PRs later if maintainers are receptive — the module itself is the prototype), tracked in `docs/upstream-issues.md`:
1. `POST /invoices` ignores nested lines and returns only the rowid — **filed early, at spec publication** (justifies the module's existence, invites collaboration).
2. Zero-match inconsistency (third parties 404 vs contacts `200 []`).
3. Date-format inconsistency (epoch vs datetime strings).
4. `num_paiement` silently ignored.
5. Documents download base64 envelope (propose a raw-bytes option).
6. Core `modWebhook`: HMAC signing + retry + clean payloads.

Issues 2–6 filed at v1 release. **Dolistore submission deferred to post-v1** (GitHub-first, community feedback first; the Dolistore packaging-rules wiki page becomes acceptance criteria of a later ticket).

### Repository and documentation

- **Deploy model:** repo root IS the module directory; deploy = copy the repo into `htdocs/custom/restplus/`.
- **Issue tracker:** tickets are staged as local files under `.scratch/api-bridge/issues/` (orchestrator instruction, local tracker format). Root `AGENTS.md` names GitHub (driven with the `gh` CLI) as the tracker — publishing the staged tickets to GitHub issues is a follow-up step, not part of v1 scope.
- `README.md` (pitch: the 9 gaps and which are fixed in-module vs upstream; install; quickstart with curl examples; endpoint reference; webhook guide **including a PHP signature-verification example**; idempotency guide; error reference; compatibility matrix; license), `docs/SPEC.md` (this document), `docs/adr/` (settled decisions, one page each), `docs/upstream-issues.md` (live tracker with links + status), `CHANGELOG.md` (Prometheus format, see conventions below), `LICENSE` (GPL-3.0 text), `CONTRIBUTING.md`.

### Engineering conventions (root AGENTS.md)

- **TDD:** RED then GREEN — no implementation lands without a test that failed first; every acceptance criterion becomes a test.
- **Money:** integer minor units (cents) at rest, never floats for storage or arithmetic; one conversion boundary at the API edge.
- **Provider I/O never inside a DB transaction:** triggers only insert queue rows (same transaction as the Dolibarr action); the cron delivers outside any transaction.
- **Idempotency — the database decides:** unique index on (user, endpoint, key_hash); replay / 422 / 409 semantics as specified above.
- **Comments carry the reason**, not the description: one idea per sentence, 25-word sentence ceiling, 6-sentence block ceiling, no dash punctuation; long rationale belongs in `docs/` or the tracking issue.
- **CHANGELOG** imitates the Prometheus format: `## <version> / <date>` heading, one line per entry `- [TAG] Component: sentence. #PR`, TAGs `NEW`, `FIX`, `CHANGE`, `PERF`, `SEC`, `DEPRECATE`, `REMOVE`.
- **Dolibarr non-negotiables:** `$db` abstraction only (never native PDO/MySQLi, always `$db->prefix()`); `GETPOST()`/`GETPOSTINT()`/`GETPOSTARRAY()` (never `$_GET`/`$_POST`); `getURLContent()` for HTTP (never native curl); Dolibarr wrappers (`dol_now()`, `dol_strlen()`, …); SQL escaping via `$db->escape()` and `((int))` casts; PSR-12, TAB indentation, English comments, `declare(strict_types=1)` in every PHP file; action/view separation; check `$hookmanager->executeHooks()` before adding core-touching logic.
- **Working agreement:** the developer drives tempo and direction; simplest method wins; reuse Dolibarr core before adding; every decision must be defensible to the Dolibarr community.

## Testing Decisions

- **TDD (AGENTS.md):** RED then GREEN for every behavior; each ticket's acceptance criteria are written as tests first.
- **Seams (agreed in grilling round 3):** three layers, highest seam preferred:
  1. **HTTP API level (highest seam):** REST integration tests against a real Dolibarr instance — prior art in core: `test/phpunit/AbstractRestAPITest.php` and `test/hurl/api/` + `run.sh`. Covers: create-with-lines happy path, atomic rollback on a bad line, strict-validation 400 with error list, idempotency replay/422/409, raw download bytes + headers, auth 403.
  2. **Webhook delivery level:** a capture script (PHP built-in server router that records requests and can be programmed to fail the first N attempts) asserting: signature verifies, envelope shape, event id stability across retries, backoff timing, replay behavior.
  3. **Unit level (no DB):** PHPUnit tests for pure logic living in dedicated helper classes — HMAC signature computation, envelope builder, event-type mapping, idempotency hashing, retry-schedule computation, serializer output shape.
- **A good test asserts external behavior only** (HTTP request/response, delivered webhook bytes, DB-visible queue state) — never implementation details.
- **CI (GitHub Actions):** `php -l` lint + phpstan + PHPUnit on PHP **8.1 / 8.2 / 8.3**; integration suite on a **Dolibarr docker matrix — minimum 20.0 (oldest supported) + 24.0 (latest stable)**, 22.0 optional; full matrix on every release.
- **Modules tested:** API class endpoints, trigger interface, delivery worker/cron, signature/payload/idempotency/serializer helpers, admin setup page (smoke).

## Out of Scope

- Any modification, shadowing, or patching of core endpoints or behavior (strictly additive by design).
- In-module fixes for core-wide consistency gaps (zero-match semantics, date formats, `num_paiement`) — handled via upstream issues instead.
- **v1.1 fast-follow (not in v1):** unified payments endpoint, credit-notes alias endpoint, REST management API for webhook targets (`/restplus/v1/webhooks`), bridge GET mirror endpoints, event-specific payload extras, custom static headers on targets, per-target strict ordering.
- Exactly-once delivery (at-least-once + receiver-side dedupe on event id instead).
- Dolistore submission (post-v1 decision).
- Multi-entity behavior beyond standard entity columns/filtering on the module's tables.
- Publishing the staged local tickets to GitHub issues (follow-up step per AGENTS.md tracker note).

## Further Notes

- **Verified facts** (local Dolibarr develop checkout, post-24.0.4, 2026-12-20): `POST /invoices` lines handling is commented out in source and returns `(int) id`; `GET /documents/download` returns the base64 JSON envelope; core `modWebhook` (numero 68305) sends `json_encode($object)` via `getURLContent()` with no HMAC/retry (it does keep a trigger history and strips the `db` property); Restler remains the REST engine (`htdocs/core/rest/` does not exist); API discovery runs through `dolGetApiEndpoints()` and `dol_buildpath()`, which resolves `htdocs/custom/` first — the basis for the additive-only decision.
- **Naming collision research** (2026-12-20): core `ai/tools/api_bridge.class.php` (`ToolApiBridge`, MCP tooling); external `caos30/dolibarr-aibridge`; `restplus` / `restbridge` unused at research time.
- **Manual step:** reserving module ID range 145330–145349 on the Dolibarr wiki requires the maintainer's wiki account — tracked as its own ticket.
- **Security notes:** webhook secrets stored plain in DB (Dolibarr convention, cf. API keys) with admin-only UI visibility; 300s signature tolerance limits replay; target URLs restricted to http/https via `getURLContent`; target management is admin-only, which mitigates SSRF risk — all documented in README.
- **Coordination note for implementers:** the shared whitelist serializer helper lands with the first consumer (REST create response or webhook payloads) and is reused by the second — do not duplicate serializer logic across tickets.
- **Spec alignment 2026-12-20:** root `AGENTS.md` added by the maintainer after the grilling rounds; this spec was updated to match it (deploy model, whitelist serializer, liberal date input, money invariant, TDD, comment and CHANGELOG conventions, `docs/adr/`, tracker staging note). Per AGENTS.md, a spec change is a diff reviewed like code — this alignment is submitted for maintainer review.
