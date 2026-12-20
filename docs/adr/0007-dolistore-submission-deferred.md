# ADR 0007: Dolistore submission deferred until after v1.0.0

## Status

Accepted

## Context

Dolibarr's official marketplace (Dolistore) is the mainstream distribution channel for
modules. Submitting there would give the module visibility, but it adds a review cycle,
Marketplace-specific packaging rules, and a release cadence coupled to the Dolistore
team's schedule.

## Decision

v1.0.0 ships **GitHub-first**: the repo is the distribution channel, the tag is the
release. Dolistore submission is explicitly deferred to post-v1, once the module has
real-world users and the upstream issues filed by this project have maintainer feedback.

## Consequences

- The v1.0.0 release is a git tag on `main` plus the CHANGELOG entry, not a Dolistore package.
- Install instructions in the README target a manual copy into `htdocs/custom/dolibridge/`.
- A Dolistore submission ADR will be written when the decision is revisited; this ADR
  records the deferral so it is not relitigated at each release.

## Alternatives considered

- **Submit at v1.0.0**: rejected — the review cycle would delay the release and the
  module has no field feedback yet. GitHub-first keeps the feedback loop short.
- **Never submit**: rejected — Dolistore remains the right channel once the module is
  proven; deferral is not refusal.
