# Changelog

All notable changes to dolibarr-rest-plus are documented here.
Format imitates the Prometheus changelog: one line per entry,
`- [TAG] Component: sentence. #PR` under a `## <version> / <date>` heading.
TAG: `NEW`, `FIX`, `CHANGE`, `PERF`, `SEC`, `DEPRECATE`, `REMOVE`.

## Unreleased

- [NEW] API: thirdparty responses expose the mirrorable billing fields accepted on write (tva_intra, address, zip, town, country_id, country_code, ref_ext, client, code_client, phone, email, creation timestamp as date_creation) and both vocabulary twins like core (nom/name, country_id/country_code); input accepts the core-compatible alias `name` for `nom` and resolves `country_code` to `country_id` (400 on unknown code); POST and PUT echo the complete stored record. #44
- [NEW] API: DELETE /invoices/{id} deletes a draft invoice through the core Facture object (facture->supprimer right, two-layer access check, write rate limiting); validated, paid or cancelled invoices answer 409, absent ids and credit notes answer 404, and a repeated delete after success answers 404. #45
- [NEW] API: contact endpoints (list with paging and exact-match ref_ext, email and thirdparty_id filters, single read, create with Idempotency-Key, update, delete). Rights are the core contact permissions (societe->contact->lire/creer/supprimer); external users are restricted to their own thirdparty, private contacts stay visible to their creator, and any supplied socid is validated against the caller's visible thirdparties. Contact serializer and input gain ref_ext. #46
- [NEW] API: invoice and credit note lists accept an exact-match `ref_ext` filter (trimmed, AND-combined with `status`, `thirdparty_id` and `source_invoice_id`; zero match answers 200 with an empty data array, array input rejected with 400), reusing the thirdparty ref_ext rule. #47
- [NEW] API: GET /documents/download accepts object_id as a read-only alternative to original_file for the ref-directory moduleparts, using the same ref resolution as POST /documents/build; it never generates or modifies a file (missing document answers 404, invalid id 400) and enforces the same read rights, entity scoping and external-user rules as the original_file path. #48
- [NEW] API: invoice responses carry last_main_doc, the persisted column Facture::fetch loads with the relative path of the last main generated document (empty when none was ever generated), so document mirroring reads what exists without calling the build endpoint. #48
- [NEW] API: payment responses (list, read, create, register-payment, invoice include=payments embed) and payment.* webhook payloads carry `allocations`, the per-invoice shares of a payment read from llx_paiement_facture as `{invoice_id, amount}` with amount in integer minor units, so split payments are reconcilable per invoice; the payment total is unchanged. #49
- [NEW] API: POST /accounting/journal-entries creates a balanced manual piece (journal entry) in one transaction — any line failure rolls the whole piece back, where the core UI commits line by line. Invariants mirror the core bookkeeping card: balanced piece, one-sided lines, active accounts and journal in the entity, doc_date on an open fiscal period (ACCOUNTANCY_FISCAL_PERIOD_MODE honored), fresh piece_num (reused numbers refused); the core BOOKKEEPING_CREATE trigger fires per line; accounting->mouvements->creer required, external users refused; Idempotency-Key and rate limiting included (ADR 0013). #37
- [CHANGE] API: **BREAKING** — payment `multicurrency_amount` is now a major-unit decimal string with up to 8 fractional digits instead of integer minor units, keeping the `double(24,8)` column precision (KWD 3, CLF 4, BTC 8 minor digits). Consumers parsing payments must switch from integer minor units to parsing the decimal string (major units); null stays null. Ships in 2.0.0, migration path in ADR 0012. #43

- [NEW] API: thirdparty list filters ref_ext, email and vat (exact after trim, AND-combined with status; email case-insensitive on the default MySQL collations, case-sensitive on PostgreSQL). #39
- [NEW] API: dedicated credit notes endpoints (create with nested lines and validated source invoice, list, read, validate, delete draft). External users refused; POST /invoices rejects type=2 and fk_facture_source; invoice single-read gains include=creditnotes. #40
- [NEW] Webhooks: creditnote.* event types (9), derived from the BILL_* triggers by relabeling type=2 invoices, so credit note writes never publish mislabeled invoice.* events. #40
- [NEW] API: POST /documents/build generates on demand through the core business objects (never the core API class) and streams raw bytes; original_file and object_id input variants, write right like core builddoc (ADR 0011). #41
- [NEW] API: invoice single-read supports include=payments embed (facture->lire, same right as GET /payments, ADR 0010). #42
- [SEC] API: credit note creation validates fk_facture_source (existence, same entity, same thirdparty, not a credit note, caller access); core inserts the reference raw and consumes deposit credits at validation with no entity filter. #40
- [FIX] API: restore the OpenAPI documentation of GET /invoices, POST /invoices and GET /thirdparties/{id} that the #39-#42 draft had rewritten (pinned by OpenApiSpecTest). #39 #40 #42
- [FIX] API: invoice payments embed no longer leaks the SQL error in the 503 message; the payments embed block exists only in the invoice serializer. #42
- [CHANGE] API: **BREAKING** — payment `multicurrency_amount` is now a major-unit decimal string with up to 8 fractional digits instead of integer minor units, keeping the `double(24,8)` column precision (KWD 3, CLF 4, BTC 8 minor digits). Consumers parsing payments must switch from integer minor units to parsing the decimal string (major units); null stays null. Ships in 2.0.0, migration path in ADR 0012. #43

- [REMOVE] SQL: drop `sql/dolibarr_allversions.sql`, the duplicated schema mirror. The per-table `llx_*.sql` + `.key.sql` files are the single source of truth (loaded at activation); core `upgrade.php` re-ran the mirror's non-idempotent CREATE TABLEs once per core migration file, and `SchemaSqlTest` drift checks enforced keeping two copies aligned. Future schema changes on existing installs go through version-gated ALTERs in the descriptor `init()`.

- [FIX] Accounting: journal-entry multicurrency_amount serializes as a decimal string with up to 8 fractional digits, day filters keep the input calendar day, doc_date and balance period dates emit Y-m-d, and the piece filter uses prefix matching instead of a full-scan leading wildcard. #38
- [PERF] Accounting: trial balance reads one ledger scan and computes count, period totals and paging from the grouped rows instead of scanning three times. #38
- [SEC] API: query parameters read through the single-value guard reject array input (?name[]=x) with 400, checked on the raw request before GETPOST sanitization (most GETPOST filters cast arrays to the string "Array", so checking the sanitized result cannot work). Previously sortfield/sortorder arrays reached string-typed helpers as a 500 TypeError; other filters silently became "Array". GETPOSTINT parameters still coerce arrays to 0. #38
- [NEW] Tests: rights guard unit tests for external users and missing accounting read right, plus hurl pins for 401/403 accounting access and array query parameters. #38
- [CHANGE] API: payment multicurrency_amount stays integer minor units — the decimal-string precision fix is applied to the new accounting journal endpoints only; changing the existing payments shape is deferred to a versioned change (breaking for existing consumers). #38
- [NEW] API: read-only accounting endpoints for journal entries (filters, paging, single read), chart of accounts, per-account balance and trial balance; amounts are integer minor units, dates ISO 8601 UTC, core `accounting->mouvements->lire` right enforced and external users refused. #34 #35
- [NEW] Webhooks: `bankline.updated` and `bankline.deleted` events from `BANKACCOUNTLINE_MODIFY` and `BANKACCOUNTLINE_DELETE` with whitelist bank line serializer. Core has no insert trigger and shares MODIFY with reconciliation, so no `bankline.created` or `bankline.reconciled` events exist. #36
- [SEC] API: accounting endpoints (journal entries, accounts, balances, trial balance) scope on `entity = current`, not `entity IN (0, current)`; core never shares accountancy data across entities and the wider clause leaked entity-0 ledger rows and balance sums in multicompany. #34 #35
- [FIX] API: accounting endpoints reject array query parameters with 400 instead of a 500 TypeError, and the accounts `active` filter rejects values other than 0/1. #34 #35
- [FIX] Webhooks: bank line payload whitelist trimmed to the properties core `AccountLine::fetch()` actually loads; removed keys emitted silent nulls. #36
- [NEW] API: simple business expenses CRUD with module-owned storage, categories listing, receipt upload and raw download, idempotency, rate limiting, and businessexpense.* webhook events; amounts stored as integer minor units and module-declared restplus rights. #33
- [SEC] API: tax rate single-read, update and delete now filter on entity IN (0, current), because fetchTaxRateRow had no entity clause and allowed cross-entity read and admin cross-entity modify on llx_c_tva. #32
- [NEW] API: proposals CRUD with nested lines, validate, close, convert-to-invoice and send actions, plus proposal.* webhook events. #26
- [NEW] API: payments CRUD with invoice linking and receipt send, plus payment.* webhook events. #27
- [NEW] API: products CRUD with category and stock embeds, plus product.* webhook events. #28
- [NEW] API: thirdparties create, update, delete with usage guard and stats endpoint. #29
- [NEW] API: invoice clone, validate, send, status, convert-to-estimate and register-payment actions, plus invoice.sent event. #30
- [NEW] API: expenses CRUD with nested lines, validate, approve, pay actions and receipt upload/download, plus expense.* webhook events. #31
- [NEW] API: tax-rates CRUD with in-use delete guard. #32
- [FIX] Module descriptor: override getDescLong() to return plain text instead of parent method that wraps README markdown in nested <div class="moduledesclong"> tags, which modulehelp.php double-wraps and some renderers display as escaped HTML with literal \n. #27
- [NEW] Docs: interactive Swagger UI page at /custom/restplus/api-doc.php, accessible to any logged-in user, serving the OpenAPI spec with the server URL rewritten to the current instance and DOLAPIKEY pre-fill from browser localStorage for "Try it out". Linked from the admin setup page and the Tools menu. #26
- [FIX] Webhooks: payload encoding throws on unencodable input instead of storing false, a failed enqueue deletes the rows it already inserted because the trigger swallows the error and the business transaction commits, and the envelope created field is epoch seconds like Stripe instead of an ISO string. #23
- [FIX] Webhooks: the delivery cron claims each row with an atomic status compare-and-swap, reclaims claims left stale by a dead worker, signs every attempt with a fresh timestamp, caps the connect timeout at 5s with the configured timeout on the response only, passes the timeout arguments only on Dolibarr 22+, fails the pending rows of deactivated targets, follows no redirect, returns -1 when an outcome update fails, and throws the database error when a delivery read fails instead of reporting a missing row. #23
- [NEW] Webhooks: daily purge cron deleting events older than 30 days, idempotency keys past the configured TTL and rate limit buckets idle for 30 days. #23
- [FIX] Admin: deleting a target deletes its delivery rows in the same transaction instead of leaving orphans no cron would ever read. #23
- [FIX] SQL: idempotency endpoint column capped at 64 characters, because the unique index on (entity, user_id, endpoint, key_hash) needed 776 bytes and InnoDB configurations without large prefix support reject keys over 767 bytes. #25
- [FIX] SQL: rate limit buckets carry an entity column and every bucket query scopes on it, because two entities sharing one API key shared one bucket. #25
- [FIX] Admin: delivery replay guards on EXISTS instead of an UPDATE with INNER JOIN that PostgreSQL rejects, and the delivery log lists deliveries whose event row was purged instead of hiding them. #25
- [CHANGE] SQL: dolibarr_allversions.sql mirrors the individual llx_*.sql files exactly, IF NOT EXISTS dropped and index definitions aligned, so fresh installs and upgraded installs cannot drift apart. #25
- [FIX] API: money serialization rounds the decimal string instead of round(value * 100), which dropped half cents once the product exceeded the float precision. #24
- [FIX] API: date input reads 8-digit strings as Ymd dates instead of 1970 epochs, rejects fractional float epochs and lenient naive shapes, and the serializer skips private properties, keeps empty strings on string fields, covers every field the invoice input accepts, and drops note_private from the order output. #24
- [FIX] API: string input requires a real string, integer input rejects values beyond the int range, lines:null is validated, recurring frequency requires a unit on update too, note_private leaves the recurring input, paging beyond the last page answers 400, and single-value status filters use = instead of IN (). #24
- [SEC] Admin: output escaped on every admin page, CSRF token check enforced on POST, target deletes and secret rotations verify the affected rows and the target entity first, delivery log paginated, because unescaped messages and unscoped deletes turned a compromised admin session into stored XSS and cross-entity data loss. #21
- [SEC] API: API key and idempotency key hashes are HMACed with a per-install pepper file under DOL_DATA_ROOT, because a plain SHA-256 of the key is crackable from a database leak. #22
- [FIX] API: idempotency store and release compare the request hash, the claim retries once when the winner row is invisible, request hashing canonicalizes key order and rejects unencodable payloads, the rate limit refill never moves backwards and a limit below 1 degrades to 1, retry schedule delays clamp at 30 days, the cron frequency update requires exactly one matched row, and the compat helper refuses every column below Dolibarr 20.0. #22
- [SEC] API: rate limit bucket identity derives from the authenticated user id, because a key read from the request body could differ from the one that authenticated and buy a fresh bucket. #20
- [SEC] API: recurring invoice header strings pass through the core _checkValForAPI sanitization on create and update, because raw HTML in a title or note stored unescaped and executed on every render. #20
- [SEC] API: order update answers 409 on non-draft orders and order close answers 409 on draft or cancelled orders, because the core calls matched no row yet still fired their triggers. #20
- [FIX] API: order validate maps the core NotEnoughPermissions error to 403 instead of 400. #20
- [FIX] API: list count queries and embed fetches throw 503 on SQL failure instead of answering with wrong totals or silently missing embeds, idempotency store failures are logged, an abandoned claim is reaped after 5 minutes, and raw download no longer closes the shared DB connection before exit. #20
- [NEW] API: per API key token bucket rate limiting on write endpoints (POST, PUT, DELETE), 100 requests per minute by default and tunable on the admin setup page, 429 with Retry-After plus X-RateLimit-Limit and X-RateLimit-Remaining headers, bucket state in llx_restplus_ratelimit keyed by the API key hash. #19
- [NEW] Docs: OpenAPI 3.1 specification (openapi.json + openapi.yaml) generated from @OA annotations on every endpoint by `composer openapi`, with a CI step that fails when the committed spec drifts from the code. #18
- [FIX] API: recurring invoice create and update skip the llx_facture_rec columns the running schema lacks, because rule_for_lines_dates and fk_societe_rib only exist from Dolibarr 22.0 and 21.0 and the insert failed with a 500 on 20.0. #16
- [NEW] Tests: hurl pins for the recurring invoice lifecycle (201 create with lines, read back, update, delete) run on the 20.0 and 24.0 docker matrix. #16

- [NEW] API: order endpoints GET/POST/PUT/DELETE /restplus/v1/orders plus validate and close actions, create-with-lines atomic, strict collected validation, Idempotency-Key on POST. #17
- [NEW] Webhooks: ORDER_CREATE/MODIFY/DELETE/VALIDATE/UNVALIDATE/REOPEN/CLOSE/CANCEL/CLASSIFY_BILLED map to order.* events, serialized through the shared whitelist serializer. #17
- [FIX] Admin: event type grouping by resource is derived from the map itself, because the hardcoded group list silently dropped every type of a newly mapped resource. #17

- [NEW] Tests: docker integration harness in test/docker/ spinning up real Dolibarr instances from the official image, with a setup script for module activation and fixtures, and a runner for the hurl suite. #12
- [NEW] CI: integration workflow running the hurl suite on a Dolibarr docker matrix (20.0.4 and 24.0.4), plus a PHPUnit job on PHP 8.1/8.2/8.3 in the lint workflow. #12
- [NEW] Tests: hurl pins verified against live instances — 201 create with lines and integer minor units, atomicity on a rejected line, idempotency replay and 422, raw download 200 with headers, read 200 shapes with paging URLs, 401 and 403. #12
- [FIX] API: routed method @param tags now use plain types, because Restler 3.1 crashes on union and generic docblock syntax before the method runs. #12
- [FIX] API: download endpoint requires security.lib.php itself and runs the object access check through a compat helper, because the core function does not exist on Dolibarr 20.0. #12
- [FIX] Descriptor: module data directories are created under DOL_DATA_ROOT, the conf property previously read does not exist in core. #12

## 1.0.0 / 2026-12-20

- [NEW] Project: initial plan — spec, 13 implementation issues, AGENTS.md. #1
- [NEW] Skeleton: module descriptor (ID 145330), LICENSE, CHANGELOG, CONTRIBUTING, CI lint, ADRs. #1
- [NEW] API foundation: Restplus API class shell, shared whitelist serializer, date normalizer, PHPUnit tests. #4
- [NEW] API: raw document download endpoint GET /restplus/v1/documents/download, core access checks, no base64. #6
- [NEW] API: POST /restplus/v1/invoices creates invoice with lines atomically, strict collected validation, 201 full resource. #5
- [FIX] Serializer: invoice whitelist targets total_tva, the real Facture property, so the VAT total is no longer dropped. #5
- [NEW] Webhooks: 4 queue tables (target, target_event, event, delivery), trigger interface for 17 event types, enqueue helper with Stripe style envelope. #8
- [NEW] API: Idempotency-Key on POST /restplus/v1/invoices — unique index claims, replay with stored response, 422 on payload mismatch, 409 on concurrent, 24h TTL. #7
- [NEW] Webhooks: delivery worker cron every 5 min, HMAC-SHA256 signature header, backoff retry up to 10 attempts, attempt outcome logged on the delivery row. #10
- [NEW] API: read endpoints GET /restplus/v1/invoices, /invoices/{id}, /thirdparties, /thirdparties/{id} with include embeds, meta.paging navigation URLs, whitelisted sorting and status filtering. #15
- [NEW] Serializer: serializeInvoiceList, serializeThirdpartyList, embedded thirdparty on invoice and contacts on thirdparty. #15
- [NEW] Admin: settings section on the setup page storing cron frequency, retry backoff, timeout, idempotency TTL and signature tolerance as Dolibarr constants with code defaults. #11
- [NEW] Admin: send test ping button on the targets page, signed ping event delivered at once through the delivery worker with the result shown inline. #11
- [FIX] Webhooks: default retry backoff aligned on the spec schedule +5m/+30m/+2h/+8h/+24h, max attempts now derived from the configured schedule. #11
- [NEW] API: recurring invoice endpoints GET/POST/PUT/DELETE /restplus/v1/recurring-invoices with lines, strict collected validation, atomic create from scratch without burning an invoice number, and Idempotency-Key on POST. #14
- [NEW] Webhooks: BILLREC_CREATE/MODIFY/DELETE map to recurringinvoice.created/updated/deleted, serialized through the shared whitelist serializer. #14
- [NEW] Docs: README complete — 9-gap pitch, install, quickstart, full endpoint reference, webhook guide with PHP signature verification example, idempotency guide, error reference, compatibility matrix. #13
- [NEW] Docs: 5 remaining upstream issues filed on Dolibarr/dolibarr (#44637 to #44641), tracker in docs/upstream-issues.md updated. #13
- [NEW] Docs: ADR 0007 records the Dolistore submission deferral — v1.0.0 ships GitHub-first. #13
- [FIX] Spec: idempotency table name corrected to llx_restplus_idempotencykey, matching the SQL files, in docs/SPEC.md and ADR 0004. #13
