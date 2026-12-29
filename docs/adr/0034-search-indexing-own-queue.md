# ADR 0034 — Search indexing gets its own queue

**Status:** accepted
**Date:** 2026-12-28
**Owner trigger:** "find the real cause" of the unstable test *inbox without a live connection*.
**Touches:** Doc 07 T-01, T-04, FS-03; Doc 08 T-04; Doc 10 FR-17; Doc 18 FR-04, FR-16.

## Context

`ListProjectorConsumer` puts new tickets into the inbox lists. It runs on the `automation` queue, one job after
another. The search indexers ran there too, and each of their jobs waits for the search server. Measured on the
test stack: 23 ms for a list update, 432 ms for an index job, one index job per message. After a burst of 40 messages a
new ticket waited longer than 20 seconds before any agent could see it.

Doc 18 asks for one worker pool per kind of work so that one cannot starve another. Here one did.

## Decision

1. A `search` queue with its own supervisor. `IndexSearchDocuments`, `CustomerSearchIndexer` and
   `KbSearchIndexer` run there, and nothing else does.
2. **One process**, in every environment: a second one could store an older copy of the same row last.
3. The ticket indexer sets an index up only when its settings are missing or different, not on every job.

## Alternatives

- *More `automation` processes*: the next burst fills them too, and every company shares them.
- *Not waiting for the search server*: a refused document would then be lost without a trace (FS-03 wants a retry).
- *An existing queue* (`reports`, `ai-background`): a long export would hold up search, or the reverse.

## Consequences

- One more PHP process (up to 128 MB) wherever Horizon runs.
- Under a burst, search results come later than the lists. The lists no longer wait.
- Index jobs already waiting on `automation` during the deploy still run there; nothing is lost.
- Proof: `ListProjectorTest` (which queue), `StackSmokeTest` (the supervisor runs), `InboxSearchScopeTest` (one task per change).
