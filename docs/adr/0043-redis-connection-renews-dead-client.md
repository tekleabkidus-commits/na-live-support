# 0043 — Every Redis connection ends a client it cannot trust and builds a new one, also in pipeline() and transaction()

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

1. **A call that throws — whatever it throws — ends its client.** The client is closed
   and never used again; the next call builds a new one. The client is not asked whether
   it still feels connected. After a failure nobody can know what is still on its way to
   it, or in what mode it was left (a pipeline or transaction that the caller's own code
   broke off in the middle). This holds for `command()`, `pipeline()`, `transaction()`
   and `scan`, `hscan`, `sscan`, `zscan`.
2. **After a quiet period** (no good answer for 2 seconds) the next call first sends one
   `PING`, with its own time limit of 1 second. Only the answer `PONG` is a good answer;
   anything else, or none, ends the client (rule 1), and the caller's work is sent on a
   new one, once. A busy process pays nothing; a quiet one pays one round trip per quiet
   period. No `PING` goes out inside a running pipeline or transaction.
3. The failed call itself is **never sent again** by this class. Nobody can know how
   much of it the server carried out; the caller decides.
4. **WATCH.** A new client does not hold the watch, and the transaction would run
   without its guard. When the client ended while a watch was open, the next
   transaction is not run: it throws, also when Laravel has made a new client at once. (Nobody uses WATCH today; the rule is there so
   that nobody can fall into it later.)

`pipeline()` and `transaction()` without a callback hand out the raw client; the rules
then cover the start only. `subscribe()` and `psubscribe()` go to the raw client; the
application does not call them (a test holds that).

What was shown, each on a real Redis behind the forwarder
(`tests/Integration/RedisClientRenewsTest.php`):

- Rule 1: the caller's own code throws in the middle of a pipeline or a transaction;
  the ten keys of two companies read afterwards each give their own value.
- Rule 2: one answer too many is handed to the client; after the quiet time the keys
  read give their own values, the client that read the stray answer is closed, and one
  connection is open. A connection that stays open and never answers is replaced within
  the `PING`'s second.
- Rule 3: the forwarder passes a pipeline on to the server and cuts the answer. The
  server carried it out once, the caller got the error, the counter stayed at 1, and
  the next call worked.
- Rule 4: a command fails while a watch is open, with and without a new client made at once,
  or other code closes the client; the transaction throws and is not run.

Each of these rules was taken out alone and a named test turned red; the list with the
outputs is in `docs/evidence/redis-client-renews/6-each-rule-removed-alone.txt`. Four
more tests ("every later answer still belongs to its own question": a script, a pipeline
and a transaction with a script, a scan, each giving up on a slow server while no new
client can be built): red on phpredis 6.3.0 (lead's review), green on 6.4.0 before the
change because the library closes the socket. 6.4.0 is the version of this image and of
live (read on 2026-12-29). `docker/app/Dockerfile` names it, so a rebuild cannot change
the library the tests ran on without a decision; the rule itself does not count on the
library.

The servers: the tests ran against Redis 7.4 (the compose stack); live runs Valkey 9.0
(answers as Redis 7.2). The tests and the class use only `PING`, `GET`, `SET`, `INCR`,
`DEL`, `EVAL`, `SCAN`, `WATCH`/`MULTI`/`EXEC`, `LLEN` and `INFO commandstats`; none of
them is a Redis-only answer.

`schedule:run`'s own locks (`withoutOverlapping`) are not part of this decision; pull
request 51 changes them in `routes/console.php`. This ADR does not touch that file.

What rule 2's `PING` is for, exactly: phpredis itself opens a new connection when it
SEES that the old one was closed and the server is back. It cannot see a connection that
broke without a word (a network that drops packets, a fail-over behind a load balancer).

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
rule 1 covers like the others.

## Consequences and limits
- A call made while the cache is away fails. A call that is cut in the middle fails.
  Neither is repeated.
- A connection that broke without a word within 2 seconds of its last good answer makes
  one call wait for the read time limit (60 seconds, as before this ADR; 14 in a web request) and fail; the
  client is ended and the next call gets a new one.
- **Time limits.** `config/database.php` gives every connection `timeout` 10 s to open
  (`REDIS_CONNECT_TIMEOUT`) and `read_timeout` 60 s for an answer (`REDIS_READ_TIMEOUT`).
  An answer may take a full minute because a server that is slow for some seconds is not
  dead, and a client that gives up on it loses work the server is still doing: with a
  read limit of 5 seconds, a job that may be tried once was taken by the server while
  its answer came 7 seconds late, and never ran (test "a job that may be tried ONCE",
  real Horizon supervisor and worker; red with 5, green with 60). An empty value, zero,
  a negative number or a word in either setting is the default, never "no limit".
- **A web request waits 14 seconds at most for one answer.** Octane ends a request after 30
  seconds, but not while it waits in a read. Two waits fit into that time: the silent
  connection's and, when the whole cache is silent, the new one's. 14 is well above the
  pause of 7 seconds that the tests use. The connector decides it when it connects, by
  "is this a console program", not the settings file: `config:cache` writes that file from
  a console program. Workers, relay and scheduler keep 60 (test in
  `tests/Isolation/OctaneWorkerTenantTest.php`, real web server).
- **Why 10 seconds to open.** Over TLS, as on live, the limit includes the handshake, and
  the server itself must answer that. With 2 seconds a cache that paused for 7 seconds
  made calls fail that need not fail (test "over TLS a cache that is slow for seven
  seconds", red with 2, green with 10; the real web server refused the webhook with 2 and
  accepts it with 10). A pause longer than about 10 seconds still fails calls.
- **The price.** Each ATTEMPT to open a connection waits 10 seconds, and one call can make
  four. When the network swallows new connections, the first call took 40 seconds to fail
  and the next ones 10 each; without a limit the same first call took 240 seconds. A cache
  that REFUSES connections fails faster. A web request that uses two connections can pay twice.
- A client that is gone already is not closed: `close()` would open a new connection for it.
- In the Octane run the webhook after a silent break was accepted after 2.0 seconds: two
  connections (the queue's and Horizon's) each wait 1 second for their `PING`.
- Nothing waits on Redis in a blocking command and nothing listens on a channel; the
  queue's `block_for` is not set, and zero (wait for ever) is refused. Tests hold both;
  the search sees `->blpop(`, `Redis::blpop(`, `Redis::subscribe(` and a command given
  as text.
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
