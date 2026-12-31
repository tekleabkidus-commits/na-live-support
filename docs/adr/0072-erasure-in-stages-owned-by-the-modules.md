# 0072 — Erasure runs in stages that the modules own

## Status
Accepted — decided while building Doc 17, 2027-01-01 (docs/SESSION-17-PLAN.md, D-7 to D-10 and D-16 to D-24). Adds no dependency.

## Context
Doc 17 FR-15 wants a customer's data gone from every module, with proof, and FR-16 the few things kept that must be. Personal data
stands in 40 tables, in files and in the search index. A single delete would block the live tables, and one that is forgotten is not noticed by anybody.

## Decision
1. **Two people, enforced three times:** by the service, by a CHECK in the database, and by the page, which offers no button. No
   setting changes it (N-13). The second one types the reference.
2. **Each module brings its own hook** (`app/Domain/*/Privacy`). A hook can count and erase a slice; the runner knows neither tables nor files.
3. **The order is fixed:** first the ways in (chat addresses, web tokens, open surveys, drafts), so nothing new arrives; then files, texts, profile;
   then copies and the search index; last, everything is counted again. Anything above zero fails the erasure.
4. **Slices of 25 seconds** on the `audit` queue, each in short transactions, under a lock per request. A lost worker is picked up by
   `erasures:resume`. A stage that fails is tried five times, then stops and says so with a reference; what is erased stays erased.
5. **Two kinds of erasing.** Rows that only described the person go. Rows that others count (ticket, conversation, customer, survey score, SMS cost)
   stay as empty shells: ids, times, states and numbers, no text and no name.
6. **Holds win, twice.** A hold on the customer or the company blocks the approval. One on a conversation or ticket needs a person's decision and note.
   Holds are asked again before every stage: one that appears after the approval stops the erasure.
7. **Audit entries are not touched** (FR-11). They name a customer by number, and the few identity values in old and new are masked when read, from the moment of erasure.
8. **The opt-out list keeps the number.** Without it, the next campaign could reach somebody who said no.
9. **`registries/personal-data.php` classifies every table:** erased (by which hook), kept (why) or none. A test compares it with the database,
   and another erases a customer who has something in every table and then reads the whole database for a trace.

## Consequences
- A new table with a `tenant_id` fails a test until somebody says what an erasure does with it.
- Backups keep the data until they expire; the report names the day. Doc 18's catalogue will replace the one class that computes it (`BackupExpiry`).
- An erased customer who writes again is a new customer.
- Nobody can erase anything in a company where only one person holds `customers.delete`.
