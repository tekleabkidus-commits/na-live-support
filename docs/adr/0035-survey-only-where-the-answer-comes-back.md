# ADR 0035 — The satisfaction survey goes out only where the answer can come back

**Status:** accepted; for Telegram replaced by ADR 0082 (the survey is built there, 2027-01-01)
**Date:** 2026-12-29
**Owner trigger:** repair job of 2026-12-28, given and approved by the "main" session in the owner's name.
**Touches:** Doc 12 FR-24, FR-25, T-08, EC-11, US-07, AC-08; Doc 09 FR-09; Doc 15 BR-05.

## Context

On Telegram the customer got the question "How was your support experience? 1 to 5" as plain text. Doc 12 T-08
asks for buttons (direct bot) or numbered text (business account). Neither was built: the lane does
not hand the scores to the adapter, the adapter draws no buttons, a button press is only logged, and a typed
number is a normal message. So "5" was not recorded, and it **reopened the ticket**.

## Decision

1. A new empty adapter interface, `TakesSurveyScore` (the shape of ADR 0025's `DedupesSends`). It says: on this
   channel the customer can answer, and the answer reaches `ResponseIngest`.
2. `SurveyArmer` sends nothing without it: no survey row, no `csat.sent`, no message, and no cooldown.
   The reason is `channel_cannot_score`.
3. `WebchatAdapter` carries it. `TelegramAdapter` does not. No channel name appears in domain code (N-20).

## Consequences

- **FR-25 on Telegram is NOT BUILT.** This decision stops the harm; it does not deliver the feature.
- While only Telegram is live, no satisfaction score exists at all. The CSAT and CSAT(AI) numbers of Doc 15 stay empty.
- To build it: carry the scores through the lane, draw the buttons (direct) or the numbered text (business), read the
  button press and the typed number, then add the marker to `TelegramAdapter` in the same change.

## Alternatives

- *Build FR-25 for Telegram now:* the right end state, but a feature, not a repair. It needs its own job.
- *A new field in `Capabilities`:* touches every adapter and the frozen contract for one yes/no.
- *Turn surveys off by setting:* `behavior.csat` is not read by any code, and it would also silence the website chat.
