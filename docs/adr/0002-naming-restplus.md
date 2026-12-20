# ADR 0002: Naming chain — `restplus`

## Status

Accepted

## Context

Dolibarr derives the module's URL root, directory name, descriptor class, and API class
from a single word. The chain is: directory `custom/<word>/` → descriptor
`mod<Word>.class.php` → API file `class/api_<word>.class.php` → class `<Word>` → URL root `/<word>`.

Name collisions are real: core ships `ai/tools/api_bridge.class.php` (MCP tool) and an
external `aibridge` module exists.

## Decision

Technical root word: **`restplus`**.

- Directory: `htdocs/custom/restplus/`
- Descriptor: `modRestplus.class.php`
- API class file: `api_restplus.class.php`
- API class: `Restplus`
- URL root: `/restplus/v1/`
- Signature header: `X-Restplus-Signature`
- Tables: `llx_restplus_*`

Repo/brand name stays `dolibarr-rest-plus` (GitHub repo name).

## Consequences

- No collision with `aibridge` or core's `api_bridge`.
- `/v1/` prefix allows a future v2 to change contracts without breaking existing consumers.
- Words ending in `api` are avoided (mangled by the dispatcher).

## Alternatives considered

- **`apibridge`**: rejected — one letter from `aibridge`, confusable in a directory listing.
- **`restbridge`**: viable but less memorable; `restplus` ties to the Dolibarr ecosystem.
