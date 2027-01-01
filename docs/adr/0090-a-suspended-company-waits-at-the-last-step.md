# 0090 — A suspended company is stopped at the last step of every way out

## Status
Accepted — 2027-01-01. Adds no dependency, no setting and no table.

## Context
Doc 01 FR-05 and US-02: a suspended company sends nothing, loses nothing, and goes on after the reactivation. Nothing could
suspend a company, so it was never seen that only its web pages and schedules stopped. A reply already in a round, an SMS
already queued, a webhook of an automation rule and the AI answer went out.

## Decision
1. **One question, `OutboundGate::isOpen()`, asked at the last step of each way out:** before each chat in the reply lanes (one
   place for every channel, so N-20 holds), before an SMS leaves and when a held one is released, before an automation webhook,
   before and after each AI call, before a number moves on a waiting visitor's screen. It reads the company's row each time.
2. **Closed means wait.** Replies keep their place in the lane; an SMS becomes `held` and the sweep looks again each minute; a
   webhook looks again every 15 minutes and uses none of its tries. Nothing is dropped and nothing new is stored for it. An archived company never comes back, so there
   nobody looks again.
3. **AI counts as switched off** (the kill switch's own way out): a customer's message becomes a ticket for a person. The
   reading of each message for signs of a gambling problem goes on, because N-11 does not stop with an invoice.
4. **Automation rules still run.** They sort and mark what comes in; what they would send waits with the rest.
5. **People are signed out** by a consumer of `tenant.state_changed`, through the revoker that already existed for this. An open
   page goes to the sign-in card with the banner (EC-03), and its "Remember me" ends.
6. **The commands are narrower than the graph of states:** a company that is still being set up cannot be suspended from the
   console and one whose setup never ended cannot be reactivated, because it would become active half made (FS-04).

## Consequences
- After a long suspension customers can get an old reply. That is US-02's "loses nothing"; a reply whose time on the channel is
  over is shown to the staff as not sent.
- One short read of the company's row for each chat that has a reply waiting, and for each SMS.
