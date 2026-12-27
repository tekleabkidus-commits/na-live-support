# ADR 0032 — Hosted search, storage and email

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** owner ruling 2026-12-27: "Use a hosted search service (Meilisearch Cloud)" and
"Settings for … object storage, email".

## Decision

1. **Search: Meilisearch Cloud**, same product as in Docker, same client, over HTTPS. The app uses
   the *Default Admin API Key*, never the master key.
2. **Files: Laravel Cloud object storage** (Cloudflare R2, EU), one private bucket on the disk
   `media`. Same S3 client. `MEDIA_SSE` stays off: R2 encrypts by itself and refuses that header.
   Staff open files through signed links that end after a short time (Doc 04 SEC-02).
3. **Email: SMTP to Resend.** SMTP needs no new package. It is the only mail server on the list of
   allowed addresses (ADR 0030); another provider needs one line there and in the test.

## Consequences

- Search holds copies of names and message text. It needs a DPA too. It can be rebuilt from Postgres
  at any time, so it needs no backup.
- Laravel Cloud documents no backup or older versions for buckets. A deleted file is gone.
- Proof: `EgressGuardTest`, `ManagedHostConfigTest`, `OpsDoctorTest`.
