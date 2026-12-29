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

**The text staff read is neutral.** Doc 08 BR-03: staff without the RG right must not learn from a text that a
player is flagged. A held ticket's record step shows "Engine error — the ticket is kept in the queue fixed for it."
(`routing.record.engine_error_held`, en + am). The RG fact is in the audit row only.

## Alternatives

- *Keep FS-04 as written*: breaks N-11, a fixed rule of the project.
- *Let RG tickets fail without parking*: breaks "never lost"; the error record is how a supervisor finds the ticket.
- *Decide by department or queue name*: names are operator content (Doc 11 BR-04) and can be renamed.

## Consequences

- An RG ticket that hits an engine error stays with the RG team; a supervisor finds it by its error record.
- Proof: `tests/Feature/Routing/RgParkFinalityTest.php`.
