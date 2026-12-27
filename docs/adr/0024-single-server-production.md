# ADR 0024 — The first production: one server, Docker Compose, and what waits

**Status:** accepted (owner ruling, 2026-12-27). **Owning doc:** 18. **Scope:** the Telegram-only MVP.

## Context
The platform goes live with Telegram only, for a few operators, on one Ubuntu server. Doc 18
describes several servers, Terraform, a vault, full monitoring, PgBouncer and blue-green
releases. The owner ruled that the rest of Doc 18, and Docs 15–17, wait until after launch.

## Decision
1. **A separate production file.** `docker/compose.prod.yaml` stands alone; it is not an overlay on
   `compose.yaml`. An overlay would inherit mocks, published ports and fixed passwords by default.
   `ProductionStackTest` fails when `compose.yaml` runs an application process this file does not.
2. **A production image** (`docker/app/Dockerfile.prod`): no dev packages, no certificate, no root.
   The build context is an allowlist. Every base image is pinned by digest.
3. **TLS ends at one "edge" container** (Caddy, new tool), which gets and renews Let's Encrypt
   certificates by itself for the app, live updates (`wss`) and the media address.
   - The app believes `X-Forwarded-For` and `X-Forwarded-Proto` from **one literal IP address**, the
     edge's fixed address on a private network. Not a range, not `*`, never the forwarded host.
   - The edge discards any forwarded header a visitor sends. A container that skips the edge gets 426.
   - The media address passes only signed `GET`/`HEAD` links to the store.
4. **Networks enforce FR-13.** Only the edge and the egress proxy have a route to the internet. Code
   that forgets the proxy fails instead of leaking. The allowlist: `api.telegram.org`,
   `api.addisassistant.com`, `api.pwnedpasswords.com`, `database.clamav.net` and the mail server.
   SMTP cannot use an HTTP proxy, so a small pipe (`socat`, new tool) carries it through the same proxy.
5. **Secrets: an interim before the vault.** `na install` generates strong values on the server into
   `/etc/na-live-support/secrets.env` (root only, 0600). Docker passes them as environment variables.
   The app image and PostgreSQL refuse to start with a missing, short or published value. Only the
   `migrate` and `scheduler` containers hold the schema owner's password, which closes that part of
   ADR 0003's follow-up. Every value is alphanumeric or base64, so none needs escaping.
6. **Backups with restic (new tool)**, every night at 00:30 UTC: PostgreSQL, media files, settings and secrets
   including `APP_KEY`. Encrypted before they leave the server; 7 days here, 35 days off the server.
   The dump and the row counts share one database snapshot, so a restore can be compared exactly.
   The backup key is not inside the backup: the owner must keep it elsewhere, and `na doctor`
   fails until they confirm it.
7. **One command, `na`**, for install, update, rollback, backup, restore and doctor. An update that
   does not become healthy goes back to the old images by itself. The database is not rolled back:
   migrations are expand-contract (C-12), so the old code runs on the new structure.

## Accepted gaps, by name
| Doc 18 | What we have | What it costs |
|---|---|---|
| NFR recovery point ≤ 15 min | a nightly backup | **up to 24 hours of messages can be lost** if the server dies |
| Several servers, blue-green | one server, restart in place | the platform pauses during an update and is down if the server is down |
| Vault (C-13, SEC-05) | a root-only file | anyone with root on the server can read every secret |
| Monitoring and alerts (FR-15…) | `na doctor`, run by a person | nobody is told automatically when something breaks |
| WORM audit storage, email domains, load tests, drill calendar, Terraform | nothing | wait until after launch |
| Backups cannot be deleted by an attacker | the server holds the storage key | someone with root could delete the off-server copy; turn on object lock at the provider if it is offered |

- Redis and the search index are not backed up. They are rebuilt from the database after a restore.
- Automation webhooks to customer systems, and SMS, are blocked by the allowlist until a host is added.
- Inside the server, traffic between containers is not encrypted. It never leaves the machine.
- Docker's own port rules bypass Ubuntu's `ufw`. Safety comes from publishing only 80 and 443.

## Consequences
- **Launch is blocked** until the `lanes` service and the live-update worker are in `main` and in
  `compose.prod.yaml`. Another session owns them (its ADR 0023).
- CI Stage 3c (`ci/prod-stack/run.sh`) proves this from an empty machine on every push.
- Doc 18's rows are **not** added to `registries/traceability.yaml`. That gate enforces a whole document
  from its first row (ADR 0004), and most of Doc 18 is deferred here. The honest AC table is in
  `docs/BUILD-STATUS.md`.
- Reopen when a second server, a second operator with a stricter contract, or SMS arrives.
