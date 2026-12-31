# Session 17 checklist: Doc 17, line by line

Every numbered point of Doc 17, every duty that another document or ruling hands to it, and every screen with its states.
Paths are short: `Audit/` is `app/Domain/Audit/`, `Privacy/` is `app/Domain/Privacy/`, `T/` is `tests/Feature/Audit/`, `P/` is `tests/Feature/Privacy/`, `B/` is `tests/Browser/`.
Status now: 152 planned.


## Functional requirements

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| FR-01 | Entry holds actor with label, on-behalf-of, module, action, object with label, secondary objects, old, new, reason, visibility, IP, user agent, trace, time, chain fields | migration `audit_entry_model`, `app/Support/Audit/AuditLogger.php` | T/AuditEntryModelTest | planned |
| FR-02 | Write path: one table, one schema, never fails the business action because of the sink, no gaps, no doubles | `AuditLogger` (insert in the action's transaction, ADR 0071), `Audit/Chain/ChainWriter` | T/AuditEntryModelTest, T/ChainTest | planned |
| FR-03 | Coverage matrix in code, enforced: every key has an emission test; a mutation without an entry fails | `registries/audit-coverage.php`, `registries/audit-matrix.php`, `ci/audit-matrix.php`, `DeclareAuditAction` | T/AuditMatrixTest, gate `audit-matrix`, emission ledger | planned |
| FR-04 | PII rules: changed fields only, no message text, phones and emails masked except identity values, RG state and reason only | `Audit/Masking/PayloadMasker` | T/PayloadMaskingTest | planned |
| FR-05 | Two visibility classes; high also goes to the security feed within about a minute and carries the shield | matrix, `ChainWriter`, event `audit.high_visibility_recorded` | T/HighVisibilityFeedTest | planned |
| FR-06 | Viewer needs audit.view; export needs audit.export; RG entries need customers.rg_flag.view too; reads of high entries counted in one daily summary | `Audit/Reading/EntryQuery`, `AccessCounter` | T/ViewerAccessTest | planned |
| FR-07 | Object timelines on tickets, customers, roles, users, articles, settings; high entries elided there | `Audit/Reading/ObjectTimeline`, `EmbeddedTimeline.vue` | T/ObjectTimelineTest, B/audit-timelines | planned |
| FR-08 | Viewer: filters, table, old to new, metadata, linked objects, jump to object, jump to trace | `Pages/Admin/Audit/Log.vue`, `AuditLogController` | T/ViewerQueryTest, B/audit-viewer | planned |
| FR-09 | Saved investigations, shareable, exportable as one package | `Audit/Investigations` | T/InvestigationsTest | planned |
| FR-10 | Retention of at least 24 months; holds by tenant, actor, object, date range; held entries survive | `Audit/Holds`, `Audit/Retention/AuditRetention` | T/HoldsTest, T/AuditRetentionTest | planned |
| FR-11 | No UPDATE or DELETE for any application path; drops only by the maintenance role after hold checks; change-control mark in CI | migration `audit_entry_model`, `ci/migration-safety.php` | T/AuditPhysicsTest, tests/Isolation/GrantPhysicsTest | planned |
| FR-12 | Hash chain per company and UTC day; day seal; nightly sample; optional outside anchor | `Audit/Chain/*`, `Audit/Anchors/*` | T/ChainTest, T/AnchorTest | planned |
| FR-13 | `audit:verify` with a signed report; seal state per day in the viewer | `Console/Commands/Audit/AuditVerify`, `Audit/Chain/ChainVerifier` | T/ChainTest, T/VerifyCommandTest | planned |
| FR-14 | Customer data export: all classes, notes excluded, staff as roles, links limited in time, JSON and PDF | `Privacy/SubjectExport/*` | P/SubjectExportTest | planned |
| FR-15 | Erasure: request, second person, review with counts and kept items, staged run, verification report | `Privacy/Erasure/*` | P/ErasureWorkflowTest, P/ErasureRunTest | planned |
| FR-16 | Open tickets block; holds conflict and a person decides; RG history goes; aggregates stay; merge snapshots go | `Privacy/Erasure/ErasurePlanner` | P/ErasureConflictsTest | planned |
| FR-17 | Exports of filters, investigation, object timeline, verification report as CSV and PDF with watermark; each is an entry | `Audit/Exports/*` | T/AuditExportTest | planned |
| FR-18 | The eleven events about the audit system, all high | `EventCatalog`, coverage registry | T/AuditMatrixTest, T/SelfAuditTest | planned |

## Non-functional requirements

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| NFR-01 | Write adds at most 2 ms p99 | `AuditLogger` | tests/Performance/AuditPerformanceTest | planned |
| NFR-02 | 500 entries a second with lag alert; viewer at most 800 ms p95 over 100 million | indexes, `ops:doctor` line | tests/Performance/AuditPerformanceTest | planned |
| NFR-03 | Seal within 5 minutes of day close; nightly check within 30 minutes | schedule in `routes/console.php` | T/ChainTest | planned |
| NFR-04 | Subject export within 10 minutes and erasure within 60 minutes for 10,000 messages, with progress | `Privacy/*` | P/PrivacyPerformanceTest | planned |
| NFR-05 | Zero gaps: a committed action has its entry; writer killed mid-burst reconciles | trigger and queue table | T/ChainTest (kill mid-burst) | planned |
| NFR-06 | A new high-risk permission, setting or notification category cannot ship without a mapping | `ci/audit-matrix.php` | T/AuditMatrixTest | planned |

## User stories

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| US-01 | Officer answers "every change to responsible-gaming handling this quarter" with one investigation and a sealed export | investigations, exports | T/AuditExportTest, B/audit-viewer | planned |
| US-02 | Admin follows one trace across rule, agent and setting | trace view | T/ViewerQueryTest | planned |
| US-03 | High entries stream to monitoring; nobody can rewrite yesterday | feed, chain | T/HighVisibilityFeedTest, T/ChainTest | planned |
| US-04 | Two staff review an erasure; the customer gets a report | erasure | P/ErasureWorkflowTest, B/erasure | planned |
| US-05 | An agent sees "changed by Sara, yesterday" without the full trail | `EmbeddedTimeline.vue` | T/ObjectTimelineTest | planned |
| US-06 | The build names a mutation the matrix does not know | gate | T/AuditMatrixTest | planned |
| US-07 | QA uses the matrix as its list of expected entries | `tests/Support/AuditLedger.php` | T/AuditMatrixTest | planned |

## Business rules

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| BR-01 | Append-only; a correction is a new entry that points to the wrong one | `corrects` column, `AuditLogger::correct` | T/AuditPhysicsTest | planned |
| BR-02 | The log records itself | coverage keys `audit.*`, `erasure.*`, `subject_export.*` | T/SelfAuditTest | planned |
| BR-03 | Erasure is honest: kept items justified, backup delay stated | `VerificationReport` | P/ErasureRunTest | planned |
| BR-04 | Everything writes, few read | permissions, object timelines | T/ViewerAccessTest, T/ObjectTimelineTest | planned |
| BR-05 | System, AI and machine actors are named as such; jobs say for whom | `AuditActor`, `AuditLogger` | T/AuditEntryModelTest | planned |
| BR-06 | Modules may classify up, never down | `AuditLogger` visibility floor | T/AuditMatrixTest | planned |
| BR-07 | History stays readable after renames, merges, erasures | label snapshots | T/AuditEntryModelTest, P/ErasureRunTest | planned |

## Technical requirements

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| T-01 | Monthly partitions, the five indexes, seals, holds, erasure and export tables | migrations of 2027_01_01 | T/AuditStorageTest | planned |
| T-02 | Matrix as the fourth registry, throws in dev and CI | `Audit/Registry/AuditMatrix` | T/AuditMatrixTest | planned |
| T-03 | Ordered single writer per company; same insert code for sign-in events | `ChainWriter`, `ChainAuditEntries` job | T/ChainTest | planned |
| T-04 | Seal job, versioned canonical form with dual hash, two anchor drivers | `Canonicalizer`, `DaySealer`, `Anchors` | T/ChainTest, T/AnchorTest | planned |
| T-05 | Erasure stages with checkpoints, counted hooks owned by modules, backup date | `Privacy/Erasure/Stages/*` | P/ErasureRunTest | planned |
| T-06 | Collectors per class; media links made at download | `Privacy/SubjectExport/Collectors/*` | P/SubjectExportTest | planned |
| T-07 | Elision per key, applied in the query | `EntryQuery` | T/ViewerAccessTest | planned |
| T-08 | Contract tests: gate pair, chaos, tamper, erasure per class, elision per role, export marks | the test files of this list | see AC-01 to AC-07 | planned |

## Security requirements

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| SEC-01 | A standing test tries UPDATE and DELETE as the app role | - | tests/Isolation/GrantPhysicsTest, T/AuditPhysicsTest | planned |
| SEC-02 | Granting audit.view or audit.export is itself high; daily reading summary | `AuditLogger` classify-up, `AccessCounter` | T/ViewerAccessTest | planned |
| SEC-03 | Exports: watermark, parameters, SHA-256 list, list named in the entry | `Audit/Exports/ExportPackage` | T/AuditExportTest | planned |
| SEC-04 | No setting can switch the second person off | CHECK, `ci/registry` rule | P/ErasureWorkflowTest | planned |
| SEC-05 | Anchor credentials can only write | `Anchors/S3ObjectLockAnchor`, runbook | T/AnchorTest | planned |
| SEC-06 | A trace shows only what the reader may see and counts the rest | `EntryQuery::trace` | T/ViewerAccessTest | planned |

## Edge cases

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| EC-01 | Chain order is the writer's order, not the clock | `ChainWriter` | T/ChainTest | planned |
| EC-02 | A day with nothing is sealed with 0 | `DaySealer` | T/ChainTest | planned |
| EC-03 | A hold made seconds before the drop wins | `AuditRetention` (check inside the drop transaction) | T/AuditRetentionTest | planned |
| EC-04 | Merged customer: both scopes shown, a person decides | `ErasurePlanner` | P/ErasureConflictsTest | planned |
| EC-05 | Erasure against a hold: recorded human decision naming both | `ErasurePlanner` | P/ErasureConflictsTest | planned |
| EC-06 | Oversized payload becomes a summary linked by trace | `AuditLogger` | T/PayloadMaskingTest | planned |
| EC-07 | Two canonical versions side by side | `Canonicalizer` | T/ChainTest | planned |
| EC-08 | Losing audit.view stops the next request; investigations stay but locked; nothing cached | `AuditLogController` | T/ViewerAccessTest | planned |
| EC-09 | Missing field: throws in dev and CI, flagged entry and alert in production | `AuditLogger` | T/AuditEntryModelTest | planned |
| EC-10 | No data export while the same customer is being erased | `SubjectExports` | P/SubjectExportTest | planned |
| EC-11 | Feed down: entries still write, feed catches up | outbox event | T/HighVisibilityFeedTest | planned |
| EC-12 | Mismatch: compare with backup and anchor first | `docs/runbooks/audit-mismatch.md` | T/VerifyCommandTest (runbook named in the alert) | planned |

## Failure scenarios

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| FS-01 | Chain writer down: business unaffected, lag alert, order kept on catch-up | queue table, `ops:doctor` | T/ChainTest | planned |
| FS-02 | Seal failure: day stays pending, never shown as sealed, alert by age | `DaySealer`, `ops:doctor` | T/ChainTest | planned |
| FS-03 | Erasure stage error: checkpoint, retry, partial report, never claims completion | `ErasureRunner` | P/ErasureRunTest | planned |
| FS-04 | Anchor down: seals wait, delay named in reports | `AnchorSeals` | T/AnchorTest | planned |
| FS-05 | Partitions made 6 months ahead, monitored | `AuditPartitions`, `partitions:check` | T/AuditStorageTest | planned |

## Success scenarios

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| SS-01 | Regulator gets an export and a verification report and checks seals against the anchor | exports, `audit:verify` | T/AuditExportTest, T/AnchorTest | planned |
| SS-02 | Trace rebuilds a chain of causes across modules | trace view | T/ViewerQueryTest | planned |
| SS-03 | Full erasure with one conflict decided by a person | erasure | P/ErasureConflictsTest | planned |
| SS-04 | The gate stops an operation without a mapping | gate | T/AuditMatrixTest | planned |

## Acceptance criteria

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| AC-01 | Matrix cross-check green; harness for every module with exact entries | gate, ledger | T/AuditMatrixTest | planned |
| AC-02 | Grant test; correction entry is the only correction; no mutation endpoint | - | T/AuditPhysicsTest | planned |
| AC-03 | Chain round trip, tamper at the exact place, kill mid-burst, two versions | - | T/ChainTest | planned |
| AC-04 | Access and elision per role | - | T/ViewerAccessTest, T/ObjectTimelineTest | planned |
| AC-05 | Erasure per class with counts, second person, conflicts, backup date | - | P/Erasure*Test | planned |
| AC-06 | Subject export complete, notes out, staff names out, checksums, limited links | - | P/SubjectExportTest | planned |
| AC-07 | Export marks, export of an export, hold cycle with the race | - | T/AuditExportTest, T/HoldsTest, T/AuditRetentionTest | planned |
| AC-08 | Speed over 100 million; timelines; burst | - | tests/Performance/AuditPerformanceTest | planned |
| AC-09 | A bad entry is written flagged with an alert | - | T/AuditEntryModelTest | planned |
| AC-10 | Sentences in English and Amharic for every key, stable keys in exports | `lang/*/audit_actions.php` | T/ActionSentencesTest | planned |

## Risks

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| R-01 | Coverage rot | gate and ledger | T/AuditMatrixTest | planned |
| R-02 | Volume cost | changed fields only, summaries, partitions, retention | T/PayloadMaskingTest | planned |
| R-03 | Rubber-stamp erasure | second person, review with counts and written reasons | P/ErasureWorkflowTest | planned |
| R-04 | Integrity theatre | nightly sample, seal column, alarm | T/VerifyCommandTest | planned |
| R-05 | A privileged reader misuses access | reading summary, RG double gate | T/ViewerAccessTest | planned |

## Section 8: UX

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| UX-1 | Filter bar with grouped action picker and search; shields; diffs; trace overlay; seal line per day | `Pages/Admin/Audit/Log.vue` | B/audit-viewer | planned |
| UX-2 | Investigations list with owner and shared marks, "+14 new entries" | `Pages/Admin/Audit/Investigations.vue` | T/InvestigationsTest, B/audit-viewer | planned |
| UX-3 | Holds: active table, count estimate, release with reason, preview when creating | `Pages/Admin/Audit/Holds.vue` | T/HoldsTest, B/audit-holds | planned |
| UX-4 | Erasure: request, review, approval with the second-person line, progress, report and PDF | `Pages/Admin/Privacy/*` | B/erasure | planned |
| UX-5 | Subject export: request, progress, download, how staff hand it over | `ExportModal.vue`, `Pages/Admin/Privacy/Exports.vue` | B/erasure | planned |
| UX-6 | Embedded timelines look the same everywhere | `EmbeddedTimeline.vue` | B/audit-timelines | planned |
| UX-7 | Loading, empty, error, mismatch banner with runbook link, retry with reference, elided line | all pages | B/audit-viewer, B/erasure | planned |

## Section 9: UI

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| UI-1 | Amber shield with text; RG rows never render without both permissions | `VisibilityShield.vue` | B/audit-viewer | planned |
| UI-2 | Old red tint, new green tint, copyable, masked value with tooltip | `FieldDiff.vue` | B/audit-viewer | planned |
| UI-3 | Seal sealed, pending, mismatch with text | `SealBadge.vue` | B/audit-viewer | planned |
| UI-4 | Actor chip with type glyph; "System for Sara" | `ActorChip.vue` | B/audit-viewer | planned |
| UI-5 | "Legal retention" badge apart from the erased classes | `Pages/Admin/Privacy/Erasure.vue` | B/erasure | planned |
| UI-6 | Monospace ids with copy; trace links | `CopyId.vue` | B/audit-viewer | planned |
| UI-7 | Viewer from tablet up, timelines everywhere, dark and light, reduced motion | all pages | B/audit-viewer | planned |

## Sections 12 to 14

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| PERF-1 | Budgets with an erasure and two exports at once, 100 million rows | - | tests/Performance/AuditPerformanceTest | planned |
| PERF-2 | Chain at most 0.1 ms an entry | `Canonicalizer` | tests/Performance/AuditPerformanceTest | planned |
| PERF-3 | Embedded timeline at most 150 ms p95 | index | tests/Performance/AuditPerformanceTest | planned |
| PERF-4 | Hold preview at most 2 s: estimate first, exact on confirm | `HoldService::preview` | T/HoldsTest | planned |
| PERF-5 | Nightly sample at least 5% of days | `audit:verify-sample` | T/VerifyCommandTest | planned |
| A11Y-1 | Keyboard table, expansion announced, labelled old and new, icon and text | pages | B/audit-viewer (axe) | planned |
| A11Y-2 | Erasure steps as headings and lists; second-person state announced | pages | B/erasure (axe) | planned |
| A11Y-3 | Reports as tagged PDFs | dompdf | - | planned |
| A11Y-4 | New-entry counts announced; masking tooltips focusable | pages | B/audit-viewer | planned |
| L10N-1 | Sentence per action in en and am, key beside it in exports | `lang/*/audit_actions.php` | T/ActionSentencesTest | planned |
| L10N-2 | Labels verbatim; UTC on hover; absolute time after 24 hours | `auditTime.ts` | B/audit-viewer | planned |
| L10N-3 | Verification report in the tenant language with optional English annex | `VerificationReport` | P/ErasureRunTest | planned |

## Duties from other documents and rulings

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| Doc01 FR-06/07 | Provisioning and settings entries keep working in the new model | `AuditLogger` | existing Foundation tests | planned |
| Doc02 | Sign-in events; admin reset of two-step sign-in is high; machine tokens act as their service account | matrix, `AuditLogger` label | T/AuditMatrixTest, T/AuditEntryModelTest | planned |
| Doc03 SEC-03 | A view of high-risk events | viewer preset "High visibility" | T/ViewerQueryTest | planned |
| Doc03 SEC-06 | Jobs as a user say both | `AuditLogger::onBehalfOf` | T/AuditEntryModelTest | planned |
| Doc04 SEC-05 | Transcript exports are entries | matrix `transcript.exported` | existing test, T/AuditMatrixTest | planned |
| Doc04 T-08, EC-09 | Message retention with holds; held content leaves only by erasure | `messages:retention --dry-run`, holds | T/HoldsTest, existing retention tests | planned |
| Doc05 FR-30 | Raw Telegram updates masked by this document's rules | `PayloadMasker` | T/PayloadMaskingTest | planned |
| Doc06 BR-01, sec. 19 | Erasure wiring for tickets | `Stages/TicketStage` | P/ErasureRunTest | planned |
| Doc08 SEC-02 | Merge, unlink, RG high | matrix | T/AuditMatrixTest | planned |
| Doc08 SEC-04 | Erasure request becomes a workflow; reference ERA- kept | `ExportController::initiateErasure` | P/ErasureWorkflowTest, tests/Feature/Customers/CustomerExportTest | planned |
| Doc08 sec. 8 | Audit tab on the profile | `Pages/Customers/Profile.vue` | B/audit-timelines | planned |
| Doc08 BR-03 | RG is absent, not locked | `EntryQuery` | T/ViewerAccessTest | planned |
| Doc09 SEC-05 | Kill switches and configuration publishes high | matrix | T/AuditMatrixTest | planned |
| Doc10 SEC-04 | Visibility change and sanitizer override high; publish standard | matrix | T/AuditMatrixTest | planned |
| Doc11 SEC-06 | Manual responsible-gaming diversion high; starvation standard | matrix | T/AuditMatrixTest | planned |
| Doc12 SEC-06 | Rule on and off, SLA policy, field off, form publish | matrix | T/AuditMatrixTest | planned |
| Doc13 | Widget publish, rollback, secret rotation high; visitor contexts leave with erasure | matrix, `Stages/WidgetStage` | T/AuditMatrixTest, P/ErasureRunTest | planned |
| Doc14 SEC-04, FR-20 | Opt-in restore, circuit reset, broadcast launch, credential change high | matrix | T/AuditMatrixTest | planned |
| Doc14 [D17] | SMS texts and phones: erasure and masked paths | `Stages/SmsStage` | P/ErasureRunTest | planned |
| Doc15 FR-16/17 | Report exports and schedules are entries | matrix when Doc 15 joins | gate | planned |
| Doc16 SEC-01, BR-07 | Branding, flags, security settings, imports high; provenance line per setting | classify-up for security settings, provenance reader | T/ObjectTimelineTest, gate | planned |
| Doc18 FR-20 | Mismatch is a top alert; pending seal age alert | critical log, `ops:doctor` | T/VerifyCommandTest | planned |
| Doc18 FR-26 | Backup expiry date from the backup catalogue | `Privacy/Erasure/BackupExpiry` | P/ErasureRunTest | planned |
| Doc18 FR-31 | Anchor storage | anchor drivers | T/AnchorTest | planned |
| Doc19 FR-14 | The harness is the oracle for other tests | ledger | T/AuditMatrixTest | planned |
| N-13 | Audit append-only, four eyes for erasure | see FR-11, SEC-04 | see FR-11, SEC-04 | planned |
| R-D14-2.5 | No design exists; one design track for Docs 14 and 17 later | screens from existing pieces | - | planned |

## Screens and states

| Id | What it asks | Where built | Which test proves it | Status |
|---|---|---|---|---|
| S-01 | Audit log: loading, empty, no match, results, expanded row, trace panel, error, mismatch banner, locked | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit-viewer | planned |
| S-02 | Investigations: empty, list, open, share, rename, delete, locked | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit-viewer | planned |
| S-03 | Holds: empty, list, create with preview, release with reason, released list | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit-holds | planned |
| S-04 | Audit exports: list, running, ready, failed with retry, expired | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit-holds | planned |
| S-05 | Integrity: days with seals, last checks, anchor state | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit-holds | planned |
| S-06 | Erasure requests: list, empty, filters by state | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/erasure | planned |
| S-07 | Erasure request: review, conflicts, merged choice, own request, approve, reject, running, failed stage with retry, finished with report | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/erasure | planned |
| S-08 | Customer data exports: running, ready with delivery note, failed, blocked, expired | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/erasure | planned |
| S-09 | Profile Audit tab: loading, empty, entries, locked detail | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit-timelines | planned |
| S-10 | Role, user, article, ticket and setting history | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/audit-timelines | planned |
| S-11 | Request window for erasure on the profile (B4-S07) with source, scope and notes | `Pages/Admin/Audit`, `Pages/Admin/Privacy`, embedded | B/erasure | planned |
