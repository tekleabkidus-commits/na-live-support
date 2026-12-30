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

## Not changed here

`CustomerScope` itself, the search and the directory.

## Consequences

- A role whose Tickets scope is wider than its Customers scope sees fewer customers than tickets. The shipped role
  templates keep the three levels equal.
- No new dependency, setting, permission key, audit action or migration.
