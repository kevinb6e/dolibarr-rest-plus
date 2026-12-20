# ADR 0002: Naming chain — `dolibridge`

## Status

Accepted

## Context

Dolibarr derives the module's URL root, directory name, descriptor class, and API class
from a single word. The chain is: directory `custom/<word>/` → descriptor
`mod<Word>.class.php` → API file `class/api_<word>.class.php` → class `<Word>` → URL root `/<word>`.

Name collisions are real: core ships `ai/tools/api_bridge.class.php` (MCP tool) and an
external `aibridge` module exists.

## Decision

Technical root word: **`dolibridge`**.

- Directory: `htdocs/custom/dolibridge/`
- Descriptor: `modDolibridge.class.php`
- API class file: `api_dolibridge.class.php`
- API class: `Dolibridge`
- URL root: `/dolibridge/v1/`
- Signature header: `X-Dolibridge-Signature`
- Tables: `llx_dolibridge_*`

Repo/brand name stays `dolibarr-api-bridge` (GitHub repo name).

## Consequences

- No collision with `aibridge` or core's `api_bridge`.
- `/v1/` prefix allows a future v2 to change contracts without breaking existing consumers.
- Words ending in `api` are avoided (mangled by the dispatcher).

## Alternatives considered

- **`apibridge`**: rejected — one letter from `aibridge`, confusable in a directory listing.
- **`restbridge`**: viable but less memorable; `dolibridge` ties to the Dolibarr ecosystem.
