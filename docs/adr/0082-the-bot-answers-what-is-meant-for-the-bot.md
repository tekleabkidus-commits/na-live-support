# 0082 — The bot answers what is meant for the bot

## Status
Accepted — 2027-01-01. Replaces the Telegram half of ADR 0035 (no survey on Telegram). Builds on ADR 0081. One value more is allowed in
the check of `customers.language_source`.

## Context
`/status` was a customer message like any other: it opened a ticket, or opened a solved one again. The pieces behind the
commands, the menu, the forms and the templates existed and had no caller. A valid button press was written to the log.

## Decision
1. **One mark says "the bot has this one".** The channel's hook (`CustomerMessageHooks`) decides in the transaction that saves
   the message, before anybody hears of it, and writes `channel_meta.self_service`. The consumers of `message.received` read it: no
   ticket is opened or opened again, no reply clock starts, no rule runs, the AI takes no turn. The message stays in the thread.
   - `words`: the customer's own words: an answer in a form, a comment, a message that gets the redirect. They are still read for gambling harm, and only
     that route is carried out (Doc 09 FR-13, "even mid-form").
   - `for_staff`: `/human`, and "talk to a person" on the menu. Reply clocks and rules see it, because now somebody waits for a person.
   No channel name stands in this code (N-20): a channel registers its turn with `SelfService`.
2. **`BotTurnConsumer` answers**, once and in order: the answer and the mark `done` are one transaction under the lock of the
   chat, and the first job answers what came before its message too. A lost job is brought back by `TicketlessSweep`.
3. **What the bot offered stands on its own message** (`channel_meta.bot`): the choices, the open form question, the survey. A typed
   "2" is the second choice only while that message is the newest from our side. After an agent wrote, "2" is an answer to the agent.
4. **Commands are for the bot's own chat** (FR-25 "direct mode"). On a business account the customer writes to a person: there only `/menu`
   is taken, when a menu is published, and the answers to what the bot asked. Nothing is sent there unasked.
5. **A command is always answered; nothing else is said that the company did not switch on** (ADR 0080). `/start` greets with the company's
   text, else with the assistant's own greeting where it is on (Doc 09 FR-19a), else with the shipped one. With the redirect off, a message to a
   business-only bot goes to the team as before, because silence is a dead end (BR-06). A text with a variable that nobody knows is not used;
   the next language of C-08 is.
6. **One text when a person takes over.** `WordsHandoff` lets the channel word it: `handoff`, or `off_hours` while the team is
   closed, else the platform's text. Never two.
7. **`/human`** is the event `telegram.handoff_requested`, now version 2 with the message and the form. Its consumer opens the ended
   ticket again (Doc 06 BR-05), or has Doc 09's handoff make one; with an open ticket the customer hears its number. A finished form
   goes the same way, but is new work: it opens no old ticket.
8. **The survey on Telegram** (Doc 12 FR-25). `TelegramAdapter` takes scores, and words the question itself (`WordsSurvey`). **Publishing the text
   `resolved_csat` is the switch** (ADR 0080): a bot where it is off asks nobody, and the reason is `channel_does_not_ask`. The same answer is given for a
   blocked customer, a closed 24-hour window and an account that may not send, before the survey is stored, so no cooldown starts.
   - A score button holds `csat:{token}:{score}` and no 15-minute signature: a survey may be answered for 72 hours, and changed for
     one hour. The token is the survey's secret (SEC-05), and it must belong to the chat that pressed.
   - A comment is only what the customer writes as a *reply* to the thank-you. Any other text can be the next problem.

## Consequences
- With no menu and no texts an ordinary message behaves as it did before; a test holds that for every mode of a bot.
- `window_guidance` is read by the agent in the closed composer. Nothing can be sent to the customer in that state (FR-23, §14).
- An answer of the bot has the author `system`: it stops no reply clock and counts as no answer of the team.
- A pressed inline button leaves no line in the thread; its answer does.
- An article is title and summary. The link "read more" is left out until a customer page answers at that address (Doc 10 FR-16).

## Alternatives rejected
- **To look for commands in each consumer:** five places that must agree, and the first to run could be the wrong one.
- **State in the cache ("waits for a number"):** it is lost with the cache, and nobody ends it when an agent writes in between.
- **A setting for the survey:** `behavior.csat` belongs to the widget and no code reads it. A text that must be written first is a clear yes.
- **Commands on a business account too:** the customer sees a private chat with a person, not a bot. FR-25 gives them to direct mode.
