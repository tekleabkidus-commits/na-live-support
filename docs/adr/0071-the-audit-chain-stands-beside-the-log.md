# 0071 — The audit chain stands beside the log

## Status
Accepted — decided while building Doc 17, 2027-01-01 (docs/SESSION-17-PLAN.md, D-1 to D-5 and D-15). Adds no dependency.

## Context
Doc 17 wants a log that nobody can change without being seen: insert only (FR-11), linked and sealed per company and day (FR-12),
checked and provable (FR-13), and never in the way of the work it records (FR-02, EC-11). `audit_log` existed, was already
insert-only, and every action already wrote its entry inside its own transaction (N-07).

## Decision
1. **The entry stays in the transaction of the action.** It exists exactly when the action does. Doc 17's outbox (T-02) would
   write the same data twice and add a gap to watch; what the outbox is there for, the slow work after the commit, reads from a waiting list.
2. **A trigger on `audit_log` fills the waiting list** (`audit_chain_pending`). No code path can write an entry and forget the chain.
3. **The chain is a table of its own** (`audit_chain`): a link needs an order that is only known later, and a column would need an
   UPDATE on a table where nobody may have one.
4. **One writer per company**, under an advisory lock, every minute. The order in the chain is the writer's order (EC-01). Links and
   the removal from the waiting list are one transaction, so a killed run neither loses nor doubles (NFR-05).
5. **A seal per UTC day**, tied to the seal before, also for empty days. A late entry goes into the first open day. A day
   that still waits for an entry is not sealed.
6. **Verification reads; it never repairs.** A difference is evidence (docs/runbooks/audit-mismatch.md).
7. **Physics, not manners:** the role of the application has INSERT and SELECT on the log and SELECT on chain and seals; a guard
   refuses UPDATE, DELETE and TRUNCATE. Retention is table surgery by the owner of the tables.
8. **An outside anchor is prepared and off.** Two drivers, no account chosen.
9. **What an action is** (its class, who may see it, whether a hidden entry is mentioned) stands in `registries/audit-matrix.php`, beside
   `audit-coverage.php`. `ci/audit-matrix.php` fails the build when an action has no class, no phrase, no writer or no test.

## Consequences
- An entry appears in the chain up to a minute after the action. The viewer says "not sealed yet" until the day is over.
- Whoever holds the owner role of the database *and* rewrites entries, chain and seals together is only found with an outside anchor.
- `audit_log` is a table of monthly partitions; a key on `id` alone is impossible, so other tables name an entry without a foreign key.
- The canonical form (docs/AUDIT-CANONICAL-FORM.md) can only be added to, never changed.
