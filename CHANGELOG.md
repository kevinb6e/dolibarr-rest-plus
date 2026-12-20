# Changelog

All notable changes to dolibarr-api-bridge are documented here.
Format imitates the Prometheus changelog: one line per entry,
`- [TAG] Component: sentence. #PR` under a `## <version> / <date>` heading.
TAG: `NEW`, `FIX`, `CHANGE`, `PERF`, `SEC`, `DEPRECATE`, `REMOVE`.

## Unreleased

- [NEW] Project: initial plan — spec, 13 implementation issues, AGENTS.md. #1
- [NEW] Skeleton: module descriptor (ID 145330), LICENSE, CHANGELOG, CONTRIBUTING, CI lint, ADRs. #1
- [NEW] API foundation: Dolibridge API class shell, shared whitelist serializer, date normalizer, PHPUnit tests. #4
- [NEW] API: raw document download endpoint GET /dolibridge/v1/documents/download, core access checks, no base64. #6
