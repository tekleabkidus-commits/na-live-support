# ADR 0022 — Every outbound act says which line it leaves on

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** the Telegram-only MVP launch session, fixes 1 and 2

## Context

A Telegram act needs two facts the conversation holds: which bot (Doc 05 FR-02, one token
per bot) and, in business mode, which business connection (FR-16). `LaneWorker` built its
`OutboundMessage` without `channelMeta`, and edit, delete and typing resolved their token
from an empty array. Every live Telegram reply therefore ended `credentials_unavailable`.
No test saw it: the adapter suite handed the adapter its metadata directly, the lane suite
used a fake adapter.

Behind it sat a second gap: nothing ever wrote `conversations.business_connection_id`.
The column's migration left it to Doc 05, and Doc 05 only read it.

## Decision

1. **`ChannelContext::for($conversation)`** is the one place that turns a conversation into
   `channelMeta` (`bot_id` from `channel_ref_id`, `business_connection_id`). Send, edit,
   delete and typing all use it. It carries the values for every channel and asks no
   channel's name (N-20); an adapter that needs neither ignores them.
2. **`SupportsEdit`, `SupportsDelete` and `SupportsTyping` gain a trailing optional
   `array $channelMeta = []`.** The four frozen members of `ChannelAdapter` (Doc 04 FR-08)
   are untouched.
3. **The inbound persister records the connection** when the normalized message carries a
   `connection_id` key. The latest line wins, so a customer is answered where they last
   wrote, and an account that reconnects under a new id keeps working.
4. **A business message is deleted with `deleteBusinessMessages`.** Bot API `deleteMessage`
   takes no connection.

## Consequences

- With the connection recorded, the 24-hour reply-window logic of Doc 05 FR-17 now acts on
  live business conversations. Before, it saw none.
- A customer who writes to one hybrid bot both directly and through the business account
  has one conversation here, because it is keyed on the chat id. Replies follow the line
  used last. Doc 05 FR-11/EC-04 describe two conversations; that gap is older than this
  ADR and is listed in BUILD-STATUS.
- Proof: `tests/Feature/Telegram/LaneRoundtripTest.php` (red 6/6 on the code before it).
