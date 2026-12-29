# ADR 0028 — Two managed Valkey caches in place of two Redis 7 servers

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** owner ruling 2026-12-27: "Settings for two separate Valkey caches".

## Context

CLAUDE.md §3 asks for two instances that are never merged: a fast cache (`allkeys-lru`) and a
store for queues and timers that loses nothing (`noeviction`, `appendonly yes`). Laravel Cloud
offers Valkey, which speaks the Redis protocol. It attaches ONE cache to an environment.

## Decision

1. Two Valkey caches. Neither is taken from the settings Laravel Cloud injects (`REDIS_HOST` …):
   both are named in full, `REDIS_VOLATILE_*` and `REDIS_DURABLE_*`. So nothing can quietly
   fall back to the wrong one.
2. TLS through `REDIS_*_SCHEME=tls`.
3. `ops:doctor` proves that they are two servers, that the queue store never evicts, and says
   whether it writes every change to disk.

## Consequences

- **Open risk:** Laravel Cloud's documentation does not say whether Valkey writes every change to
  disk (`appendonly`). If it does not, a crash of the queue cache can lose the jobs of the last
  moments. Messages and tickets are in Postgres and are safe; a waiting reply is found again by the
  lanes. Lost for good would be: an event already handed from the outbox to a queue.
  - **Note, 2026-12-29 (ADR 0036).** "A waiting reply is found again by the lanes" is guaranteed since
    this date, not before: `lanes:work` puts a waiting reply that is in no lane back into its lane
    (`LaneRepair`, every 60 seconds), and nothing is sent twice. Proof:
    `tests/Feature/Conversations/LaneRepairTest.php`. An event whose jobs the queue did not take is no
    longer lost either: the relay marks a row only after queueing (ADR 0036, proof
    `tests/Isolation/OutboxQueueRefusalTest.php`). Still not repaired in general: a job the queue took
    and then lost; the first ticket of a chat is found again by `conversations:ticketless-sweep`
    (`tests/Feature/Conversations/TicketlessSweepTest.php`).
- Proof: `OpsDoctorTest` (caches), `ManagedHostConfigTest`.
