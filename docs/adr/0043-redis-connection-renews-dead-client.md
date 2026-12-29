# 0043 — Every Redis connection renews a dead client, also in pipeline() and transaction()

## Status
Accepted — owner ruling through the advisor session, 2026-12-29. Adds no dependency.

## Context
Both caches can be away for a moment (ADR 0028). A long-lived process must work again
when the cache is back, without a restart.

Laravel's `PhpRedisConnection` gets a new client after a broken one in `command()`
only. `pipeline()` and `transaction()` take the client as it is. A connection that a
process uses ONLY with pipelines therefore never gets a new client. Horizon's `horizon`
connection is such a connection in every process that only queues jobs: after each push
Horizon writes its bookkeeping with a pipeline.

What was run (real processes, a real Redis behind a forwarder that is stopped and
started — `tests/Integration/RedisClientRenewsTest.php`):

| Process | Before this ADR |
|---|---|
| Web worker (Octane), Telegram webhook | stays broken until restarted |
| `outbox:relay` | stayed broken; ADR 0037 added its own repair |
| Horizon supervisor + worker | works again by itself: a worker ends itself when it loses Redis and the supervisor starts a new one; the supervisor also sends plain commands, which renew its client |

## Decision
ONE place. `App\Support\Redis\RenewingPhpRedisConnector` is registered under the
driver name `phpredis` (`AppServiceProvider::register`). It builds every single-server
connection — `volatile`, `durable`, `horizon`, the cache store, the locks — as a
`RenewingPhpRedisConnection`. That class changes two methods and has two rules:

1. **Before** a pipeline or transaction starts: if the client says it is not
   connected, a new client is built. Nothing was sent, so nothing can happen twice.
2. When a pipeline or transaction **fails**: a new client is built for the next call
   and the error is thrown on. The failed call is **never sent again** by this class.
   Nobody can know how much of it the server carried out; the caller decides.

Proof of rule 2: the forwarder passes a pipeline on to the server and cuts the answer.
The server carried it out once, the caller got the error, the counter stayed at 1, and
the next call worked.

## Who uses pipeline() or transaction(), and what one failed call means

Application code uses neither on Redis. Vendor code that runs here:

| Caller | Connection | One failed call means |
|---|---|---|
| Horizon `RedisJobRepository` after a push (`pushed`) | `horizon` | the job IS in the queue, the bookkeeping entry is missing, and `dispatch()` throws. A caller that tries again queues the job a second time (C-09 bears it) |
| Horizon `RedisJobRepository` around a job (`reserved`, `released`, `completed`, `failed`) | `horizon` | the worker ends itself and is started again; the job runs again after `retry_after` |
| Horizon supervisor, master, command queue, tags, metrics, process list | `horizon` | one round of the loop is skipped; the next round works |
| Laravel `RedisQueue::bulk` | `durable` | not used by the application |
| Laravel tagged cache (`RedisTagSet`, `RedisTaggedCache`) | cache | not used by the application (no cache tags) |

`RedisStore::putMany` and the queue's own push and pop go through `command()`, which
Laravel renews itself.

## Consequences and limits
- A client that does not know yet that its server went away still fails ONE call; it
  is renewed for the next one. In the Octane run no webhook failed after the cache was
  back, because the calls during the outage had already shown the break.
- A call that fails is not repeated here. Whether to repeat is the caller's decision.
- Redis Cluster connections are not changed (none is configured).
- Reverb's own asynchronous Redis client is not changed. It exists only with
  `REVERB_SCALING_ENABLED`, which is off.
- `OutboxRelay::renewQueueConnections()` (ADR 0037) stays as a second line.

## Alternatives rejected
- **A ping before every pipeline.** Hides the one failed call, costs a round trip per
  queued job.
- **Repeating a failed pipeline once.** A pipeline can have been carried out; repeating
  it would queue or count twice without anybody being told.
- **Restarting processes after an outage.** That is what had to be done by hand.
