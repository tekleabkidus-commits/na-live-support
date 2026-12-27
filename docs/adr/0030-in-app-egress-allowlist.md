# ADR 0030 — The list of allowed addresses, enforced inside the app

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** owner ruling 2026-12-27: "Laravel Cloud cannot run our egress proxy. Enforce the same
allowed-address list inside the app, so any other address is refused. Keep the proxy for Docker."

## Context

CLAUDE.md §3 and Doc 04 SEC-03: all traffic to third parties goes through the egress proxy.

## Decision

1. `config/egress.php` holds the list. `EgressGuardTest` compares it with the proxy's own file, so
   the two cannot drift apart.
2. `EgressGuard` sits innermost in every HTTP client we build: Telegram, media, Laravel's HTTP
   client, WebSockets, search and storage. A redirect is checked again. Only `https` on port 443,
   exact host names, certificate checking always on.
3. Our own rented services have a name per customer. That exact name comes from the settings and
   must belong to the right provider. Each client may reach only its own service, so the media
   fetcher cannot be sent to our search server.
4. Email leaves by SMTP. Only the listed mail server is accepted.
5. `EGRESS_MODE`: `proxy` in Docker, `app` on Laravel Cloud. Any other value is strict.
6. `EGRESS_OFF` closes a purpose for the whole platform. Default `ai,sms` (ADR 0026).

## Consequences

- **This is weaker than the proxy.** The proxy is another machine: code that an attacker took over
  still cannot pass it. This check runs in the same process. It stops our own mistakes and hostile
  links; it does not stop hostile code inside the app.
- A new HTTP client must be built with the guard. A test looks for clients that are not.
- Database and caches are not HTTP and are not covered; their addresses come only from settings.
- Proof: `EgressGuardTest`.
