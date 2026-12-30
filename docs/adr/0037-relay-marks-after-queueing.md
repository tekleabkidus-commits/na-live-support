# 0037 — The outbox relay marks a row only after its consumers are queued

## Status
Accepted — owner ruling through the advisor session, 2026-12-29. Amends ADR 0011.
Adds no dependency. Changes no event, payload or consumer.

## Context
ADR 0011 gave the relay a dispatch map and this order: append the event to `events`
and mark the outbox row relayed (one transaction), THEN queue the mapped consumers.
A queue error was logged and swallowed: "a dispatch failure … does not un-relay the
row", "recover by replay from events".

Two things in that were not true in the product:

- no replay command exists, so "recover by replay" meant "never";
- the live queue cache (`redis-durable` on Laravel Cloud) does not keep its data on
  disk and can be away. When it refused a push, the row was already marked: the event
  was in `events`, and its consumers were never queued — a customer message without a
  ticket, a list that never moved, with no row anywhere that said so.

It was also the opposite of what the relay's own comment claims (AC-04: "this relay
chooses DUPLICATE, deliberately and permanently"), and of Doc 01 T-03's order: "reads
batches, pushes to the event queues, marks relayed".

## Decision
Per row, three steps that can each be repeated:

1. append the event to `events`, committed on its own. A repeat is refused by the
   primary key `(id, occurred_at)` (A-33: both are copied from the outbox row), and
   the relay reads that refusal as "already written";
2. queue every mapped consumer;
3. mark the row relayed.

A stop, a crash or a refusing queue before step 3 leaves the row in the backlog. The
next pass does all three steps again. ADR 0011's sentence "a dispatch failure does not
un-relay the row" is withdrawn; everything else in ADR 0011 stands.

**Repeats (C-09).** A consumer can be queued twice for one event: each new try of a
refused row queues ALL of the row's consumers again, also those the queue took before.
The relay keeps no memory of "already taken" — a queue cache that fell over can come
back empty, and such a memory would then lose jobs. That is accepted: zero times is
the case nothing could repair, and the map's contract is that a consumer is idempotent
on `event_id` (ADR 0011). The growing rest (below) limits how often it happens.

That contract is not kept equally well everywhere, and this ADR does not claim it is.
Reviewed for this change: the block cascade (`BlockingCascadeConsumer`) was made safe
for two copies at the same moment. Two consumers decide from the CURRENT state and can
decide differently when a copy arrives long after the first: `TicketReopenConsumer`
and the retarget step of `SlaLifecycleConsumer`. They are listed in BUILD-STATUS.

**One relay at a time.** A pass runs under a database lock. A second `outbox:relay`
that starts while one is at work does nothing in that pass, so two relays never queue
the same row twice.

**After the queue cache was away the relay works again by itself.** The relay has no
mechanism of its own for that: every Redis connection of the application ends a client
after a failed call and builds a new one (ADR 0043). Proven with the real
`outbox:relay` and a real Redis that is stopped and started (`OutboxQueueRefusalTest`,
"recovers BY ITSELF"); that test is red when the renewing connection is switched off.

**The lock cannot be held by a dead session for long.** The relay's database session
uses short keepalives, so a network that breaks silently frees the lock in about half a
minute. A relay that finds the lock taken for more than 30 seconds warns and gives no
heartbeat, so `ops:doctor`'s line "event relay" turns to a problem.

**A refused company rests.** After a refusal the rows of that company are not read
again for 1 second, then 2, 5, 15, 30, and at most 60 seconds (the relay's own memory;
a restart begins at 1 second). `relay_attempts` stops counting at 32,767, the largest
number its column holds; the relay goes on.

**Order.** The relay reads rows in UUIDv7 order and so queues consumers in that order.
That is kept: while a row is refused, the LATER rows of the same company are not
relayed — in that pass and in every next one — so no consumer is queued for a later
event of a company before an earlier one. Other companies go on, and the batch is
filled with their rows, so one company's stuck row cannot use up every batch.
(Unchanged and still not promised: the order in which the queue workers RUN the jobs.
A row whose event cannot be written — a poisoned row — holds nobody, as before.)

**Visible.** Each refusal writes an error log line with the outbox id, the event, the
consumer and the attempt number, and adds one to `outbox.relay_attempts`. The row
stays unrelayed, so `ops:doctor`'s line "waiting events" shows it ("N event(s) are
stuck, the oldest for X seconds"). The line "event relay" does NOT: the relay process
is alive and stays green there.

**Stopping.** `outbox:relay` catches SIGTERM/SIGINT, finishes the row it is on and
ends with 0. A row cut in the middle would be safe (it is done again) but would queue
its consumers twice for nothing.

## Consequences
- A queue outage now delays consumers instead of losing them. While it lasts, the
  backlog grows and each company's oldest row is tried again after its rest.
- A consumer that can NEVER be queued (not a queue outage — a broken class) holds its
  company's later events until it is repaired. That is loud by design: before, it was
  silent loss.
- `OutboxChaosTest` "one event, not two": the second pass over a row whose event is
  already written now FINISHES the row. It used to fail on the primary key and leave
  the row unrelayed for ever; the one-event assertion is unchanged.
- Not covered here: a job the queue ACCEPTED and then lost (a restart of the queue
  cache). The row is marked by then. The two sweeps of the same change (customer
  message without a ticket; reply in no lane) repair the two cases that hurt most.
