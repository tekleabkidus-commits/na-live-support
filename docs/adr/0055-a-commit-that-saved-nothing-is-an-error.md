# 0055 — A COMMIT that saved nothing is an error

## Status
Accepted — owner ruling through the advisor session, 2026-12-31. Adds no dependency.

## Context
When the server refuses one question inside a transaction, PostgreSQL takes nothing more from that transaction until a
ROLLBACK, or a return to a savepoint. A COMMIT is then answered with a ROLLBACK, without an error, and PHP's database layer
does not say so. If the code had caught the error and asked nothing after it, `DB::transaction()` returned as if all was
saved, and the work that waits for the commit (C-06) ran. A deadlock inside an inner transaction leads to the same place:
the framework does not go back to the savepoint for it.

## Decision
`App\Support\Database\RenewingPostgresConnection`, the class of every Postgres connection of the application:

1. It remembers that a question failed since the transaction began.
2. Then, and only then, it asks the server once (`SELECT 1`) when the transaction ends: after the closure of
   `DB::transaction()`, or in `commit()`. An inner transaction asks too, so the error is heard where it belongs, and the
   framework goes back to that savepoint.
3. If the server takes nothing more, that question fails ("current transaction is aborted"). The transaction ends with
   this error like with any other: nothing is saved, and what waited for the commit is forgotten. After a `commit()` by hand
   that fails, the level stays open until the caller's `rollBack()`, as when the server refuses the framework's COMMIT.

**What does not change:** a transaction in which no question failed (no extra question, no extra time); one whose failed part
stood under its own savepoint (`DB::transaction()` inside) and was taken back; an error that PHP finds before the server is
asked.

**The rule for our code:** whoever wants to catch a database error inside a transaction and go on puts that question under
its own `DB::transaction()`. `RoleSeeder` and `OrganizationSeeder` do so now: "another run was a moment earlier" stays a
quiet answer there.

## Consequences and limits
- Code that caught such an error and ended the transaction was told "done" before. It gets an error now.
- A deadlock that is caught in the outer transaction ends the outer one with "current transaction is aborted"; it is not tried again
  by itself. Let the deadlock go through when the whole work may be repeated.
- A question sent past the framework (straight on the PDO object) is not noticed. The application has one transaction of that kind,
  `RoleProvisioner` (`db:provision-roles`); it catches errors only around the whole and rolls back.
- The transaction of a lost session is ADR 0052, point 8.

## Alternatives rejected
- **To ask before every COMMIT:** one more round trip for each transaction, for something that is rare.
- **To refuse the COMMIT after any failed question:** work whose failed part was correctly taken back to a savepoint would be lost.
- **To forbid such catches by a CI gate only:** the transaction is often opened far away from the catch; a text search cannot see it.
