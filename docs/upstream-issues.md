# Upstream Issues

This project files issues on `Dolibarr/dolibarr` for core API gaps it cannot fix
additively. This file tracks them.

| # | Gap | Status | Upstream Issue |
|---|-----|--------|----------------|
| 1 | `POST /invoices` ignores nested `lines`, returns only rowid | **Filed** | [Dolibarr/dolibarr#44636](https://github.com/Dolibarr/dolibarr/issues/44636) |
| 2 | Zero-match inconsistency: lookup endpoints 404 vs list endpoints `200 []` | **Filed** | [Dolibarr/dolibarr#44637](https://github.com/Dolibarr/dolibarr/issues/44637) |
| 3 | Date format inconsistency (epoch int vs `Y-m-d H:i:s` string, input parsing differs per endpoint) | **Filed** | [Dolibarr/dolibarr#44638](https://github.com/Dolibarr/dolibarr/issues/44638) |
| 4 | `num_paiement` silently ignored (only `num_payment` bound) | **Filed** | [Dolibarr/dolibarr#44639](https://github.com/Dolibarr/dolibarr/issues/44639) |
| 5 | Document download returns base64 JSON envelope (raw option proposed) | **Filed** | [Dolibarr/dolibarr#44640](https://github.com/Dolibarr/dolibarr/issues/44640) |
| 6 | modWebhook: no HMAC, no retry, raw object dump payload | **Filed** | [Dolibarr/dolibarr#44641](https://github.com/Dolibarr/dolibarr/issues/44641) |
| 7 | Bank lines fire no trigger on insert, `BANKACCOUNTLINE_MODIFY` conflates edits with reconciliation, and core REST `PUT /bankaccounts/{id}/lines/{line_id}` calls `AccountLine::updateLabel()` which fires no trigger, so label edits via the core API emit no webhook | **Documented, not yet filed** | — |

Issues are filed as **issues only** in v1. PRs follow if maintainers are receptive —
the module itself is the prototype. Each issue points at the module repo as a reference
implementation of the proposed behavior.
