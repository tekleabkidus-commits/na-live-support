# ADR 0025 — A message is never sent twice; long text is split; a failed reply can be retried

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** owner ruling 2026-12-27: "Run SendingReconciler automatically. Follow Doc 04,
and never send a customer the same message twice. Split long text with MessageSplitter, in the
right order, following Docs 04 and 05."

## Context

- A worker killed inside a send leaves the row in `sending`; its conversation then waited for
  ever. `SendingReconciler` existed, nothing ran it, and it always sent again under the same
  idempotency key (Doc 04 T-03). **Telegram's `sendMessage` has no idempotency key**, so for
  Telegram "send again" can be a second copy.
- The same doubt exists without a crash: a request that left and got no answer was `network_error`,
  which is retried up to five times.
- cURL repeats a request on its own when a reused connection closes without an answer. Observed
  against a real socket: one call, two requests.
- Text over 4,096 characters failed. `MessageSplitter` existed and nothing called it.
- FR-13's manual retry existed as a state-machine edge only. No route, no button.

## Decision

1. **`lanes:work` runs the reconciler**, at start and every 10 seconds, while it holds the
   tenant's lane lock. A row is touched only after 60 seconds in `sending`; a live send ends
   within 30.
2. **What it decides.** An external id is recorded → `sent`. No id, and the adapter carries the
   marker `DedupesSends` and the row has a key → retry under the same key, as before. Otherwise →
   `failed_final` with the new reason `delivery_unknown`. Telegram and webchat do not carry the
   marker. The message is not lost: it stays in the thread, marked, for a person to decide.
3. **A lost answer is not a network error.** `TelegramTransportError::$mayHaveArrived` is false only
   when cURL's own numbers prove the request was never written. Then `network_error`, retried.
   Otherwise `delivery_unknown`, not retried.
4. **Every message goes out on a new connection**, so cURL has nothing to repeat on.
5. **A state change is compare-and-set.** If another process moved the row, the transition is
   refused instead of overwriting it.
6. **Splitting happens at compose, behind an optional adapter interface** `SplitsLongText`
   (N-20: no channel name in domain code). One row per part, one transaction, one push of all
   parts, `channel_meta.split = {id, index, total}`. Part 1 keeps the caller's key; each later part
   gets its own derived key. Length is counted as Telegram counts it (UTF-16). The annotation is
   an i18n key in the language of the text.
7. **A part never overtakes an earlier part** (Doc 05 EC-09). While an earlier part is
   `failed_final` the lane holds, at most FR-15's 10 minutes; then the later parts leave the lane,
   still `queued`, and newer replies go.
8. **Manual retry**: `POST /inbox/thread/{conversation}/messages/{message}/retry`,
   `tickets.reply`, audited as `conversation.message_retried`. The same row goes back with a fresh
   set of attempts, followed by the later parts still waiting. For `delivery_unknown` the
   bubble warns the agent before the button.

`delivery_unknown` is an addition to the frozen reason table, made with its conformance row and
i18n entries in the same change (the A-20 way).

## Kept as the documents say

- **HTTP 5xx from Telegram stays retryable** (Doc 05 FR-18, AC-05). An answer with an error code
  says "not sent". A gateway in front of Telegram could in theory answer 5xx after a delivery.
  Changing this needs an owner ruling, because it changes the document.

## Alternatives

- *Always retry (T-03 as written)*: breaks the owner's ruling on Telegram.
- *Mark `sent` when in doubt*: hides a message the customer may never have received.
- *Split inside the adapter's send*: a crash between parts could not be told apart, and EC-09's
  "retry resumes from the failed part" needs one row per part.

## Consequences

- After a crash or a lost answer an agent sees a failed reply that may have arrived. That is the
  price of never sending twice automatically.
- Each send costs one extra connection set-up.
- A split reply is several messages in the thread and in message counts.
- Proof: `LostAnswerTest`, `SplitTextLaneTest`, `LaneRoundtripTest`, `LaneSupervisorTest`,
  `NodeKillReplayDrillTest`.
