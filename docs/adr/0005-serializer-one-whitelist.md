# ADR 0005: Serializer — one whitelist, two surfaces

## Status

Accepted

## Context

Webhook payloads and REST responses must present the same resource shape. If they diverge,
consumers write two parsers and bugs hide in the gap.

## Decision

A single serializer class with an **explicit field whitelist** per resource type
(invoice, thirdparty, contact). The same serializer builds both webhook `data.object`
payloads and REST response bodies.

Internal Dolibarr object properties (`db`, etc.) never leak — the whitelist is the only
source of fields.

Dates: ISO 8601 UTC out, liberal in (epoch, `Y-m-d H:i:s`, ISO 8601 accepted on input).

Money: integer minor units at module boundaries, one conversion at the API edge.

## Consequences

- A field in one surface but not the other is a bug.
- Serializer changes are breaking changes — bump `schema_version` in the envelope.
- Pure logic (whitelist, date normalization) lives in small testable classes with PHPUnit
  unit tests (no DB required).

## Alternatives considered

- **Dump all public properties**: rejected — leaks internal Dolibarr properties, breaks on
  upgrades, no control over the contract.
- **Separate serializers for webhooks and REST**: rejected — two shapes to maintain,
  guaranteed to drift.
