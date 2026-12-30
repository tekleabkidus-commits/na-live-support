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

1. **Order of the locks:** the two profiles (by id), then the chats, then the tickets; the plan is made after that.
   The door of an incoming message locks the profile before the chat too. All locks are `FOR NO KEY UPDATE`: a new
   ticket or a note looks at the profile or the chat through a foreign key and does not wait for this lock.
2. **Limits**, set for this transaction only: 2 s for a lock, 5 s for a statement, 5 s for the whole. A chat of these
   two people never waits longer than that. The 5 s stay well below the 10 s that the inbox catch-up (`SyncReader`)
   leaves for events that are saved late; who wants to raise the one must look at the other.
   For a ticket the merge waits half a second only. Some acts change a ticket first and then its chat, the other way
   round than the merge. PostgreSQL looks for a deadlock after one second and ends one of the two; the merge gives way
   before that, so the other person's act goes on and the merge can be started again.
3. **A deadlock is tried again**, three times in all. The same holds for an RG flag and its clear, for an incoming
   message and for the offline form of the widget, each when it is a transaction of its own.
4. **A lost answer.** A connection can break after the database has saved the merge and before it could say so. The
   program then connects again, waits for the profiles and looks for the merge's own record. It is there: the merge
   is done. It is not there: nothing is saved. It cannot look: the first error goes on as it is, and nobody claims
   anything.
5. **The sentence.** When the merge got no lock, no time or no connection, the staff member reads "Nothing was changed.
   Please try again." (409, with the trace id as the incident reference of §9). An error of the data itself is not
   answered with "try again"; it stays an error, and nothing is saved either.
6. **After the merge is saved, nothing turns it into an error.** The counters of the surviving profile are computed then
   (the consumer of `customer.merged` computes them again), and the progress messages are sent then.

7. **The undo of a merge and an unlink are done in the same way** (2026-12-30): the same class (`ProfileTransaction`) takes
   the profiles, the chats and the tickets in the order of point 1, sets the limits of point 2, tries again after a
   deadlock, looks after a lost answer (the undo: the mark on the merge's record; the unlink: the new profile) and gives
   the sentence of point 5. What they check and what they move is read under these locks. An unlink belongs to the
   profile that the page showed: a second click finds the identity gone from there and is refused. A message that
   makes a new chat asks, after it has waited for the profile, whose account it is now; a message in a known chat locks
   the chat first and names the profile that has it then.

## What it costs

- **Progress per chunk (T-03, NFR-02) says nothing useful any more.** The messages are still sent, but a transaction
  shows nothing before its end, so they all leave after it. Measured once with a script on an idle machine: 500 chats + 500 tickets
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
