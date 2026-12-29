# ADR 0044 — Doc 08 FS-02's promise over T-03's means: the merge is one transaction

**Status:** accepted
**Date:** 2026-12-29
**Owner trigger:** repair job "the merge as one transaction (way A)", decided by the advisor session for the owner.
**Touches:** Doc 08 FR-11 to FR-15, NFR-02, T-03, T-08, FS-02, §9; Doc 04 FR-10; CLAUDE.md C-06.

## Context

Doc 08 says two things about a merge of two customer profiles.

- FS-02, the promise: "the pair is never left half-merged".
- T-03, the means: chunked re-pointing "inside a saga with compensation": every chunk is saved by itself, and when
  something fails, the program puts the saved chunks back.

The means cannot keep the promise in every case. The program that puts things back is the program that may be gone:
when the process is killed, nobody runs the compensation. And while a saga runs, everybody else can see, and write
to, a pair that is half moved.

## Decision

**The promise wins.** A merge is ONE database transaction. PostgreSQL takes all of it back when anything fails, also
when the process dies or the connection is lost. There is no compensation any more.

1. **Order of the locks**, the same in the merge and in the door of an incoming message: the two profiles (by id,
   `FOR NO KEY UPDATE`), then the chats (`FOR UPDATE`), then the tickets. The plan is made after the locks, so
   nothing arrives between the plan and the move.
2. **Limits**, set for this transaction only: 2 s for a lock, 5 s for a statement, 5 s for the whole. A chat of these
   two people never waits longer than that. The 5 s stay well below the 10 s that the inbox catch-up (`SyncReader`)
   leaves for events that are saved late; who wants to raise the one must look at the other.
3. **A deadlock is tried again**, three times in all. The same holds for the undo, for an RG flag and its clear, for an
   incoming message and for the offline form of the widget: they lock the same rows.
4. **A lost answer.** A connection can break after the database has saved the merge and before it could say so. The
   program then connects again, waits for the profiles and looks for the merge's own record. It is there: the merge
   is done. It is not there: the staff member reads "Nothing was changed. Please try again." (409, with the trace id
   as the incident reference of §9). It cannot look: the first error goes on as it is, and nobody claims anything.
5. **The counters** of the surviving profile are computed after the merge is saved. A failure there does not turn a
   saved merge into an error; the consumer of `customer.merged` computes them again.

## What it costs

- **Progress per chunk (T-03, NFR-02) says nothing useful any more.** The messages are still sent, but a transaction
  shows nothing before its end, so they all leave after it. Measured on an idle machine: 500 chats + 500 tickets
  36 ms, 3,000 + 3,000 157 ms, 10,000 + 10,000 517 ms. There is no time in which a progress bar could be read. The
  step drawer of §9 is not built.
- **The audit entry `customer.merge_compensated` is gone** and is removed from the audit registry. A merge that
  failed leaves no trace in the database, because nothing happened there; the error is in the log. A merge, an undo
  and an unlink have their audit entries as before.
- **A person's new message can wait** for the time the merge needs, at most 5 s. It is not lost and not sent twice.
- **A merge that needs more than 5 s is refused as a whole.** On the measured numbers that is far above the 10,000
  messages and 500 tickets of NFR-02, because messages stay with their chat and are not touched.

## Not chosen

- **Keep the saga and repair it from a job after a crash.** Between the crash and the job the pair is half merged.
- **A sign on the profile, "is being merged", that every writer must respect.** Every present and future writer would
  have to know it. The database's own locks reach all of them.
