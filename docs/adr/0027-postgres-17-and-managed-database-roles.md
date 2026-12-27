# ADR 0027 — Postgres 17, and our four database roles on a managed server

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** owner ruling 2026-12-27: "Use Postgres 17", "a safe, repeatable command that creates
the database roles and never prints passwords. Do not use the connection pooler."

## Context

CLAUDE.md §3 said PostgreSQL 16. Laravel Cloud offers 17, 18 and 19. The roles were made by
`docker/postgres/init/01-roles.sql`, which needs a superuser; a managed server gives none. Its
default login is the database OWNER, which bypasses row security (N-01).

## Decision

1. **Postgres 17 everywhere**: Laravel Cloud, Docker and CI. Docker's data volume gets a new name,
   because 17 cannot open 16's files; the old volume is left alone.
2. **`php artisan db:provision-roles`** makes the same four roles and rights as the SQL file, as
   the owner, in one transaction. It can be run again at any time and also sets new passwords.
   `RoleProvisionerTest` compares the result with the SQL file's, right by right.
3. **Passwords** come from settings, must be at least 32 letters and digits and all different. They
   are never printed, never in an error, and never in a query log of ours.
4. **The app refuses to start work with a dangerous login.** `GuardedPostgresConnector` refuses a
   `-pooler` address on every connection, and an owner-like login on the tenant connection. It
   checks each new connection, in every environment (Doc 01 SEC-01).

5. **Encryption is judged from our side.** The provider ends TLS in front of Postgres, so Postgres
   reports "not encrypted" (`pg_stat_ssl`) for a connection that is. With `DB_SSLMODE=require` the
   client library opens no connection without TLS; `ops:doctor` relies on that, and asks Postgres
   only when nothing is required.

## Consequences

- **No pooler, because** `app.tenant_id` and the lanes' advisory locks belong to one database
  session. A pooler shares sessions between strangers.
- CLAUDE.md §3 says 17 since the owner's ruling of 2026-12-27.
- The owner login stays in the environment, because the platform puts it there. After the first
  deploy it can be replaced (see the guide).
- Proof: `RoleProvisionerTest`, `DatabaseLoginGuardTest`, and the isolation suite on Postgres 17.
