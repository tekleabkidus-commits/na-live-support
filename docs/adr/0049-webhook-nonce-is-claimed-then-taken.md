# 0049 — A webhook nonce is claimed first and spent when the message is taken

## Status
Accepted — through the advisor session, 2026-12-30. Refines the step-11 rulings of Doc 02 (decision 1: `SET NX EX` on
`redis-volatile`, single use; recorded in `ReplayGuard` and beside A-1 in ANSWERS-FROM-DOC-AUTHOR.md).
Adds no dependency.

## Context
Doc 02 FR-24 asks for a replay window of at most 5 minutes. The step-11 ruling makes each nonce spendable once, with one
atomic `SET NX EX`. "Spent" has to mean that the message was taken: a gateway that hears "replay ignored" (202) does not
send the message again.

## Decision
Two steps instead of one mark, on the same key:

1. **Claim.** `SET NX EX 60`, still one atomic command: of two requests with the same nonce one goes on. 60 seconds is
   longer than a request can last (Octane: 30).
2. **Taken.** When the door has answered below 500, the key says "taken" for the whole window of 300 seconds. When it
   answered 500 or more, or threw, the claim is given back. The claim of a process that died ends by itself.

What a repeat hears:

| state of the nonce | signed door | secret-URL door |
|---|---|---|
| taken | 403 (as before) | 202 `replay: ignored` (as before) |
| claimed | 503 with `Retry-After: 60` | the same |

503, because no document names an answer for this state (AC-07's 403 is for a wrong secret, A-1's for an unreachable
cache) and many gateways repeat on 5xx only. The body is the one every refusal has. Only a caller whose secret or
signature was right can see the difference.

## Consequences
- The mark can fail after the message was taken. The gateway still hears "accepted", the metric
  `webhook.replay_mark_not_written` counts it, and after the claim has ended the same message could be taken again. Both
  handlers bear that: a delivery report applies once (`DlrIngestionTest`), a STOP writes one opt-out
  (`WebhookTakenOnceTest`).
- A-1 stands: when the cache cannot be reached at the start, the door refuses with 403.
- The secret-header door (Telegram) uses no nonce and is not touched (`WebhookHmacTest`, the outage case).
