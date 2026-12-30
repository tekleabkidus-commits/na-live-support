# ADR 0040 — Customer doors read their customer through the customers scope

**Status:** accepted
**Date:** 2026-12-29
**Owner trigger:** job "customer doors honour the customers scope", plan approved by the advisor session for the owner.
**Touches:** Doc 03 FR-03 / T-03 (customers module scope), CLAUDE.md C-10, Doc 08 SEC-05, BR-05, SEC-04.

## Context

`CustomerScope` is the one definition of "a customer in my scope" (All / Dept / Team / Own, derived from the
customer's tickets). The directory and the search use it. Every door that takes a customer id must use the same
definition, and a new door must not be able to forget it.

## Decision

1. **One resolver.** `App\Domain\Customers\Access\ScopedCustomer` reads a customer by id through `CustomerScope`.
   Controllers reach it through the trait `ResolvesCustomer` (`$this->customer($id)`). Ids in a request body
   (`merged_id`) go through it too.
2. **One miss.** No such customer, another tenant's customer, and a customer outside the viewer's scope give the same
   answer: the framework's "not found" for that id (C-10). The security metric's line is written once per answer by
   `NotFoundCounter`, as for every other address with an id.
3. **A merged customer** is in scope when its survivor is in scope (Doc 08 BR-05: the old address stays alive for
   those who may see the survivor).
4. **A customer with no ticket** is visible to scope All only (strict reading).
5. **Child ids are bound.** An unmerge snapshot must belong to the customer in the address. An identity-link conflict
   names the other customer only to a viewer who may open that customer. The tab-badge door answers for a customer
   outside the scope as for a conversation that does not exist.
6. **The export download** belongs to the person who asked for it, for that customer. The binding record is the
   request's own audit entry (`customer.export_requested`: customer, actor, export id) — append-only, no new table.
7. **A source sweep keeps it true.** `tests/Security/CustomerDoorsUseResolverTest.php`: every route with a
   `{customerId}` calls the resolver, and no controller calls `Customer::find…` itself.

## Added 2026-12-30: the search and the lists

8. **A search hit is confirmed.** The search index is a copy that follows by event. `CustomerSearch` keeps the scope
   filter it sends to the engine, and then confirms the hits with one query on the ticket rows of now. A merged profile
   is not a hit. The answer has no total and does not say that a hit was taken out.
9. **A list that names customers** uses the same rule as the doors: `ScopedCustomer::condition()`, one SQL condition
   inside the list's own query, before any limit. The door and the condition share one SQL text, so they cannot differ.
   First user: the RG review list of `/admin/ai/supervisor` (Doc 09 FR-20). The list and its numbers come from the same
   rows. Scope All has no condition: it keeps a flagged customer with no ticket. Below scope All the page says that it
   shows the viewer's scope. The weekly output (`WeeklyOutputs::rgPrecisionQueue()`) stays company-wide.

## Added 2026-12-30: the AI decision log

10. **One place for the rows of the AI decision log.** `App\Domain\Ai\DecisionLog\DecisionLogScope` holds both rules: the
    tickets scope of the viewer (a row about a conversation or a ticket) and the responsible-gaming rule (Doc 08 BR-03):
    without the key the whole case is absent, from the message that caused it to the end of its ticket. When that ticket
    is merged, the case goes on in the ticket it was merged into (Doc 06 FR-20, EC-03). A sentiment alert names the
    message that caused it, so it follows the same rule.
    The list, its number, the simulation's list of changed outcomes and the supervisor alerts use it in their own query,
    before any limit. The quality tabs and the article drafts use the second rule only: they are company-wide.
11. **The search copy follows an unmerge.** `ticket.unmerged` writes a holder back, so the customer search indexer hears it.
12. **The sums follow the RG key too.** `DecisionLogScope::seesRgSums()` is the one place for the daily digest, the hourly
    scan and its bell. The digest decides before the model gets the facts. The scan stores two lists of alerts, and its
    event says who may read it (`readers`). The bell asks the key again when it is read.

## Not changed here

`CustomerScope` itself and the directory.

## Consequences

- A role whose Tickets scope is wider than its Customers scope sees fewer customers than tickets. The shipped role
  templates keep the three levels equal.
- No new dependency, setting, permission key, audit action or migration.
