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
| nothing we sent is confirmed for so long | 20 | `DB_TCP_USER_TIMEOUT` |
| silence before the first keep-alive question | 5 | `DB_KEEPALIVES_IDLE` |
| time between two questions | 5 | `DB_KEEPALIVES_INTERVAL` |
| questions without an answer | 3 | `DB_KEEPALIVES_COUNT` |

An empty value, zero, a negative number, a word, or a number above what the client library or Linux takes (127 questions,
32,767 seconds for the two times between them, 2,147,483 seconds for the other two) is the default, never "no limit" and
never a program that cannot connect. Each program that starts writes one line into the log with the names of the settings
it does not use (not for an empty value).

**The room for a line that is only disturbed:** questions go out after 5, 10 and 15 seconds of silence, and the line is
given up at 20, so three in a row must stay without an answer. Whoever changes the numbers keeps the limit above the
silence plus two times the interval. (An earlier version of this ADR had 15 and 15: one lost packet was enough to cut a
healthy query.)

1. **A slow query is not a dead line.** The limits look at the confirmations of the network, not at how long an answer
   takes. A query is cut only when the line gives no sign for longer than the room above. There is no limit for a query: it could cut a long report, a migration or a rebuild.
2. **The limit for opening goes through PDO's own option.** PDO writes its own 30 seconds behind the text of the
   connection, and the last one counts. `ops:doctor` and the check at the start of each program name a shorter one, and
   keep it.
3. **A line that stays silent: nothing is sent a second time.** The call that was waiting fails; nobody can know whether
   the server carried it out, so the caller decides. The framework does not take this error for a lost connection, and
   must not learn it: it would ask again. A connection that died while nobody used it is replaced without an error: nothing had been sent on it.
4. **The next call gets a new connection.** For a query the framework does that. For a transaction
   `RenewingPostgresConnection` does: PDO answers a BEGIN on a dead session with "already an active transaction", which
   the framework cannot read. When the ROLLBACK is the first to meet the dead line, the same class ends the framework's
   count of open transactions, which stayed at 1 and made every later call fail. The company is put back on the new connection as after every other cut (N-01).
5. **The programs that run on and on wait** (`outbox:relay`, `lanes:supervise`): `DatabaseAway` knows the sentences.
6. **A lock ends with its session.** `outbox:relay` ends its pass when the session that took the lock is replaced, also
   when the server ended it; the row in hand stays in the backlog (ADR 0037). `lanes:work` asks before each step
   already (ADR 0024).
7. **The server lets go of such a lock after about 25 seconds.** The sessions of the relay, the sweeps and now the lane
   workers ask the server for short keep-alives (10, 5, 3). New is the server's own limit for what is not confirmed
   (25 seconds): while an answer is on its way, the server asks no keep-alive question.

8. **A transaction fails as a whole with its session**, also when the session is lost in a transaction inside it
   (a savepoint) and the code around catches that error. `RenewingPostgresConnection` ends only the level that is rolled
   back; the outer one keeps its count and its dead session, so its next question and its COMMIT fail. No write goes to a
   new session before the outer code has seen the failure. What waited for the commit is forgotten at once. On a
   living session an error of the inner work takes back the inner work only, as before; a deadlock that leaves the inner one
   breaks the one around it too (ADR 0055).

## What was measured
In `tests/Integration/DatabaseLineDiesTest.php`, `OctaneWorkerTenantTest`, `OutboxQueueRefusalTest` and
`LaneLockAskedAgainTest`, with real processes and a line whose packets are really thrown away:
- a dead line: an error after about 20 seconds, while we send and while we wait for an answer;
- a silent query that waits longer than the limit is whole when exactly one packet is lost, and when the line is broken for
  2 or 8 seconds just when the question goes out. One-off runs: also when the answer to the question is lost; 60 of 60
  queries of 60 seconds at 1 % and at 5 % lost packets; a migration with one statement of 40 seconds and a break of 2;
- a query of 60 seconds on a living connection is not cut; opening gives up after 5 seconds;
- the real web server's worker, a queue worker, the relay, the lanes' supervisor and a lane worker each are free again,
  and what comes next is right. A write in a transaction that was cut is not there, and is not made twice;
- one-off run over TLS, with the earlier numbers: the same times and the same behaviour as without.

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
- A line that is broken for longer than about 10 seconds can cut a healthy query. A single statement outside a
  transaction is then reported as failed and may have been carried out all the same.
- A very long statement text (from about 200 KB) that the server does not take in for 20 seconds is given up too, although
  the packets are confirmed: the system counts "no room at the other side" like "no answer".
- Finding the address of the database (DNS) is not part of the 5 seconds, and a name with two addresses gets the limit
  for each.
- A connection pooler stays refused (ADR 0027).

## Alternatives rejected
- **A limit for each query** (`statement_timeout`): cuts long, healthy work.
- **Asking the database before each use:** one more round trip per query, and it does not end a wait that has begun.
- **Teaching the framework the new error as "lost connection":** it would repeat a query that may have been carried out.
