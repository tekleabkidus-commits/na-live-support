# 0065 — The reports derive an object again instead of adding events up

## Status
Accepted — decided in session 15 (P15-1 to P15-6), 2027-01-01. Departs from the letter of Doc 15 T-02, keeps what it asks for.
Adds no dependency. Eight tables of its own, an index each on `events` and `sla_instance_stages`.

## Context
Doc 15 T-02 describes buckets that are added to with each event, with the ids of the events already counted kept in Redis
and in a table, so that one that comes twice counts once. The same document asks for more than that: late events, a spam mark
that is taken back after six days, merges that are undone, tags that change, and a store that can be rebuilt. Each of them
means taking something out of a bucket again, and an id says only that something was added, not what.

## Decision
1. **An event says where to look, never how much to add.** `ReportTouchConsumer` writes down which objects it touched
   (`report_touches`: a ticket, a message, a chat on one day …). Naming an object twice is naming it once.
2. **The projector reads the object as it is now** and replaces all facts it stands for (`report_facts`, one row for each thing that is
   counted, with its department, queue, team and person at that time). Rows that did not change stay, so a repeated event writes nothing.
3. **Touched hours are built again from the facts**, whole; then their days and closed months (`reports_aggregates`). A
   number is always a sum of stored rows, and the list behind it is made of the same facts (BR-06).
4. **One run at a time for each company**, held by a lock that ends with its transaction.
5. **Median and p90** come from a map of value to count in each bucket, so they are exact over any range.

## Consequences
- Events that come twice, late or in any order end in the same numbers (AC-06). There is no list of ids that could be lost.
- **Whoever changes a counted object must say so with an event**, also where the change is an answer to another event. One
  event goes to several workers at once, so the reports may look before the other listener has written. Hence
  `sla.stage.changed` and `sms.receipt.noted`. The nightly check raises no alarm over an object that an event of the last hour names:
  it has it counted again and looks at it another night.
- A rebuild is the ordinary work, started by hand (`reports:rebuild`); the nightly check compares the store with the same derivation.
- **It costs more for each event** than an addition. Measured on the development machine: 75 tickets, 250 messages or 80 AI
  decisions a second in one company with 92 days of history. Companies can be counted side by side, one worker each; today there is one worker.
- **Row security hides the history index from the application.** PostgreSQL uses an index on `payload->>'ticket_id'` only when
  the function in it is marked as leakproof, and `->>` is not. The index `events_ticket_history` therefore helps the
  platform's own connection alone. The application reads one ticket's events from the day the ticket was opened on, through
  the index on company and time. That is short for the tickets of a working day and long for old ones, so the first filling
  of a company with a long history takes its time. The way out is a column with the ticket's id on `events`; the table is
  hot, so that belongs to a release of its own.

## Alternatives rejected
- **Adding up, with the event ids kept** (T-02 as written): needs a second event for everything that is taken back, and an id
  that is lost counts twice for ever.
- **Counting from the events when a page is opened:** exact, and too slow for thirteen months (NFR-01).
