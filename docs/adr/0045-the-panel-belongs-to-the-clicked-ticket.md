# ADR 0045 — The panel belongs to the clicked ticket

**Status:** accepted
**Date:** 2026-12-30
**Owner trigger:** job "two live tickets in one chat", approved by the advisor session for the owner.
**Touches:** Doc 06 FR-21; Doc 07 FR-01, FR-15, FR-21, FR-23, FR-31, EC-06; CLAUDE.md C-10, N-11.

## Context

Doc 06 FR-21 lets an agent split a ticket: one chat can hold up to three linked live tickets. Doc 07 FR-01
shows ONE ticket beside the chat (the "Ticket" tab), FR-15 lets an address name a ticket (`/inbox/t/{ticket}`), FR-23
speaks of "the current ticket". No document says which of several live tickets the current one is. The page took
the newest live ticket of the chat, and the status door did the same. So with ticket A clicked in the list, the panel
could show B, and "resolve" could close B.

## Decision

1. **The panel belongs to the ticket the chat was opened by** — a row, the bell, a search hit, an address. Its buttons,
   the keys (E, S, …), the ⌘K text and "Send and resolve" are about that ticket. Opened without a ticket: the newest
   live ticket of that moment.
2. **It stays there.** When the ticket is closed, by this agent or by another person, the panel keeps showing it. It does
   not jump to another ticket under the agent's hand. Only a ticket that BEGINS after that takes its place, because then
   the customer has come back and there is new work; the lit row goes with it. "After" is read from the times the
   database gave (C-11), not from the order in which the page heard of it.
3. **The status door takes an optional `ticket_id`** (`/inbox/thread/{conversation}/transition`, and the `then` half of
   `/reply`). It must be a ticket of this chat and inside the person's scope. Every other id gets the one 404 of C-10,
   with one log line. Without it the door takes the newest live ticket of the chat inside the person's scope.
   For "send and set status" the reply goes out first (FR-21), so an id that cannot be found leaves the reply sent and
   reports the status change as refused, on the first answer and on a repeat of the same send.
4. **A waiting reply keeps its ticket.** The ticket is stored with the send on the device; the retry button of a refused
   status change asks for the same ticket, also when the panel has moved on. Two refused changes for two tickets are
   two lines, and a line about a ticket that is not in the panel carries its number.
5. **What belongs to the chat stays with the chat**: the reply itself and the banner above the reply box.
6. **A plain reply follows the same rule** (2026-12-30): the claim that comes with it (Doc 06 FR-05) and the question about
   a resolved ticket (Doc 06 EC-08) are about the ticket on the page, else the newest live one, inside the person's scope.
   The question is asked only when no ticket of the chat is live; otherwise the reply is sent, and nothing is said about
   a ticket the person cannot see (C-10).
   Only a live ticket is claimed. So with a resolved or closed ticket on the page and another live one in the chat, a
   plain reply claims neither. A resolved ticket that the agent opens again with the reply is live, and is claimed.

## Consequences

- The panel shows the ticket's number already; no new text is needed.
- Every check of the status change (permission, reason, legal step) is asked for the named ticket. N-11 is not touched: a
  status change moves no ticket out of its queue, and it asks what it asked before (ADR 0038).
- The door reads the scope from the tickets themselves, as the panel does: the list row of a new ticket is written later.
- A page from before this change sends no `ticket_id`: it acts on the newest live ticket, as it did.

## Rejected

- *The panel follows the newest live ticket and the list marks that one:* the agent clicked something else.
- *One panel per live ticket:* no document asks for it.
