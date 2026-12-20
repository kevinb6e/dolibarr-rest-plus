# Upstream Issues

This project files issues on `Dolibarr/dolibarr` for core API gaps it cannot fix
additively. This file tracks them.

| # | Gap | Status | Upstream Issue |
|---|-----|--------|----------------|
| 1 | `POST /invoices` ignores nested `lines`, returns only rowid | **Filed** | [Dolibarr/dolibarr#44636](https://github.com/Dolibarr/dolibarr/issues/44636) |
| 2 | Zero-match search: 404 for thirdparties vs `200 []` for contacts | Planned (ticket #13) | — |
| 3 | Date format inconsistency (epoch vs string vs ISO 8601) | Planned (ticket #13) | — |
| 4 | `num_paiement` silently ignored (only `num_payment` works) | Planned (ticket #13) | — |
| 5 | Document download returns base64 JSON envelope | Planned (ticket #13) | — |
| 6 | modWebhook: no HMAC, no retry, raw object dump payload | Planned (ticket #13) | — |

Issues are filed as **issues only** in v1. PRs follow if maintainers are receptive —
the module itself is the prototype.
