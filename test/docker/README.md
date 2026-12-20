# Docker integration harness

This directory holds the harness that runs the hurl suite of
`test/hurl/api/restplus/` against a real Dolibarr instance. It exists
so the 20.0 to 24.0 compatibility promise is proven in CI instead of
asserted in the README (ticket #12).

## How it works

`run.sh` starts `docker-compose.yml`, which brings up two containers:

- `mariadb` — the database, with a healthcheck.
- `web` — the official `dolibarr/dolibarr` image. Its entrypoint auto
  installs Dolibarr on first boot (`DOLI_INSTALL_AUTO=1`). The repository
  root is bind mounted at `/var/www/html/custom/restplus` because the
  repo root IS the module directory.

Once the install lock exists and the login page answers 200, `run.sh`
executes `setup.php` inside the web container as `www-data`. The setup
script activates the core modules the suite needs (`modSociete`,
`modFacture`), activates `modRestplus`, sets the admin API key, and
creates the fixtures: a thirdparty, a draft invoice, a restricted user
without rights, and a `ci-fixture.txt` file in the mycompany document
area. It prints the variables `run.sh` passes to hurl.

Then `run.sh` runs every `*.hurl` file of `test/hurl/api/restplus/`
against the live API and tears the containers down.

## Usage

```bash
# Oldest supported version (default image)
test/docker/run.sh

# Latest stable
test/docker/run.sh dolibarr/dolibarr:24.0.4-php8.5

# Any other image, on another port, kept alive for debugging
DOLI_HTTP_PORT=8090 KEEP=1 test/docker/run.sh dolibarr/dolibarr:develop
```

Requirements: docker with the compose plugin, curl, and hurl 7.x
(`apt install hurl` on recent Ubuntu, the binary from the
Orange-OpenSource/hurl releases, or the official hurl docker image).
CI runs hurl through the official `ghcr.io/orange-opensource/hurl:7.1.0`
image wrapped as a `hurl` binary on PATH, because the distro package is
not available on every runner Ubuntu and the release binary depends on
the runner libxml2 version.

Environment knobs:

- `DOLI_IMAGE` — default image when no argument is given.
- `DOLI_HTTP_PORT` — host port published for the web container (default 8080).
- `KEEP=1` — leave the containers running after the run.

Each image gets its own compose project name, so several versions can run
side by side on different ports.

## What the suite covers

- Invoice create with lines: happy path 201 with the full resource,
  integer minor units, strict 400 with collected errors, atomicity
  (a rejected line leaves no partial invoice), 404 on unknown thirdparty.
- Idempotency: replay with the stored response and the
  `X-Restplus-Idempotent-Replay` header, 422 on key reuse with a
  different payload.
- Raw document download: 400 on missing params, traversal neutralized,
  404 on missing file, 200 with raw bytes and proper headers.
- Read endpoints: 400 on bad status/sort/include, 404 on unknown id,
  200 list and single shapes with absolute paging URLs.
- Thirdparty write round-trip (issue #44): create with the mirrorable
  billing fields, the core alias `name` and `country_code` echoes the
  complete stored record; the single read and the update read the same
  fields back; sending both `nom` and `name` answers 400, an unknown
  `country_code` answers 400; the `ref_ext` and `vat` exact-match
  filters still find the record.
- Auth: 401 without key, 403 with a key that lacks the right.
- Recurring invoices: strict 400 and 404 pins, plus the 201 create pin
  with its read back, update and delete lifecycle. The create pin is the
  regression test of issue #16: the insert skips the columns the 20.0
  schema does not have.

## Notes and limits

- The suite asserts external behavior only: HTTP status, headers, body
  shapes. No implementation detail is pinned.
- Two pins assert a property instead of one exact status, because core
  itself changed behavior between versions: the sortfield carrying SQL
  (core 24.0 empties the parameter before the module sees it) and the
  traversal attempt. The asserted property is the same on every version.
- The webhook delivery path (cron, signatures, retries) is not covered
  here yet. It needs a capture receiver and control over the cron
  schedule, tracked separately.
- `setup.php` runs as `www-data` so the files it creates stay writable
  by Apache. The compose file pins `WWW_USER_ID`/`WWW_GROUP_ID` to 33 so
  the image entrypoint skips its `chown` of `/var/www/html`, which would
  otherwise change file ownership on the host through the bind mount.
