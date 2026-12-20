# ADR 0003: Webhook envelope — Stripe-style event with HMAC-SHA256

## Status

Accepted

## Context

Core modWebhook sends `json_encode($object)` — a raw PHP object dump with no signature,
no retry, and internal properties leaking. Modern API consumers expect signed, structured
event notifications (Stripe, GitHub, Shopify patterns).

## Decision

**Envelope**: `{id, type, created, data: {object}}` — Stripe-style.

- `id`: unique per event occurrence, stable across retries (receivers dedup on it).
- `type`: dot-notation mapped from trigger codes (`BILL_CREATE` → `invoice.created`).
- `created`: epoch seconds (Unix timestamp), like Stripe.
- `data.object`: clean resource from the shared whitelist serializer (same shape as REST responses).

**Signature**: `X-Restplus-Signature: t=<unix_ts>,v1=<hex>` where
`v1 = HMAC-SHA256(secret, t + "." + raw_body)`. 300s tolerance window for replay protection.

**Secret**: per webhook target, 32 random bytes, shown once at creation, rotatable from admin UI.

**Delivery**: async queue + cron. Triggers INSERT into queue (same DB transaction as the
Dolibarr action). Cron delivers outside any transaction. At-least-once semantics.

**Retry**: +5min, +30min, +2h, +8h, +24h (5 retries, ~24h window), then dead-letter.

## Consequences

- Receivers must implement HMAC verification and dedup on event `id`.
- Ordering not guaranteed — receivers must handle out-of-order delivery.
- Trigger failures never block the underlying Dolibarr action.

## Alternatives considered

- **Raw object dump** (core modWebhook pattern): rejected — leaks internals, no signature,
  breaks on Dolibarr upgrades.
- **Flat clean resource**: rejected — consumers can't route on event type without parsing
  the object.
- **Synchronous in-trigger HTTP**: rejected — holds DB transaction open, risks timeouts,
  double-sends on retried requests.
