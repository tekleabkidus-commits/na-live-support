# Session 17 checklist: Doc 17, line by line

Every numbered point of Doc 17, every duty that another document or ruling hands to it, and every screen with its states.
Paths are short: `Audit/` is `app/Domain/Audit/`, `Privacy/` is `app/Domain/Privacy/`, `T/` is `tests/Feature/Audit/`, `P/` is `tests/Feature/Privacy/`, `B/` is `tests/Browser/`.
Status now: 135 done, 16 partly, 1 not done.


## Functional requirements

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| FR-01 | Entry holds actor with label, on-behalf-of, module, action, object with label, secondary objects, old, new, reason, visibility, IP, user agent, trace, time, chain fields | migration `audit_entry_model`, `app/Support/Audit/AuditLogger.php` | T/AuditEntryModelTest | done |
| FR-02 | Write path: one table, one schema, never fails the business action because of the sink, no gaps, no doubles | `AuditLogger` (insert in the action's transaction, ADR 0071), `Audit/Chain/AuditChain` | T/AuditEntryModelTest, T/ChainTest | done: the entry is written in the action's own transaction instead of through the outbox (D-1, ADR 0071): there is no moment without it |
| FR-03 | Coverage matrix in code, enforced: every key has an emission test; a mutation without an entry fails | `registries/audit-coverage.php`, `registries/audit-matrix.php`, `ci/audit-matrix.php`, `DeclareAuditAction` | T/AuditMatrixTest, gate `audit-matrix`, emission ledger | done: the full test run on GitHub stops when an action was not written by any test of that run. Six actions are exempt with a written reason: three have no screen yet, three are recorded under another key |
| FR-04 | PII rules: changed fields only, no message text, phones and emails masked except identity values, RG state and reason only | `Audit/Masking/PayloadMasker` | T/PayloadMaskingTest | done |
| FR-05 | Two visibility classes; high also goes to the security feed within about a minute and carries the shield | matrix, `AuditChain`, event `audit.high_visibility_recorded` | T/AuditEntryModelTest | done |
| FR-06 | Viewer needs audit.view; export needs audit.export; RG entries need customers.rg_flag.view too; reads of high entries counted in one daily summary | `Audit/Reading/EntryQuery`, `AccessCounter` | T/ViewerTest | done |
| FR-07 | Object timelines on tickets, customers, roles, users, articles, settings; high entries elided there | `Audit/Reading/ObjectTimeline`, `EmbeddedTimeline.vue` | T/ObjectTimelineTest, B/customers-profile.spec.ts | partly: customers, roles, staff and articles show it; a ticket shows Doc 06's own timeline from the same events, and its audit history has a door of its own. The line per setting is ready for Doc 16's page |
| FR-08 | Viewer: filters, table, old to new, metadata, linked objects, jump to object, jump to trace | `Pages/Admin/Audit/Log.vue`, `AuditLogController` | T/ViewerTest, B/audit.spec.ts | done: the table loads page by page (50 at a time) instead of drawing only the visible rows |
| FR-09 | Saved investigations, shareable, exportable as one package | `Audit/Investigations` | T/InvestigationsTest | done |
| FR-10 | Retention of at least 24 months; holds by tenant, actor, object, date range; held entries survive | `Audit/Holds`, `Audit/Retention/AuditRetention` | T/HoldsAndRetentionTest | done: the deletion itself is switched off until the owner decides (D-11); a month that does not pass the tamper check is left whole (D-30) |
| FR-11 | No UPDATE or DELETE for any application path; drops only by the maintenance role after hold checks; change-control mark in CI | migration `audit_entry_model`, `ci/migration-safety.php` | T/AuditPhysicsTest, tests/Isolation/GrantPhysicsTest | done |
| FR-12 | Hash chain per company and UTC day; day seal; nightly sample; optional outside anchor | `Audit/Chain/*`, `Audit/Anchors/*` | T/ChainTest, T/OperationsTest | done: the outside anchor is off until somebody names an endpoint (D-15) |
| FR-13 | `audit:verify` with a signed report; seal state per day in the viewer | `AuditVerifyCommand`, `Audit/Chain/ChainVerifier` | T/ChainTest, T/OperationsTest | done |
| FR-14 | Customer data export: all classes, notes excluded, staff as roles, links limited in time, JSON and PDF | `Privacy/SubjectExport/*` | P/SubjectExportTest | done |
| FR-15 | Erasure: request, second person, review with counts and kept items, staged run, verification report | `Privacy/Erasure/*` | P/ErasureWorkflowTest, P/ErasureRunTest | done: proven with a made-up customer who has something in every table and in every event field that can hold words: afterwards every table is read for a trace. What staff wrote about the person somewhere else, for example in another customer's ticket, is not found. The backup date is a configured period until Doc 18 (D-13) |
| FR-16 | Open tickets block; holds conflict and a person decides; RG history goes; aggregates stay; merge snapshots go | `Privacy/Erasure/ErasurePlanner` | P/ErasureWorkflowTest | done |
| FR-17 | Exports of filters, investigation, object timeline, verification report as CSV and PDF with watermark; each is an entry | `Audit/Exports/*` | T/AuditExportTest | done |
| FR-18 | The eleven events about the audit system, all high | `EventCatalog`, coverage registry | T/AuditMatrixTest | done |

## Non-functional requirements

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| NFR-01 | Write adds at most 2 ms p99 | `AuditLogger` | tests/Performance/AuditBudgetsTest | done: measured with 5 million entries: 0.7 ms p99 for the whole write |
| NFR-02 | 500 entries a second with lag alert; viewer at most 800 ms p95 over 100 million | indexes, `ops:doctor` line | tests/Performance/AuditBudgetsTest | partly: every page under 35 ms p99 with 5 million entries, and the common filters have their index; 100 million entries were not tried |
| NFR-03 | Seal within 5 minutes of day close; nightly check within 30 minutes | schedule in `routes/console.php` | T/ChainTest | done |
| NFR-04 | Subject export within 10 minutes and erasure within 60 minutes for 10,000 messages, with progress | `ErasureRunner`, `PackageBuilder` | tests/Performance/PrivacyBudgetsTest | done: 10,000 messages: package 4 seconds, erasure under 1 second on the test machine |
| NFR-05 | Zero gaps: a committed action has its entry; writer killed mid-burst reconciles | trigger and queue table | T/ChainTest (kill mid-burst) | done |
| NFR-06 | A new high-risk permission, setting or notification category cannot ship without a mapping | `ci/audit-matrix.php` | T/AuditMatrixTest | partly: permissions and settings are checked by the gate; notification categories join with Doc 16 |

## User stories

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| US-01 | Officer answers "every change to responsible-gaming handling this quarter" with one investigation and a sealed export | investigations, exports | T/AuditExportTest, B/audit.spec.ts | done |
| US-02 | Admin follows one trace across rule, agent and setting | trace view | T/ViewerTest | done |
| US-03 | High entries stream to monitoring; nobody can rewrite yesterday | feed, chain | T/AuditEntryModelTest, T/ChainTest | done |
| US-04 | Two staff review an erasure; the customer gets a report | erasure | P/ErasureWorkflowTest, B/privacy.spec.ts | done |
| US-05 | An agent sees "changed by Sara, yesterday" without the full trail | `EmbeddedTimeline.vue` | T/ObjectTimelineTest | done |
| US-06 | The build names a mutation the matrix does not know | gate | T/AuditMatrixTest | done |
| US-07 | QA uses the matrix as its list of expected entries | the ledger of `tests/Support/audit-emissions.php` | T/AuditMatrixTest | done |

## Business rules

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| BR-01 | Append-only; a correction is a new entry that points to the wrong one | `corrects` column, `AuditLogger::correct` | T/AuditPhysicsTest | done |
| BR-02 | The log records itself | coverage keys `audit.*`, `erasure.*`, `subject_export.*` | T/AuditMatrixTest | done |
| BR-03 | Erasure is honest: kept items justified, backup delay stated | `Privacy/Erasure/ErasureReport` | P/ErasureRunTest | done |
| BR-04 | Everything writes, few read | permissions, object timelines | T/ViewerTest, T/ObjectTimelineTest | done |
| BR-05 | System, AI and machine actors are named as such; jobs say for whom | `AuditActor`, `AuditLogger` | T/AuditEntryModelTest | done |
| BR-06 | Modules may classify up, never down | `AuditLogger` visibility floor | T/AuditMatrixTest | done |
| BR-07 | History stays readable after renames, merges, erasures | label snapshots | T/AuditEntryModelTest, P/ErasureRunTest | done |

## Technical requirements

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| T-01 | Monthly partitions, the five indexes, seals, holds, erasure and export tables | migrations of 2027_01_01 | T/AuditPhysicsTest | done: an index each for company, person, module and action, object, trace; the filters for IP and names have none of their own |
| T-02 | Matrix as the fourth registry, throws in dev and CI | `Audit/Registry/AuditMatrix` | T/AuditMatrixTest | done |
| T-03 | Ordered single writer per company; same insert code for sign-in events | `Audit/Chain/AuditChain`, job `AdvanceAuditChain` | T/ChainTest | done |
| T-04 | Seal job, versioned canonical form with dual hash, two anchor drivers | `Audit/Chain/Canonicalizer`, `Audit/Chain/AuditChain`, `Audit/Anchors/*` | T/ChainTest, T/OperationsTest | done |
| T-05 | Erasure stages with checkpoints, counted hooks owned by modules, backup date | the hooks in `app/Domain/*/Privacy`, `ErasureRunner` | P/ErasureRunTest | partly: each stage erases its tables until a new count finds nothing; a table or an event field that nobody classified stops the build (D-29); nothing was tried with a real customer or the live file store. The backup date reads a setting, because Doc 18's list of backups does not exist yet |
| T-06 | Collectors per class; media links made at download | `Collect*` in `app/Domain/*/Privacy`, `PackageBuilder` | P/SubjectExportTest | done |
| T-07 | Elision per key, applied in the query | `EntryQuery` | T/ViewerTest | done |
| T-08 | Contract tests: gate pair, chaos, tamper, erasure per class, elision per role, export marks | the test files of this list | see AC-01 to AC-07 | done: the exact content of every entry is the open part of AC-01 |

## Security requirements

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| SEC-01 | A standing test tries UPDATE and DELETE as the app role | - | tests/Isolation/GrantPhysicsTest, T/AuditPhysicsTest | done |
| SEC-02 | Granting audit.view or audit.export is itself high; daily reading summary | `AuditLogger` classify-up, `AccessCounter` | T/ViewerTest | done: the daily summary is an entry; Doc 18's rules that read it are not built |
| SEC-03 | Exports: watermark, parameters, SHA-256 list, list named in the entry | `Audit/Exports/AuditExportBuilder` | T/AuditExportTest | done |
| SEC-04 | No setting can switch the second person off | CHECK, `ci/registry` rule | P/ErasureWorkflowTest | done |
| SEC-05 | Anchor credentials can only write | `Audit/Anchors/S3ObjectLockAnchor`, runbook | T/OperationsTest | partly: proven against a stand-in server; no real storage account was used |
| SEC-06 | A trace shows only what the reader may see and counts the rest | `EntryQuery::trace` | T/ViewerTest | done |

## Edge cases

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| EC-01 | Chain order is the writer's order, not the clock | `AuditChain` | T/ChainTest | done |
| EC-02 | A day with nothing is sealed with 0 | `AuditChain` | T/ChainTest | done |
| EC-03 | A hold made seconds before the drop wins | `AuditRetention` (check inside the drop transaction) | T/HoldsAndRetentionTest | done |
| EC-04 | Merged customer: both scopes shown, a person decides | `ErasurePlanner` | P/ErasureWorkflowTest | done |
| EC-05 | Erasure against a hold: recorded human decision naming both | `ErasurePlanner` | P/ErasureWorkflowTest | done |
| EC-06 | Oversized payload becomes a summary linked by trace | `AuditLogger` | T/PayloadMaskingTest | done |
| EC-07 | Two canonical versions side by side | `Canonicalizer` | T/ChainTest | done |
| EC-08 | Losing audit.view stops the next request; investigations stay but locked; nothing cached | `AuditLogController` | T/ViewerTest | done |
| EC-09 | Missing field: throws in dev and CI, flagged entry and alert in production | `AuditLogger` | T/AuditEntryModelTest | done |
| EC-10 | No data export while the same customer is being erased | `SubjectExports` | P/SubjectExportTest | done |
| EC-11 | Feed down: entries still write, feed catches up | outbox event | T/AuditEntryModelTest | done |
| EC-12 | Mismatch: compare with backup and anchor first | `docs/runbooks/audit-mismatch.md` | T/OperationsTest (runbook named in the alert) | done |

## Failure scenarios

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| FS-01 | Chain writer down: business unaffected, lag alert, order kept on catch-up | queue table, `ops:doctor` | T/ChainTest | done |
| FS-02 | Seal failure: day stays pending, never shown as sealed, alert by age | `AuditChain`, `ops:doctor` | T/ChainTest | done |
| FS-03 | Erasure stage error: checkpoint, retry, partial report, never claims completion | `ErasureRunner` | P/ErasureRunTest | done: also while the search server is away: the request can be read and decided, and the erasure stops before its last steps and goes on later |
| FS-04 | Anchor down: seals wait, delay named in reports | `Audit/Anchors/AnchorSeals` | T/OperationsTest | done |
| FS-05 | Partitions made 6 months ahead, monitored | `AuditPartitions`, `partitions:check` | T/AuditPhysicsTest | done |

## Success scenarios

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| SS-01 | Regulator gets an export and a verification report and checks seals against the anchor | exports, `audit:verify` | T/AuditExportTest, T/OperationsTest | done |
| SS-02 | Trace rebuilds a chain of causes across modules | trace view | T/ViewerTest | done |
| SS-03 | Full erasure with one conflict decided by a person | erasure | P/ErasureWorkflowTest | done |
| SS-04 | The gate stops an operation without a mapping | gate | T/AuditMatrixTest | done |

## Acceptance criteria

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| AC-01 | Matrix cross-check green; harness for every module with exact entries | gate, ledger | T/AuditMatrixTest | partly: the cross-check is green, and the full run on GitHub stops when a test run did not write an action. What an entry says (who, before, after, why) is compared exactly for some actions only, not for all 264 |
| AC-02 | Grant test; correction entry is the only correction; no mutation endpoint | - | T/AuditPhysicsTest | done |
| AC-03 | Chain round trip, tamper at the exact place, kill mid-burst, two versions | - | T/ChainTest | done |
| AC-04 | Access and elision per role | - | T/ViewerTest, T/ObjectTimelineTest | done |
| AC-05 | Erasure per class with counts, second person, conflicts, backup date | - | P/Erasure*Test | partly: every kind of data with its count, the second person and the conflicts are proven with made-up customers; the backup date waits for Doc 18's list |
| AC-06 | Subject export complete, notes out, staff names out, checksums, limited links | - | P/SubjectExportTest | done |
| AC-07 | Export marks, export of an export, hold cycle with the race | - | T/AuditExportTest, T/HoldsAndRetentionTest | done |
| AC-08 | Speed over 100 million; timelines; burst | - | tests/Performance/AuditBudgetsTest | partly: see NFR-02: 5 million entries, not 100 million |
| AC-09 | A bad entry is written flagged with an alert | - | T/AuditEntryModelTest | done |
| AC-10 | Sentences in English and Amharic for every key, stable keys in exports | `lang/*/audit_actions.php` | T/AuditMatrixTest | done: the Amharic was written by the builder; a native speaker has not read it |

## Risks

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| R-01 | Coverage rot | gate and ledger | T/AuditMatrixTest | done |
| R-02 | Volume cost | changed fields only, summaries, partitions, retention | T/PayloadMaskingTest | done: a volume number in Doc 15's reports is not built |
| R-03 | Rubber-stamp erasure | second person, review with counts and written reasons | P/ErasureWorkflowTest | done |
| R-04 | Integrity theatre | nightly sample, seal column, alarm | T/OperationsTest | done |
| R-05 | A privileged reader misuses access | reading summary, RG double gate | T/ViewerTest | done |

## Section 8: UX

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| UX-1 | Filter bar with grouped action picker and search; shields; diffs; trace overlay; seal line per day | `Pages/Admin/Audit/Log.vue` | B/audit.spec.ts | done |
| UX-2 | Investigations list with owner and shared marks, "+14 new entries" | `Pages/Admin/Audit/Investigations.vue` | T/InvestigationsTest, B/audit.spec.ts | done |
| UX-3 | Holds: active table, count estimate, release with reason, preview when creating | `Pages/Admin/Audit/Holds.vue` | T/HoldsAndRetentionTest, B/audit.spec.ts | done |
| UX-4 | Erasure: request, review, approval with the second-person line, progress, report and PDF | `Pages/Admin/Privacy/*` | B/privacy.spec.ts | done |
| UX-5 | Subject export: request, progress, download, how staff hand it over | the window on the profile, `Pages/Admin/Privacy/Exports.vue` | B/privacy.spec.ts | done |
| UX-6 | Embedded timelines look the same everywhere | `EmbeddedTimeline.vue` | B/customers-profile.spec.ts | done |
| UX-7 | Loading, empty, error, mismatch banner with runbook link, retry with reference, elided line | all pages | B/audit.spec.ts, B/privacy.spec.ts | done |

## Section 9: UI

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| UI-1 | Amber shield with text; RG rows never render without both permissions | `VisibilityShield.vue` | B/audit.spec.ts | done |
| UI-2 | Old red tint, new green tint, copyable, masked value with tooltip | `FieldDiff.vue` | B/audit.spec.ts | done |
| UI-3 | Seal sealed, pending, mismatch with text | `SealBadge.vue` | B/audit.spec.ts | done |
| UI-4 | Actor chip with type glyph; "System for Sara" | `ActorChip.vue` | B/audit.spec.ts | done |
| UI-5 | "Legal retention" badge apart from the erased classes | `Pages/Admin/Privacy/Erasure.vue` | B/privacy.spec.ts | done |
| UI-6 | Monospace ids with copy; trace links | `CopyId.vue` | B/audit.spec.ts | done |
| UI-7 | Viewer from tablet up, timelines everywhere, dark and light, reduced motion | all pages | B/audit.spec.ts | done: the audit pages also fit a phone |

## Sections 12 to 14

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| PERF-1 | Budgets with an erasure and two exports at once, 100 million rows | - | tests/Performance/AuditBudgetsTest | partly: without 100 million rows and without the parallel load |
| PERF-2 | Chain at most 0.1 ms an entry | `Canonicalizer` | tests/Performance/AuditBudgetsTest | done |
| PERF-3 | Embedded timeline at most 150 ms p95 | index | tests/Performance/AuditBudgetsTest | partly: measured with 5 million entries through the same query as the log (18 ms p99), not with 100 million |
| PERF-4 | Hold preview at most 2 s: estimate first, exact on confirm | `HoldService::preview` | T/HoldsAndRetentionTest | done |
| PERF-5 | Nightly sample at least 5% of days | `audit:verify-sample` | T/OperationsTest | done |
| A11Y-1 | Keyboard table, expansion announced, labelled old and new, icon and text | pages | B/audit.spec.ts (axe) | done |
| A11Y-2 | Erasure steps as headings and lists; second-person state announced | pages | B/privacy.spec.ts (axe) | done |
| A11Y-3 | Reports as tagged PDFs | dompdf | - | not done: the PDF tool in the project cannot write tagged PDFs; another one needs the owner's yes. The same report can be fetched as an accessible web page (D-14) |
| A11Y-4 | New-entry counts announced; masking tooltips focusable | pages | B/audit.spec.ts | done |
| L10N-1 | Sentence per action in en and am, key beside it in exports | `lang/*/audit_actions.php` | T/AuditMatrixTest | done: a native speaker has not read the Amharic |
| L10N-2 | Labels verbatim; UTC on hover; absolute time after 24 hours | `auditTime.ts` | B/audit.spec.ts | done |
| L10N-3 | Verification report in the tenant language with optional English annex | `Privacy/Erasure/ErasureReport` | P/ErasureRunTest | done |

## Duties from other documents and rulings

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| Doc01 FR-06/07 | Provisioning and settings entries keep working in the new model | `AuditLogger` | existing Foundation tests | done |
| Doc02 | Sign-in events; admin reset of two-step sign-in is high; machine tokens act as their service account | matrix, `AuditLogger` label | T/AuditMatrixTest, T/AuditEntryModelTest | done |
| Doc03 SEC-03 | A view of high-risk events | viewer preset "High visibility" | T/ViewerTest | done |
| Doc03 SEC-06 | Jobs as a user say both | `AuditOrigin` | T/AuditEntryModelTest | done |
| Doc04 SEC-05 | Transcript exports are entries | matrix `transcript.exported` | existing test, T/AuditMatrixTest | done |
| Doc04 T-08, EC-09 | Message retention with holds; held content leaves only by erasure | `messages:retention --dry-run`, holds | T/HoldsAndRetentionTest, existing retention tests | done |
| Doc05 FR-30 | Raw Telegram updates masked by this document's rules | `PayloadMasker` | T/PayloadMaskingTest | done |
| Doc06 BR-01, sec. 19 | Erasure wiring for tickets | `Tickets/Privacy/EraseTicketText` | P/ErasureRunTest | done |
| Doc08 SEC-02 | Merge, unlink, RG high | matrix | T/AuditMatrixTest | done |
| Doc08 SEC-04 | Erasure request becomes a workflow; reference ERA- kept | `Privacy/Erasure/ErasureRequests` | P/ErasureWorkflowTest, tests/Feature/Customers/CustomerExportTest | done |
| Doc08 sec. 8 | Audit tab on the profile | `Pages/Customers/Profile.vue` | B/customers-profile.spec.ts | done |
| Doc08 BR-03 | RG is absent, not locked | `EntryQuery` | T/ViewerTest | done |
| Doc09 SEC-05 | Kill switches and configuration publishes high | matrix | T/AuditMatrixTest | done |
| Doc10 SEC-04 | Visibility change and sanitizer override high; publish standard | matrix | T/AuditMatrixTest | done |
| Doc11 SEC-06 | Manual responsible-gaming diversion high; starvation standard | matrix | T/AuditMatrixTest | done |
| Doc12 SEC-06 | Rule on and off, SLA policy, field off, form publish | matrix | T/AuditMatrixTest | done |
| Doc13 | Widget publish, rollback, secret rotation high; visitor contexts leave with erasure | matrix, `EraseChatAddresses`, `WidgetIntake` | T/AuditMatrixTest, P/ErasureRunTest | done |
| Doc14 SEC-04, FR-20 | Opt-in restore, circuit reset, broadcast launch, credential change high | matrix | T/AuditMatrixTest | done |
| Doc14 [D17] | SMS texts and phones: erasure and masked paths | `Sms/Privacy/EraseSmsLog` | P/ErasureRunTest | done |
| Doc15 FR-16/17 | Report exports and schedules are entries | matrix when Doc 15 joins | gate | partly: waits for Doc 15, which is built on its own branch; the gate names each of its actions when the branches join (plan, section 6) |
| Doc16 SEC-01, BR-07 | Branding, flags, security settings, imports high; provenance line per setting | classify-up for security settings, `ObjectTimeline::settings`, `SettingProvenance.vue` | T/ObjectTimelineTest, gate | partly: waits for Doc 16: security settings raise themselves already; the line per setting is ready; Doc 16's own actions are named by the gate when the branches join |
| Doc18 FR-20 | Mismatch is a top alert; pending seal age alert | critical log, `ops:doctor` | T/OperationsTest | done: written to the log as critical and shown by `ops:doctor`; the alarm service is Doc 18's |
| Doc18 FR-26 | Backup expiry date from the backup catalogue | `Privacy/Erasure/BackupExpiry` | P/ErasureRunTest | partly: a configured period of 35 days until the list of backups exists |
| Doc18 FR-31 | Anchor storage | anchor drivers | T/OperationsTest | partly: the drivers are built; the storage account is the owner's |
| Doc19 FR-14 | The harness is the oracle for other tests | ledger | T/AuditMatrixTest | done |
| N-13 | Audit append-only, four eyes for erasure | see FR-11, SEC-04 | see FR-11, SEC-04 | done |
| R-D14-2.5 | No design exists; one design track for Docs 14 and 17 later | screens from existing pieces | - | partly: waits for a design: the screens follow the existing design system; a comparison with a design is not possible, because none exists |

## Screens and states

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| S-01 | Audit log: loading, empty, no match, results, expanded row, trace panel, error, mismatch banner, locked | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit.spec.ts, T/ViewerTest | done |
| S-02 | Investigations: empty, list, open, share, rename, delete, locked | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit.spec.ts, T/InvestigationsTest | done |
| S-03 | Holds: empty, list, create with preview, release with reason, released list | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit.spec.ts, T/HoldsAndRetentionTest | done |
| S-04 | Audit exports: list, running, ready, failed with retry, expired | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit.spec.ts, T/AuditExportTest | done |
| S-05 | Integrity: days with seals, last checks, anchor state | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit.spec.ts, T/OperationsTest | done |
| S-06 | Erasure requests: list, empty, filters by state | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/privacy.spec.ts, P/ErasureWorkflowTest | done |
| S-07 | Erasure request: review, conflicts, merged choice, own request, approve, reject, running, failed stage with retry, finished with report | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/privacy.spec.ts, P/ErasureWorkflowTest | done |
| S-08 | Customer data exports: running, ready with delivery note, failed, blocked, expired | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/privacy.spec.ts, P/ErasureWorkflowTest | done |
| S-09 | Profile Audit tab: loading, empty, entries, locked detail | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/customers-profile.spec.ts, T/ObjectTimelineTest | done |
| S-10 | Role, user, article, ticket and setting history | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | T/ObjectTimelineTest | partly: role, staff and article pages show it; for ticket and setting see FR-07 |
| S-11 | Request window for erasure on the profile (B4-S07) with source, scope and notes | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/privacy.spec.ts, P/ErasureWorkflowTest | done |
