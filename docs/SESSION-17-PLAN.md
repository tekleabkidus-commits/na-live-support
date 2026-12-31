# Session 17 plan: Audit Logging & Compliance (Doc 17)

Built on `claude/doc17-audit-privacy` from the newest `main`. One pull request; no merge and no deploy before the owner has seen it.
The owner gave the building approval in advance (2026-12-31); the choices below were made by the builder and are listed so that each can be changed.
The line-by-line list is [SESSION-17-CHECKLIST.md](SESSION-17-CHECKLIST.md).

## 1. What was read

Doc 17 in full (88 numbered points and the lists of its sections 8, 9, 12, 13 and 14); the audit, privacy and retention sentences of Docs 01 to 16, 18 and 19; the rulings files; BUILD-STATUS; ADRs 0001 to 0054; the frozen design kit.

Counted ids: FR 18, NFR 6, US 7, BR 7, T 8, SEC 6, EC 12, FS 5, SS 4, AC 10, R 5 = **88**.

There is **no frozen design for Doc 17**. PROGRAM-REPORT-v1 lists it as an undesigned surface and ruling R-D14-2.5 gives Docs 14 and 17 one design track after Doc 17 closes. The screens are therefore built from the design system that exists, as Doc 14's were. Four frames touch Doc 17: B4-S07 (export and erasure request), B4-S02 (the profile's Audit tab), B6-S11 (settings shell) and B6-S15 (import audit links; Doc 16's screen).

## 2. Order of work

1. Tables, entry model, classification registry, masking, gate.
2. Chain, day seals, verification, anchoring, high-visibility feed.
3. Reading: viewer, trace, investigations, holds, exports, embedded timelines.
4. Subject export and erasure.
5. Retention switches, runbooks, doctor lines.
6. Browser specs, full suite, gates, line-by-line comparison.

## 3. Decisions made while planning

| No. | Decision | Why | If you want it otherwise |
|---|---|---|---|
| D-1 | An audit entry is still inserted **inside the transaction of the action** (ADR 0071), not through the outbox. | The entry commits or rolls back with the action, so there is no moment without it. An outbox row plus a consumer would write the same data twice and add a gap to watch. The chain, the feed and the alerts run after commit, from a queue table filled by a trigger. | The chain writer reads a queue table, so the insert could move behind the outbox without touching the chain. |
| D-2 | `audit_log` becomes a table of monthly partitions; the rows that exist become its first partition. | T-01. No row is copied or rewritten. | - |
| D-3 | The chain lives beside the entries (`audit_chain`), not in columns of `audit_log`. | The entry must stay insert-only for every role; a chain column would need an UPDATE. | - |
| D-4 | Entries from before this version are chained once, and their seals say "chained afterwards". | The chain can only promise what happened after it began. | - |
| D-5 | Classification (visibility, elision, secondary objects) is a companion file, `registries/audit-matrix.php`. | Docs 15 and 16 add rows to `audit-coverage.php` at the same time; a second file keeps joins small. A key without a class stops the build. | - |
| D-6 | A trace view counts hidden entries only for keys whose mode is "acknowledge". Hidden responsible-gaming entries are **not** counted. | SEC-06 wants the count, Doc 08 BR-03 wants absence. Counting would reveal the flag, so absence wins; the matrix carries the mode per key, as SEC-06 allows. | Change the mode in the matrix. |
| D-7 | Erasure always needs a second person with `customers.delete`. A CHECK in the database also refuses the same person twice. | FR-15, SEC-04, N-13. | Not changeable, by rule. |
| D-8 | When an erased customer has records under a legal hold, the reviewer chooses: keep the held records and erase the rest, or stop until the hold is released. | FR-16, EC-05: a human decides, and the decision is recorded. | - |
| D-9 | Erasure of the opt-out list: the opt-out itself stays, with the reason "needed to keep honouring the opt-out". | Deleting it would let messages go to someone who refused them. | Editable justification at review. |
| D-10 | Erasure keeps the ticket as an empty shell (number, dates, department, status) and empties everything a person wrote. | Reports and SLA history count tickets; no identity is left in the shell. | - |
| D-11 | Automatic deletion of old data is **off** for audit entries and messages. `--dry-run` shows what would go. | The owner decides. See section 5. | Two switches, section 5. |
| D-12 | Audit retention: default 24 months; a tenant may raise it, never go below 24. | FR-10. | `audit.retention.months` |
| D-13 | The Doc 18 backup catalogue does not exist yet, so the "backups fully expired by" date is computed from the platform setting `audit.backup_expiry_days` (35) and the report says that this is a configured period. | BR-03: honest rather than precise-looking. | Doc 18 replaces one class. |
| D-14 | PDFs are made with dompdf, as transcripts are. They have headings and tables, but no accessibility tags. | dompdf cannot write tagged PDFs, and a new package needs the owner's yes. Each PDF ships beside its HTML source, which has the structure. | A tagged-PDF package. |
| D-15 | External anchoring has two drivers (HTTP endpoint, S3 with object lock) and is off until someone enters an endpoint. | It needs an outside account. | Env variables, runbook. |

## 4. Choices that belong to the owner

1. When this goes live.
2. Who, beside the first Super Admin, gets `customers.delete`: without a second person no erasure can be approved.
3. Whether automatic deletion is switched on (section 5).
4. Whether and where the daily seals are anchored outside the system.

## 5. What switching automatic deletion on would delete

| Switch | Off (now) | On |
|---|---|---|
| `AUDIT_RETENTION_SCHEDULED=true` | audit entries stay forever | months older than `audit.retention.months` (at least 24) are removed for good, except entries under a hold. Seals stay. |
| `MESSAGES_RETENTION_SCHEDULED=true` | messages stay forever | message months older than `retention.messages.months` (13) are removed for good, with their texts and edits, except conversations under a legal hold, which are copied first. |

`php artisan audit:retention --dry-run` and `php artisan messages:retention --dry-run` print the months and row counts and delete nothing.

## 6. Where this meets Docs 15 and 16

- New rows in `registries/audit-coverage.php` need a class in `registries/audit-matrix.php` and an action sentence in `lang/en|am/audit_actions.php`; the gate names each missing one.
- Settings, permissions, gates and navigation are touched by small separate blocks marked `Doc 17`.
- Join order: 15, then 16, then 17. Doc 17 is last because its gate checks the keys that the other two add.
