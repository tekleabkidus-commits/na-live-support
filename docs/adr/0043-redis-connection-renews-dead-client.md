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
`RenewingPhpRedisConnection`. The rules of that class — none of them sends anything a
second time:

1. **After a quiet period** (no good answer for 2 seconds) the next call — a command,
   a pipeline or a transaction — first sends one `PING`. If the `PING` fails, a new
   client is built, and only then the caller's work is sent, once. A busy process pays
   nothing; a quiet one pays one round trip per quiet period.
2. **Before** a pipeline or transaction starts: if the client says it is not
   connected, a new client is built. Nothing was sent, so nothing can happen twice.
3. When a pipeline or transaction **fails**: a new client is built for the next call
   and the error is thrown on. The failed call is **never sent again** by this class.
   Nobody can know how much of it the server carried out; the caller decides.
4. **WATCH.** A new client does not hold the watch, and the transaction would run
   without its guard. While a watch is open a dead client is not replaced for a
   transaction: it throws. (Nobody uses WATCH today; the rule is there so that nobody
   can fall into it later.)

`pipeline()` and `transaction()` without a callback hand out the raw client; the rules
then cover the start only.

Proof of rule 3: the forwarder passes a pipeline on to the server and cuts the answer.
The server carried it out once, the caller got the error, the counter stayed at 1, and
the next call worked. Rules 1 and 4 each have a test that turns red when the rule is
taken out (`docs/evidence/redis-client-renews/3-*`).

What rule 1 is for, exactly: phpredis itself opens a new connection when it SEES that
the old one was closed and the server is back. It cannot see a connection that broke
without a word (a network that drops packets, a fail-over behind a load balancer). The
test for rule 1 uses such a connection: it stays open and never answers.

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
- A call made while the cache is away fails. A call that is cut in the middle fails.
  Neither is repeated.
- A connection that broke without a word within 2 seconds of its last good answer
  still fails one call (after the read time limit of 5 seconds); it is renewed for the
  next.
- The `PING` of rule 1 has its own time limit of 1 second; the client's usual limit is
  put back after it, also when it fails. A `PING` that is slower than that only costs a
  new client. A client that did not answer the `PING` in time is closed and not used
  again.
- **Time limits.** No connection had one, so PHP's 60 seconds counted and a silent break
  held a web worker for a minute. `config/database.php` now gives every connection
  `timeout` 2 s (to open) and `read_timeout` 5 s (for an answer), from
  `REDIS_CONNECT_TIMEOUT` / `REDIS_READ_TIMEOUT` with these defaults. In the Octane run
  the webhook after a silent break was accepted after 2.0 seconds: two connections (the
  queue's and Horizon's) each wait 1 second for their `PING`. Before: no answer within
  45 seconds.
- Nothing waits on Redis in a blocking command (`block_for` is null; the application
  has no blocking pop and no subscribe). A test holds that, and that a `block_for`
  somebody adds stays under the read time limit.
- A call that fails is not repeated here. Whether to repeat is the caller's decision.
- Redis Cluster connections are not changed (none is configured).
- Reverb's own asynchronous Redis client is not changed. It exists only with
  `REVERB_SCALING_ENABLED`, which is off.
- `OutboxRelay::renewQueueConnections()` (ADR 0037) is removed: the connection does it for every
  caller, and two mechanisms that no test can tell apart would not both be kept right.

## Alternatives rejected
- **A ping before every call.** Costs a round trip per queued job; the ping after a
  quiet period gives the same for a process that was idle.
- **Repeating a failed pipeline once.** A pipeline can have been carried out; repeating
  it would queue or count twice without anybody being told.
- **Restarting processes after an outage.** That is what had to be done by hand.
