# ADR 0036 — RG finality wins over FS-04 parking

**Status:** accepted
**Date:** 2026-12-29
**Owner trigger:** repair job "RG routing is final", approved by the advisor session for the owner.
**Touches:** CLAUDE.md N-11; Doc 11 FR-08 step 2, BR-02, FS-04, SEC-06; Doc 08 FR-15, BR-03; Doc 09 FR-13.

## Context

Two rules meet on one ticket.

- Doc 11 FS-04: when the routing engine throws on a ticket, the ticket "parks in the department default queue with
  an error record + alert (never lost, never looping)".
- CLAUDE.md N-11 and Doc 11 BR-02: responsible-gambling (RG) routing is final. Nothing moves a flagged player
  out of the RG queue, except one named person with the RG right.

`RoutingPipeline::park()` followed FS-04 only. It took the company default queue and moved the ticket there. It did
not ask the RG check and did not look at `queues.is_rg`. So one engine error (a Redis fault, a broken strategy, a
failed read) moved an RG ticket to the General queue, where staff without RG training pick it up.

## Decision

**N-11 wins.** FS-04 stays true for every other ticket. `park()` now decides in this order:

1. The ticket is in a queue with `is_rg = true`: it is **not moved**. The queue row decides, not a name and not
   the customer's flag (a cleared flag does not let an error move the ticket).
2. Else the RG check (`RgIntake::detect`) says the ticket is an RG case and the company has an `is_rg` queue: the
   ticket is parked **in the RG queue** (through `RgFinality::forcedQueue` and the one queue writer `PlaceInQueue`).
3. Else the RG check itself fails: a ticket that already has a queue is **not moved**. A ticket with no queue yet
   goes to the default queue so that it is never lost; the audit row carries `rg_check_failed: true` and the error
   log says so in clear words, so the case can be found.
4. Else: the default queue, as before. This includes an RG case in a company with no `is_rg` queue, the same
   answer the normal run gives.

The error record (`parked_error`), the audit row `routing.engine_error_parked` and the error log are written in
every case. The audit row keeps `default_queue_id` and gains `parked_queue_id` (where the ticket really is),
`rg_held` and `rg_check_failed`. The result and the record name the real queue and department.

**The record text names no reason.** A ticket that was not moved to the default shows one sentence, the same for
every such ticket: "Engine error — the ticket was not moved to the default queue."
(`routing.record.engine_error_held`, en + am). The stored text carries no ADR number.

## Alternatives

- *Keep FS-04 as written*: breaks N-11, a fixed rule of the project.
- *Let RG tickets fail without parking*: breaks "never lost"; the error record is how a supervisor finds the ticket.
- *Decide by department or queue name*: names are operator content (Doc 11 BR-04) and can be renamed.

## Consequences

- An RG ticket that hits an engine error stays with the RG team; a supervisor finds it by its error record.
- Proof: `tests/Feature/Routing/RgParkFinalityTest.php`.

## Follow-up (same day, after review)

- **Never looping.** The dispatcher does not try a ticket parked with an error again: it passes it over and goes on
  with the next ticket (how: see "Third follow-up" below). The parked ticket stays in its queue, where people see
  it. This holds for every queue.
- **Queryable.** `App\Domain\Routing\Record\ParkedWithError` is the one way to ask "is this ticket parked with an
  error now": its newest routing decision record ended `parked_error`, and it is still unassigned and open. The state
  clears by itself when a person takes the ticket, when a later routing run writes a newer record, or when the ticket
  leaves the open family.
- The default department is read only when it is needed. "Held" is recorded only after the placement succeeded.
  A deleted queue counts as no queue.

## Second follow-up — the retry and the brake (2026-12-29; decisions of this session, with the lead)

These are technical limits of the code. No document gives the numbers; they are named constants, not settings.

- **The brake** — `QueueDispatcher::PARKED_IN_A_ROW_LIMIT = 3`. After three routing runs in a row that ended in an
  engine error, the dispatcher's run stops. Reason: a fault that hits every ticket for a moment then parks three
  tickets, not the whole waiting set; the rest stay waiting for the next event. The lead named "about 3".
- **The retry** — `App\Domain\Routing\Dispatch\ParkedRetry`, called by the dispatcher at the end of an availability
  run, after the waiting set. `WAIT_MINUTES = 10` (database time), `STREAK_LIMIT = 4` (the first failure and three
  retries; after that the ticket stays for a person), `PER_RUN = 3` (the longest-parked first). Each ticket is taken
  with a row lock that skips a locked row, checked again, and sent through the **normal pipeline** with the trigger
  `availability` and a first step `parked_retry`. It routes by the ticket's own data: the queue and department of its
  newest record that did not end parked, and its conversation's connection — never the default queue it lies in.
  An RG ticket therefore ends in the RG queue (N-11). The brake counts the waiting set and the retries together.
- **Which tickets an event looks at:** the due parked tickets of the whole company, on an availability run of any
  queue. A retry first puts the ticket back in its own place; the agent comes after, on that queue's own event.
- **No schedule.** Doc 11 NFR-02 and `tests/Security/NoPollingLoopTest.php` are untouched. Rejected: a new scheduled
  command (needs a filed amendment), and a third purpose on the P-C3 rescue timers.
- **The limit:** no availability event, no retry. The ticket stays visible in Unassigned.
- **Cost of the extra query** (measured on the test stack, PostgreSQL 17, existing indexes, no cache key): with 2,000
  open unassigned tickets, median 11 ms, p95 17 ms; with 20,000, median 161 ms, p95 219 ms. Doc 11 NFR-02 asks 2 s
  p95 for the reaction. No new index.

## Third follow-up — a parked ticket stays in the waiting set and is passed over (2026-12-29; advisor with the lead)

- **One source for the screen.** A queue's screen and its count are its waiting set. So a ticket parked with an error
  is a member of the waiting set of the queue it lies in: one that already waited **keeps its place** (the oldest
  case first), one that was in no set is added **at the end** (no position rule is run; that step may be the broken
  one). The depth and the customer's wait band count it: it does wait.
- **Order of the writes in `park()`:** placement, audit row, record — and only then the waiting set. A failure of the
  set write is logged and does not hide the record; a later routing run or `routing:rebuild` repairs the set. A
  ticket that parking moved leaves its old queue's set (the dispatcher's stale check also drops it).
- **Never looping, by passing over.** `QueueDispatcher` reads the set in pages (`SCAN_PAGE = 50`, at most
  `SCAN_PAGES = 10` per step), asks `ParkedWithError::among()` which members are parked in this queue now, and
  routes the first one that is not. Nothing is removed on an error, so a fault cannot empty a set. When all 500
  members looked at are parked, the step stops with one error log line: such a queue needs a person.
- **Rebuild** (`routing:rebuild`) needs no change: it puts every open unassigned ticket of a queue in its set.
- **Retry:** when a retry moves the ticket to its own queue, it leaves the set of the queue it lay in.
- **Cost of the pass-over read** (measured, test stack): no parked ticket at the head 0.4 ms; 100 parked at the head
  median 1.7 ms, p95 2.4 ms; 500 (the bound) median 7.2 ms, p95 8.2 ms.
- **A ticket that has a holder is not parked.** `park()` reads the fresh ticket row first. When the error came
  after the assignment was saved, the ticket is not moved, not put in a waiting set and not called parked: the
  record ends `assigned` when this run's own assignment step was saved, and `manual` when the assignee was there
  before the run; the step sentence is `engine_error_has_holder`; no "parked" audit row is written.
- **No live default department.** Nothing is then "parked in the default": a ticket that has a queue is recorded as
  not moved (`engine_error_held`); a ticket with no queue is recorded as not placed (`engine_error_unplaced`). A
  ticket with no queue is in no waiting set: the **Unassigned** view is its only screen.
- **Where a ticket leaves a waiting set:** the pipeline after a saved assignment; the dispatcher after an `assigned`
  or `manual` run and for a stale member (a holder, another queue, closed); `park()` and `ParkedRetry` for the set
  of a queue the ticket no longer lies in. The dispatcher's removal after a run is a second safety: its stale check
  on the next step drops the same member.
- **Nothing sends an alert** for an engine error today: there is the error record, the audit row and the error log.
- **Not in this change:** a small neutral mark "needs a person" on the list row (it names no reason, Doc 08 BR-03).
- **A real SQL error inside a retry.** The retry holds the ticket's row lock, so it routes inside a transaction. There
  the routing run gets its own savepoint: a statement the database refuses is rolled back to it, the transaction is
  healthy again, and `park()` saves the failed try. So the count of tries grows and the ticket stops after its three
  retries. One retry that cannot even be recorded (the store itself is down) is logged, counts for the brake, and
  never ends the run for the other tickets. The normal way (the dispatcher, no transaction open) saves the parked
  record after a real SQL error as it is.
- **Known limits (accepted by the lead):** (i) the look-ahead bound is per step, from where the step stands, so one
  run can look further than 500 members in total; (ii) "at the end" is true at the moment of parking — a ticket
  that arrives later is sorted by the normal score rule, and a ticket whose retry saved an assignment that was then
  rolled back is added again at the end; (iii) when the write to the waiting set fails, the ticket is
  off its queue's screen until a later routing run or `routing:rebuild` — it is logged, and it is in Unassigned.
  (iv) while the store itself cannot save a retry's record, the same longest-parked tickets are looked at on every
  event and the ones behind them wait until it can.
  (v) the round-robin pointer's fast copy is written before its database row; after a failure at that point it can
  name an agent who did not keep the ticket, who is then passed over once. It corrects itself at the next saved
  assignment, and it is the same on the normal way.
- **A rolled-back assignment in the record.** When a retry saved an assignment and was then rolled back, the record
  keeps its "assigned" step; its engine-error step carries the fact `assignment_rolled_back: true`, and the record
  ends `parked_error` with no assignee.
