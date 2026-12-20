# Changelog

All notable changes to dolibarr-api-bridge are documented here.
Format imitates the Prometheus changelog: one line per entry,
`- [TAG] Component: sentence. #PR` under a `## <version> / <date>` heading.
TAG: `NEW`, `FIX`, `CHANGE`, `PERF`, `SEC`, `DEPRECATE`, `REMOVE`.

## 1.0.0 / 2026-12-20

- [NEW] Project: initial plan — spec, 13 implementation issues, AGENTS.md. #1
- [NEW] Skeleton: module descriptor (ID 145330), LICENSE, CHANGELOG, CONTRIBUTING, CI lint, ADRs. #1
- [NEW] API foundation: Dolibridge API class shell, shared whitelist serializer, date normalizer, PHPUnit tests. #4
- [NEW] API: raw document download endpoint GET /dolibridge/v1/documents/download, core access checks, no base64. #6
- [NEW] API: POST /dolibridge/v1/invoices creates invoice with lines atomically, strict collected validation, 201 full resource. #5
- [FIX] Serializer: invoice whitelist targets total_tva, the real Facture property, so the VAT total is no longer dropped. #5
- [NEW] Webhooks: 4 queue tables (target, target_event, event, delivery), trigger interface for 17 event types, enqueue helper with Stripe style envelope. #8
- [NEW] API: Idempotency-Key on POST /dolibridge/v1/invoices — unique index claims, replay with stored response, 422 on payload mismatch, 409 on concurrent, 24h TTL. #7
- [NEW] Webhooks: delivery worker cron every 5 min, HMAC-SHA256 signature header, backoff retry up to 10 attempts, attempt outcome logged on the delivery row. #10
- [NEW] API: read endpoints GET /dolibridge/v1/invoices, /invoices/{id}, /thirdparties, /thirdparties/{id} with include embeds, meta.paging navigation URLs, whitelisted sorting and status filtering. #15
- [NEW] Serializer: serializeInvoiceList, serializeThirdpartyList, embedded thirdparty on invoice and contacts on thirdparty. #15
- [NEW] Admin: settings section on the setup page storing cron frequency, retry backoff, timeout, idempotency TTL and signature tolerance as Dolibarr constants with code defaults. #11
- [NEW] Admin: send test ping button on the targets page, signed ping event delivered at once through the delivery worker with the result shown inline. #11
- [FIX] Webhooks: default retry backoff aligned on the spec schedule +5m/+30m/+2h/+8h/+24h, max attempts now derived from the configured schedule. #11
- [NEW] API: recurring invoice endpoints GET/POST/PUT/DELETE /dolibridge/v1/recurring-invoices with lines, strict collected validation, atomic create from scratch without burning an invoice number, and Idempotency-Key on POST. #14
- [NEW] Webhooks: BILLREC_CREATE/MODIFY/DELETE map to recurringinvoice.created/updated/deleted, serialized through the shared whitelist serializer. #14
- [NEW] Docs: README complete — 9-gap pitch, install, quickstart, full endpoint reference, webhook guide with PHP signature verification example, idempotency guide, error reference, compatibility matrix. #13
- [NEW] Docs: 5 remaining upstream issues filed on Dolibarr/dolibarr (#44637 to #44641), tracker in docs/upstream-issues.md updated. #13
- [NEW] Docs: ADR 0007 records the Dolistore submission deferral — v1.0.0 ships GitHub-first. #13
- [FIX] Spec: idempotency table name corrected to llx_dolibridge_idempotencykey, matching the SQL files, in docs/SPEC.md and ADR 0004. #13
