# ADR 0024 — Two processes nothing started: the lanes and the broadcasts

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** the Telegram-only MVP launch session, fixes 3 and 4

## Context

- `lanes:work` sends every message to a customer. It serves one tenant per process
  (Doc 01 T-05, ADR 0008) and no compose service ran it. Replies stayed `queued`.
- `RealtimePush` and `WidgetConfigPush` went to Laravel's `default` queue. No Horizon
  supervisor reads `default`. A worker that did would have failed too: the broadcaster
  dialled `REVERB_HOST`, which is the address a *browser* uses (`localhost`).

Only the browser-test overlay ran stand-ins for both, for one fixture tenant.

## Decision

1. **A `lanes` service runs `lanes:supervise`**, which keeps one `lanes:work --tenant=<id>`
   child per `active` tenant. It re-reads the tenant list every 10 seconds through
   `PlatformConnection`, restarts a dead child (at most every 5 seconds) and stops the child
   of a tenant that is no longer active. The supervisor itself never touches a lane.
2. **One worker per tenant is enforced by a Postgres advisory lock** inside `lanes:work`.
   Two workers would read the same lane head and send it twice. The lock ends with the
   connection. It is a session lock, as `app.tenant_id` is a session setting, so any
   PgBouncer in front of these processes must pool by session.
   *Added 2026-12-30:* a worker whose connection was lost and replaced asks for the lock again
   before the next lane. When another worker has it by then, it ends with exit code 1, and the
   supervisor starts a new one, which waits its turn in the same way.
3. **`lanes:work` finishes its cycle on SIGTERM.** A worker killed inside a send leaves the
   row in `sending`, which holds that conversation's lane.
4. **A `broadcasts` queue family with its own supervisor**, one process in every
   environment so frames keep their order. Both events name it in `broadcastQueue()`.
5. **The broadcaster dials `REVERB_INTERNAL_HOST:REVERB_INTERNAL_PORT`** (default
   `reverb:8080`), the pair `SessionRevoker` already used. `REVERB_HOST` stays the
   browser's address.
6. The overlay's `harness-lanes` and `harness-broadcast` are removed, so browser tests run
   the production wiring.

## Alternatives

- *One worker for all tenants*: refused by Doc 01 T-05; one tenant's failure would stop all.
- *Lanes as Horizon jobs*: refused in ADR 0008.
- *A supervisor reading `default`*: it would hide the next event that forgets its family.
  `BroadcastFamilyTest` fails such an event instead.

## Consequences

- Memory grows with tenants: one PHP process each. Fine for a launch with a few operators;
  Doc 18 should set the limit before there are many.
- Pushes already waiting on an existing stack's `default` queue are not moved. They are
  stale hints and can be dropped.
- Proof: `LaneSupervisorTest`, `BroadcastFamilyTest`, `BroadcastDeliveryTest`.
