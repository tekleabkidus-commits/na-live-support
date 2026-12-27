# ADR 0029 — A trusted edge, the real client address, and managed WebSockets

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** owner ruling 2026-12-27: "Settings for … managed WebSockets, … trusted proxies and
Octane."

## Context

The app trusted no proxy (Doc 02 SEC-06, left to Doc 18). On Laravel Cloud every request comes
through its edge (Cloudflare) as plain HTTP with headers, so each one would be refused with 426.
Laravel Cloud publishes no fixed list of inner addresses. The app cannot be reached around the edge.

`X-Forwarded-For` can carry a value the visitor wrote; the edge only adds to it. Login limits and
the audit log need the real address.

## Decision

1. On Laravel Cloud the sender is trusted for two headers only: the protocol and the client address.
   Everywhere else nobody is trusted, unless `TRUSTED_PROXIES` names an exact address. `*` cannot be
   set by hand.
2. The client address comes from `CF-Connecting-IP`, which the edge writes itself.
   `UseEdgeClientAddress` replaces `X-Forwarded-For` with it before anything reads it.
3. WebSockets: browser and server use the same managed address, over TLS with a checked
   certificate. Docker keeps its internal address.
4. The browser's security policy (CSP) names the WebSocket host and the storage bucket by itself.
5. Octane runs on FrankenPHP, as in Docker.

## Consequences

- If the app ever becomes reachable around the edge, a visitor could choose their own address. So
  the guide has a check: after the first sign-in, compare the address on the Devices page.
- Managed WebSockets take messages up to 10 kB; Doc 04 FR-25 allows 32 kB. Our message events carry
  ids, not content, so they are far below. A larger event would fail to arrive, and the screen would
  show it at its next refresh.
- Proof: `HttpsRefusalTest`, `SecurityHeadersTest`, `ManagedHostConfigTest`.
