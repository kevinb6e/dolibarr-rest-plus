# ADR 0010: Payments embed requires facture->lire only

## Status

Accepted

## Context

Issue #42: `GET /invoices/{id}?include=payments` embeds the payment list of
an invoice. The ticket asked for the rights decision to be written down:
payment data embedded for any caller with `facture->lire`, with no
paiement-side right check.

## Decision

The embed requires `facture->lire` only, exactly like the module's existing
`GET /payments` list and read endpoints, which also check `facture->lire`
and no paiement-side right. A caller allowed to read the invoice is allowed
to see its payments; the payment list is part of the invoice financial
state the read already exposes through `totalpaid`.

## Consequences

- No new right check on the embed path; behavior matches `GET /payments`.
- A Dolibarr setup that restricts payments through a paiement-specific
  right would see them through the embed anyway; that setup does not
  exist in core (payments reuse the facture rights).
