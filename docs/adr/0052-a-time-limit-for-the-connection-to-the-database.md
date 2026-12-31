# 0052 — A time limit for the connection to the database

## Status
Accepted — owner ruling through the advisor session, 2026-12-30. Adds no dependency. One new service in the
local/CI stack, for tests only.

## Context
A connection to Postgres can end without a word: the network between breaks, or the machine on the other side is gone.
Without limits of our own those of the operating system count, and they are made for other uses. The documents name no
number for this (Doc 01 §15, Doc 18 §15 and Doc 19 were read). ADR 0043 gave the Redis connections their limits; this is
the same for Postgres.

## Decision
`App\Support\Database\GuardedPostgresConnector` builds every Postgres connection — web, queue workers, relay, lanes,
scheduler; the tenant, platform, migrator and owner logins — and gives each one these limits. The numbers stand in
`config/database.php` (`postgres_line`), in seconds:

| What | Default | Setting |
|---|---|---|
| to open a connection | 5 | `DB_CONNECT_TIMEOUT` |
| what we sent is not confirmed | 15 | `DB_TCP_USER_TIMEOUT` |
| silence before the first keep-alive question | 15 | `DB_KEEPALIVES_IDLE` |
| time between two questions | 5 | `DB_KEEPALIVES_INTERVAL` |
| questions without an answer | 3 | `DB_KEEPALIVES_COUNT` |

An empty value, zero, a negative number or a word is the default, never "no limit".

1. **A slow query is not a dead line.** The limits look at the confirmations of the network, not at how long an answer
   takes. There is no limit for a query: it could cut a long report, a migration or a rebuild.
2. **The limit for opening goes through PDO's own option.** PDO writes its own 30 seconds behind the text of the
   connection, and the last one counts. `ops:doctor` and the check at the start of each program name a shorter one, and
   keep it.
3. **A line that stays silent: nothing is sent a second time.** The call that was waiting fails; nobody can know whether
   the server carried it out, so the caller decides. The framework does not take this error for a lost connection, and
   must not learn it: it would ask again. A connection that died while nobody used it is replaced without an error: nothing had been sent on it.
4. **The next call gets a new connection.** For a query the framework does that. For a transaction
   `RenewingPostgresConnection` does: PDO answers a BEGIN on a dead session with "already an active transaction", which
   the framework cannot read. The company is put back on the new connection as after every other cut (N-01).
5. **The programs that run on and on wait** (`outbox:relay`, `lanes:supervise`): `DatabaseAway` knows the sentences.
6. **A lock ends with its session.** `outbox:relay` ends its pass when the session that took the lock is replaced, also
   when the server ended it; the row in hand stays in the backlog (ADR 0037). `lanes:work` asks before each step
   already (ADR 0024).
7. **The server lets go of such a lock after about 25 seconds.** The sessions of the relay, the sweeps and now the lane
   workers ask the server for short keep-alives (10, 5, 3). New is the server's own limit for what is not confirmed
   (25 seconds): while an answer is on its way, the server asks no keep-alive question.

## What was measured
In `tests/Integration/DatabaseLineDiesTest.php`, `OctaneWorkerTenantTest`, `OutboxQueueRefusalTest` and
`LaneLockAskedAgainTest`, with real processes and a line whose packets are really thrown away:
- while we send: an error after 15 to 16 seconds; while we wait for an answer: after about 20 (15 of silence, and 5 more:
  the first question must stay without an answer);
- a query of 60 seconds on a living connection is not cut; opening gives up after 5 seconds;
- the real web server's worker, a queue worker, the relay, the lanes' supervisor and a lane worker each are free again,
  and what comes next is right. A write in a transaction that was cut is not there, and is not made twice;
- one-off run over TLS: the same times, the same behaviour.

`dead-line` (`docker/mocks/dead-line`) is that line. Linux lets only a "network admin" throw away the packets of a TCP
connection, so it is a service of its own with that one right (`NET_ADMIN`); the application's containers do not get it. It publishes no port, and nothing of the product uses it. A test that needs
it is red when it is missing.

## Consequences and limits
- **The number of questions has no effect beside `DB_TCP_USER_TIMEOUT`:** Linux then ends the connection by time. It counts
  on a system without that limit.
- A connection whose packets are still confirmed is not covered: these limits see the line, not the program behind it.
- One request, job or pass can meet an error, once for each connection that died under it.
- A line that comes back with "I do not know this connection" (a machine that started again, a router that forgot) ends
  the wait as a cut, not as silence. For a cut outside a transaction the framework asks again, as before this ADR.
- Until the server has noticed, it keeps the locks of the old session: the next relay pass and the next lane worker wait
  for that (about 25 seconds), and nobody else takes the work meanwhile. Locks of other work, such as rows of an open
  transaction, are kept for as long as the server's own settings say.
- Finding the address of the database (DNS) is not part of the 5 seconds, and a name with two addresses gets the limit
  for each.
- A connection pooler stays refused (ADR 0027).

## Alternatives rejected
- **A limit for each query** (`statement_timeout`): cuts long, healthy work.
- **Asking the database before each use:** one more round trip per query, and it does not end a wait that has begun.
- **Teaching the framework the new error as "lost connection":** it would repeat a query that may have been carried out.
