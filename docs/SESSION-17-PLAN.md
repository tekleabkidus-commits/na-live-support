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
| D-2 | `audit_log` was already a table of monthly partitions. It gets new columns; entries from before get their class and related objects filled in, once, by the migration. | T-01. Without it an old sensitive entry would show to people who may not see a new one. No old value is changed, and the migration cannot be undone by `migrate:rollback`. | - |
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
| D-13 | The Doc 18 backup catalogue does not exist yet, so the "backups fully expired by" date is computed from the platform setting `AUDIT_BACKUP_EXPIRY_DAYS` (config `audit.backup_expiry_days`, 35) and the report says that this is a configured period. | BR-03: honest rather than precise-looking. | Doc 18 replaces one class. |
| D-14 | PDFs are made with dompdf, as transcripts are. They have headings and tables, but no accessibility tags. | dompdf cannot write tagged PDFs, and a new package needs the owner's yes. Each PDF ships beside its HTML source, which has the structure. | A tagged-PDF package. |
| D-15 | External anchoring has two drivers (HTTP endpoint, S3 with object lock) and is off until someone enters an endpoint. | It needs an outside account. | Env variables, runbook. |

### Made while building

| No. | Decision | Why | If you want it otherwise |
|---|---|---|---|
| D-16 | The history on a customer's profile opens for everybody who may open the profile. Sensitive entries are one line that says "needs another permission"; responsible-gaming entries are not there at all. | FR-07: provenance for all, the full trail for few. | - |
| D-17 | A PDF of an audit export holds at most 250 entries, the PDF of a customer package the newest 200 messages; both say so. The CSV and JSON beside them hold everything. | A PDF of 100,000 rows cannot be made in memory, and nobody reads it. | Two constants. |
| D-18 | One open erasure request per customer. | Two at once would each count what the other deletes. | - |
| D-19 | A ticket's tags go with the erasure when no other customer's ticket has them; tags that others share stay on the empty ticket. | "refund" is a category and counts in reports; "dawit-0911" is a person. | - |
| D-20 | The approval is tied to the review the second person saw. If the scope, the merged profiles or the kept items change in between, the approval is refused and the page shows the new review. Counts may move, because a customer can write meanwhile. | SEC-04 means little if the thing approved is not the thing done. | - |
| D-21 | A hold or a new open ticket that appears after the approval stops the run. The hold is asked for inside each deleting transaction. | EC-03, EC-05, FR-16. | - |
| D-22 | A chat kept under a hold keeps its SMS, AI records, survey answers and unread raw messages too. Its address moves out of the chat into the request, so that a later request can finish the rest. | A held chat with holes is no evidence; an address in the chat would let new messages in. | - |
| D-23 | After the hold is released nothing is deleted by itself. The finished request offers "ask for the rest", which starts a new request with two people. | A person decided to keep it; a person decides to let it go. | - |
| D-24 | An erased customer is called "Erased customer" in the language of the company; the audit log names customers by number only, from the first day. | Entries cannot be changed later, so a name must never get in. | - |
| D-25 | A package for a customer leaves out what staff write about people for each other: notes, labels, the reason of a block. If the one who asks may not see the responsible-gaming flag, the package does not mention it, and nothing tells them so: a hint would give the flag away. Somebody with that permission has to make a complete package. | FR-14 excludes internal notes; these are the same kind. | One collector. |
| D-26 | The page of audit exports needs `audit.view` and `audit.export`. | It lists what others exported. | - |
| D-27 | Six actions are exempt from "a test must have written it", each with its reason in the matrix. | Three belong to actions whose screens do not exist yet, three are recorded under the key of a setting or outside a company's log. | - |
| D-28 | Each test writes down the audit actions that it caused. After the whole suite CI asks `php ci/audit-matrix.php --proven=<folder>` whether every action is there, and stops when one is not. The list in the repository, which says which test it was, is refreshed by a person with `--ledger=<folder>`. | A list that is only kept can grow old; what the run itself wrote cannot. | - |
| D-29 | The fields of every event are classified like the tables: they can hold somebody's words or address (`event_words`), or they cannot (`event_codes`). The erasure empties the first kind, in the outbox and in the history; the event itself stays. A field that is in neither list stops the build. | An event repeats what was written, and its row outlives the original by months. Ids, times and scores in it are what reports count. | One line in `registries/personal-data.php` for a new event. |
| D-30 | Automatic deletion of audit entries checks the company's month first and leaves all of it in place when the check finds a break or an unsealed day. It says so each time. | The entries are the evidence. Deleting around a break would destroy what a person has to look at. | None in the program: that month of that company stays until a person decides about it. |
| D-31 | The review of an erasure can be read and decided while the search server is away; it then says which count is not known. The erasure itself does not finish before the search index is clean. | Nobody could see or decide anything otherwise, not even why an erasure stopped. | - |

## 4. Choices that belong to the owner

1. When this goes live.
2. Who, beside the first Super Admin, gets `customers.delete`: without a second person no erasure can be approved.
3. Whether automatic deletion is switched on (section 5).
4. Whether and where the daily seals are anchored outside the system.

## 5. What switching automatic deletion on would delete

| Switch | Off (now) | On |
|---|---|---|
| `AUDIT_RETENTION_SCHEDULED=true` | audit entries stay forever | months older than `audit.retention.months` (at least 24) are removed for good, except entries under a hold and months that do not pass the tamper check. Seals stay. |
| `MESSAGES_RETENTION_SCHEDULED=true` | messages stay forever | message months older than `retention.messages.months` (13) are removed for good, with their texts, edits and files, except conversations under a legal hold, which are copied first. |

`php artisan audit:retention --dry-run` and `php artisan messages:retention --dry-run` print the months and row counts and delete nothing.

## 6. Where this meets Docs 15 and 16

- New rows in `registries/audit-coverage.php` need a class in `registries/audit-matrix.php` and an action sentence in `lang/en|am/audit_actions.php`; the gate names each missing one.
- Settings, permissions, gates and navigation are touched by small separate blocks marked `Doc 17`.
- Join order: **15, then 16, then 17**. Doc 17 is last because its gates check what the other two add. All of the following stops the build until it is done, so nothing can be forgotten:
  1. **Actions.** Doc 15 brings the `report.*` keys and `supervision.monitor_opened`; Doc 16 `features.toggled`, `branding.*`, `change.*`, `languages.*`, `translation.*`, `notification.*`, `messaging.hold_all.changed` and `conversation.transcript_emailed`. Each needs a line in `registries/audit-matrix.php`, a phrase in both `audit_actions.php`, and one run of the ledger (D-28). Each new event field needs a place in `registries/personal-data.php` (D-29). Suggested as high: what changes a security switch, a sender, who approves, `report.tv.*`, and every import or export.
  2. **Tables.** Each new one needs a line in `registries/personal-data.php`. Those that can hold a customer's address, name or text need a hook: in Doc 15 `report_facts` and `reports_aggregates` hold a ticket's tags and its responsible-gaming mark (after an erasure the ticket has to be counted again: one line in `report_touches`), `report_exports` may hold files with ticket subjects; in Doc 16 `notification_deliveries` and `parked_module_work`.
  3. **Settings.** Doc 16's settings page can show "changed by Hanna, 12 July" with `SettingProvenance.vue`, which reads `ObjectTimeline::settings`.
  4. **Same places, both sides kept** (a trial join on 2027-01-01 showed them; each side only adds lines): `PageCapabilities.php`, `LandingPage.php`, `bootstrap/app.php`, both `BackofficeShell.vue`, `routes/{api,web,console}.php`, `registries/audit-coverage.php`, `tests/Pest.php`, and generated `docs/EVENT-CATALOG.md` (make it again with `php ci/event-catalog.php --write`).
  5. **Migrations** do not touch each other's tables; their dates put 15 and 16 before 17.
