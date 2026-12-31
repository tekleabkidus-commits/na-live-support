# 0081 — A text can carry what the customer presses

## Status
Accepted — 2027-01-01. Adds to the outbound payload of Doc 04 without changing what is there. No dependency, no setting, no table.

## Context
Doc 05 FR-27 wants a menu keyboard, inline buttons and link buttons. The payload of Doc 04 has a list `buttons {text, value}`,
but nothing filled it: `LaneWorker` handed over the body of a text and nothing else, and no adapter drew anything. The adapter
contract of Doc 04 is frozen in its meaning.

## Decision
1. **What can be pressed is stored with the message**, in `channel_meta.buttons` and `channel_meta.keyboard`, by the one who
   composes it. `DeliverablePayload::textWithMeta()` reads it back at the send. So a second try sends the same buttons, and no new
   way out of the platform exists beside the lanes (FR-12).
2. **Two additions to the payload**, both optional:
   - a button may have a `url` instead of a value; it opens a page;
   - `keyboard`: rows of texts that stay under the chat's text field. A press comes back as a typed message.
   A payload without them is byte for byte what it was. An adapter that knows none of it ignores it. Something of a wrong shape is
   left out, and the text still goes.
3. **The Telegram adapter draws them** (`reply_markup`), only in the bot's own chat (T-01 `supports_buttons: direct_only`).
   On behalf of a business account nothing is drawn: there the choices are numbers in the text (Doc 04 FR-09), written by the composer.
4. **The data of a button is signed at the send, not at compose time** (T-05). Its 15 minutes start when the customer gets it, also
   when the message waited in the lane. The value of a choice is `~n`, the n-th choice of that very message; what it means
   stands in our own row (SEC-05). A score button carries the survey's own token instead (ADR 0082). Data over 64 bytes is not sent.

## Consequences
- The conformance suite of Doc 04 is unchanged and green for every adapter.
- One use of a button is counted for the chat and the message together: two messages of one second hold the same data.
- The inbox gets none of these fields: `ThreadController` leaves them out.
- Buttons on a photo or a file are not built; nothing needs them yet.

## Alternatives rejected
- **A payload kind of its own for a menu:** every adapter would have to know it, or refuse it. That changes the contract.
- **The bot calls Telegram itself, beside the lane:** no rate limit, no order, no retry, no delivery state (Doc 04 FR-12/FR-15).
- **Signed data in the database:** it would be old before a waiting message leaves.
