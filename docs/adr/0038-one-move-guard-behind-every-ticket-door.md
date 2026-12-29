# ADR 0038 — One move guard behind every door that moves a ticket

**Status:** accepted
**Date:** 2026-12-29
**Owner trigger:** job "no door moves a gambling-help ticket", plan approved by the advisor session for the owner.
**Touches:** CLAUDE.md N-11; Doc 11 FR-08 step 2, BR-02, SEC-06, FR-18; Doc 06 FR-09, FR-15, FR-20, FR-22, FR-25;
Doc 12 FR-03; Doc 08 BR-03. Follows ADR 0036.

## Context

Doc 11 BR-02: responsible-gambling (RG) routing is final. No rule, transfer, merge, bulk action or restructure moves
a ticket out of the RG queue. The one exception is an individual manual reassign by RG-permitted staff, audited.

A ticket's queue, department and holder are written by several operations (transfer, assign, merge, the restructure
wizards, the routing engine, spam, group actions). The rule must be one rule, asked in one place, so that a new
operation cannot forget it.

## Decision

1. **One contract, one implementation.** `App\Domain\Tickets\Guards\MoveGuard` is the contract (Tickets domain);
   `App\Domain\Routing\Rg\RgGuard` is the only implementation (Routing domain), bound in `AppServiceProvider`.
   The Tickets domain does not import the Routing domain (the same shape as `AssignmentCapacity`).
2. **Every door names its act** with the `Move` enum and asks `permit()` before it writes. `PlaceInQueue`, the one
   writer of `tickets.queue_id` (T-02), asks too, so no caller can pass it by.
3. **Held.** A ticket is held when it sits in a queue with `is_rg = true`, or when `RgIntake::detect` names it an RG
   case and the company has an `is_rg` queue. The queue row and the RG check decide — never a queue name.
4. **The decision for a held ticket is `RgFinality::mayDivert`** — one rule. Only `Move::StaffAssign` by a person with
   `supervision.reassign` AND `customers.rg_flag.view` passes; that act writes the high-visibility audit entry
   `routing.manual_reassign` (SEC-06). A group action names its own moves (`BulkAssign`, `BulkTransfer`, `BulkEnd`):
   BR-02 excepts only the INDIVIDUAL reassign, so a group action is refused per item for everyone. `Move::Claim`
   (the claim door, and "a reply is a claim") asks the guard too; a claim moves the ticket nowhere and is permitted,
   and a refused claim never loses the reply it came with.
5. **A refusal is neutral.** `TicketNotActionable` carries no reason. The person can see the ticket, so the HTTP doors
   answer `409 operation_refused` with one sentence (en + am) and no other field — a 404 would tell the person a
   ticket on their screen does not exist. A ticket outside the person's scope stays a 404 (C-10). A group action
   records `operation_refused`; a rule action ends `failed`. The answer is the same for every held ticket and names
   no queue and no reason (Doc 08 BR-03).
   **The guard answers last.** Where a door has refusals of its own for every ticket (permission, "is this status
   change allowed"), those come first; the guard is asked before anything is written and its refusal undoes the act
   in the same transaction. A same-state call refuses nothing. A rule action that sets the status to spam asks the
   guard as the staff spam door does.
6. **Three system acts** have one legal caller each: `RoutingRun` and `EngineErrorPark` (RoutingPipeline),
   `QueueReplacement` (ChunkedMover: tickets of a deleted RG queue go to the queue that replaces it).
7. **An architecture test keeps it true.** `tests/Security/MoveGuardSweepTest.php` reads the source: every file that
   writes a ticket's holder, department or merge target is on a pinned list with a reason, and every guarded door
   contains the guard call. A database-level check is a separate, later change (ADR 0039 reserved).

## Rulings built here

Recorded in `docs/ANSWERS-FROM-DOC-AUTHOR.md` ("RULINGS THROUGH THE ADVISOR — the move guard"). Three of them are
**interim** and each is one condition in `RgGuard`, so the owner's answer is a one-line change: merge (the
`Move::Merge` line), `spamOnHeldTicket()` and `bulkEndOnHeldTicket()`.

Further cases are decided separately (owner questions 24 to 26, 28).

## Consequences

- `PlaceInQueue::place()` takes a required fifth argument, the `Move`.
- The supervisor reassign door no longer answers `422 rg_staff_required`; it answers `409 operation_refused`.
- One new error code, `operation_refused` (`ErrorCode::OperationRefused`, title in en + am).
- An RG intake that meets no active `is_rg` queue is written down: record step, audit row `routing.rg_queue_missing`,
  one error log line with a fixed code.
- The delete-department wizard never takes a ticket out of an RG queue that is not deleted: such a ticket keeps its
  queue and gets only the new department (`Move::Restructure` with the same queue is permitted; any other target
  stays refused). The transfer's present holder rule decides the holder (scope Own or All keeps the ticket; Team or
  Dept only if the new department is theirs); a ticket that loses its holder goes back into the waiting set of ITS RG
  queue, not of the target. Tickets lying in the deleted RG queue go to the replacement RG queue whatever department
  they carry; a ticket of another department keeps its department, only its queue is replaced.
  One query serves inventory, count, confirmation and move.
- The wizard always ends for the person: any refusal inside the job writes a stopped state, and the page shows one
  general sentence (en + am) for a stop it does not know.
- No new dependency. No setting and no permission key was added. One audit action key: `routing.rg_queue_missing`.
