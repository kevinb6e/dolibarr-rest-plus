# ADR 0011: Document build requires the write right, object_id covers ref-directory moduleparts

## Status

Accepted

## Context

Issue #41: `POST /documents/build` generates a document on demand and
streams its bytes. Two decisions were left open by the review:

1. The ticket said "same rights as the download endpoint" (read), while
   the core `builddoc` endpoint checks access in **write** mode. Generation
   is a side-effecting action (it writes a file), and core chose write.
2. The `object_id` input variant must derive a document path from the
   object; core stores documents of some moduleparts (supplier invoices)
   in `get_exdir` subdirectories instead of the ref-named directory.

## Decision

1. **Write right, core parity.** The build endpoint mirrors core
   `builddoc`: `dol_check_secure_access_document` in `write` mode plus
   `checkUserAccessToDocumentObject` in `write` mode. The download
   endpoint keeps the read mode. The deviation from the ticket wording is
   deliberate: mirroring core beats mirroring the download endpoint for a
   write action, and the README states both rights explicitly.
2. **object_id derives the ref-directory path.** The variant fetches the
   object, builds `<ref>/<ref>.pdf` and rejoins the shared pipeline
   (access checks, fetch by ref, directory consistency, generate, stream).
   It covers the moduleparts whose documents live in the ref-named
   directory. For `get_exdir` moduleparts the derived path does not match
   the real location and the endpoint answers 404 after the access checks;
   those moduleparts keep working through `original_file`. The limitation
   is documented in the README rather than paid for with a per-modulepart
   path solver.

## Consequences

- A user with read-only rights cannot trigger generation; they can still
   download existing documents.
- `object_id` + supplier_invoice answers 404; use `original_file` there.
- Generation goes through the business objects (`generateDocument`),
   never the core API class (module invariant).
