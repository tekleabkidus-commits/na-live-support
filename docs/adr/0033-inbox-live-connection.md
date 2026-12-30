# ADR 0033 — The inbox live connection: one per person, and closed when rights change

**Status:** accepted
**Date:** 2026-12-28
**Owner trigger:** "the agent inbox does not update by itself" and the owner's approval of the three missing
server parts with six extra points (2026-12-28).
**Touches:** Doc 07 FR-04, FR-29, T-02, T-03, T-07, SEC-01, EC-08; Doc 04 FR-25; Doc 03 FR-07; Doc 02 FR-12.

## Decision

1. **No new package.** The page speaks the small part of the Pusher protocol it needs
   (`liveSocket.ts`), as the widget already does (ADR 0020). Laravel Echo and pusher-js would be two new
   packages, and they do not share one connection between tabs.
2. **One connection per person per browser.** The browser's own Web Lock picks one tab; that tab gives every
   message to the others over BroadcastChannel (`liveFeed.ts`). When it closes, the next tab takes over.
   A browser without Web Locks gets one connection per tab.
3. **The address and key come with the page** (`realtime` prop, from the server's settings), not from the build.
4. **The signals carry ids only.** `conversation.{id}` says "something changed here"; the page then asks the
   normal, checked thread route. A note's signal is never sent to a visitor channel (N-04).
5. **Rights change = three steps, in this order:** save, clear the rights cache, close the connections
   (`LiveConnections`, `CloseLiveConnections`; always queued, 25 people per job).
6. **Two protections, because one can fail silently.** Reverb 1.11.0 reads the user id of every channel
   connection when it closes one person's. One connection without it gives a 500 for everybody, and with several
   Reverb servers it answers 200 before the others have tried. So:
   - every staff and visitor connection carries a user id (`NamedConnectionBroadcaster`; the widget's
     public settings channel sends the fixed word `visitor`);
   - the page also gets `access.changed` on the person's own channel, hangs up at once and asks for
     every channel again;
   - a session of the person ending (a sign-in too many, a sign-out elsewhere) sends the same signal with
     `reason: session_ended`. No right changed, so the page only asks the server to sign its own channel once
     more. A clear yes within 5 seconds and it goes on; anything else and it hangs up. (Changed 2026-12-28: before,
     every page hung up. The signal is queued, so the page whose own sign-in pushed out the oldest session went
     read-only seconds after it opened). Every new try of a refused close repeats the same reason;
   - when it does hang up, that does not mean "a right was lost". The page
     empties its list only when its channel names changed (they are made from the ticket rights); otherwise it
     refreshes quietly, and changes that wait for the 5-second batch stay;
   - a refused close is tried 5 times in about 86 seconds, is logged, and ends in `failed_jobs`;
   - every minute `auth:close-ended-connections` cuts whoever has no session left.

## Deviation from Doc 07 FR-29 — read this one

FR-29 says "socket loss → read-only". Here a short loss is read-only, exactly as written: pill, random
delay, sync, then live again. But when the network works and **only** the WebSocket server stays away, the
amber pill stays and the page goes back to work, asking `/inbox/sync` every 20 seconds. Otherwise a stopped
WebSocket service would stop all agents from answering customers. Without any network it stays read-only.

## Known limits

- Anybody who knows the public key (it is in every widget page) can open a connection without a name and make
  the closes fail while it is open. The second signal, the repeats and the sweep cover this. A page
  changed on purpose by its own user could ignore the signal and keep listening until a close works. It would
  still get the rows of the lists it had open: customer name and the first words of the last message.
- A widget page opened before this version has no name until it is reloaded.
- An agent who may see only their own tickets, and loses one, stays on that conversation's channel until the
  page asks again. The page asks on the next signal and gets a 404; until then it can hear ids only.
- The rights cache lives 10 seconds (Doc 03 FR-07). It is cleared twice, before and inside the job.
- Each browser and each computer of one person is one connection. The plan has 100, and website visitors
  use the same 100.
