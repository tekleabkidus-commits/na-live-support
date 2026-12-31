# Session 15 — the checklist for Document 15 (Reporting, Analytics & Dashboards)

One line for every numbered requirement of Document 15, for every duty another document hands to it, and for every row of the approved design checklist `B5-S00-checklist-v3`. Each line names the code and the test that proves it. “Partly” always says what is missing and what it waits for.

**Count: 89 requirements + 31 handed-over duties + 166 design rows = 286 lines.** ○ planned: 286


## Functional requirements (§4)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| FR-01 | Registry entry = {key (stable, e.g. tickets.frt.median), family, i18n label + description, formula (normative text + implementation ref), source events/tables, unit, aggregations allowed (sum/avg/median/p90/count/rate), dimensions allowed (time grain, department, queue, team, agent, channel, language, tag, priority, template, gateway…), business-hours variant (yes/no — where yes, both calendar and business-hours values exist as distinct keys), exclusions (spam per Doc 06 FR-09/AC-06, sandbox/test per Docs 05/13/14 test-mode rules — both mandatory platform-wide), scope behavior (how Doc 03 scopes filter it), privacy class (aggregate / per_agent — the latter gated by reports.agents.individual), version}. | ○ planned |  |  |
| FR-02 | v1 metric set (keys per family; formulas in the registry, headline definitions normative here): - Agent: handled, resolved, reopened-rate, escalated, FRT (first agent_first_response_at − opened, Doc 06 FR-24), avg response time, resolution time, CSAT avg/count, AI-assist usage (Copilot inserts per Doc 09 FR-16), active time (activity-event derived per Doc 07 BR-06 — never status-clock), tickets-per-active-hour. - Team/Queue: volume in/out, backlog + age profile (open-family buckets), SLA attainment per stage, utilization, workload balance (max/min assigned ratio), throughput, wait p50/p90 (queued→assigned). - Customer: created/closed, repeat-contact rate (contacts per resolution), top intents (Doc 09 classifications), satisfaction distribution, deflection (Doc 10 FR-12 attribution: KB view/citation → no ticket in-conversation within 24 h). - AI: resolution rate (AI-resolved / AI-touched), handoff rate + reasons distribution, reopen-after-AI, CSAT(AI) vs CSAT(human) — always rendered together with resolution rate (the honest triad, Doc 09 R-06), confidence calibration buckets, top unanswerable intents, token cost per resolution. - Telegram: messages in/out, delivery success/failure by class, media volume, active conversations, per-connection health history, window expiries + re-engagement conversion (SMS sent → customer returned, the Doc 05/14 loop measured), calibration telemetry (Doc 05 FR-21). - Live Chat: loads, opens, chats started, AI-resolved, handoffs, queue-wait actual vs banded estimate honesty check, widget error rate (Doc 13 beacons), proactive conversion. - SMS: sent/delivered/undelivered/expired by gateway+country, cost by template/gateway, opt-out rate, guard-skip distribution, DLR latency, missing-DLR rate (the Doc 14 FS-03 health signal). - SLA: attainment per policy/stage/priority, breach count + time-to-breach distribution, pause-time composition (which pause reasons consume clock), warning→save rate (warned then met). | ○ planned |  |  |
| FR-03 | Governance: new metrics enter via registry change control (owner sign-off, fixture required — the Doc 01 R-03 pattern); keys never renamed (deprecate + replace); every metric’s hover shows label, formula sentence, exclusions, and business-hours mode (“First response time = …, business hours per the Payments calendar, spam and test traffic excluded”). | ○ planned |  |  |
| FR-04 | Historical tier: consumers of the Doc 01 event stream project into reports_aggregates (metric, dimension tuple, hour bucket, value) with idempotent upserts keyed by event ids; late events (backlog drains, Doc 06 FS-02) correct affected buckets (re-aggregation of touched hours); raw events retained per Doc 01 NFR-07 enabling full rebuilds. | ○ planned |  |  |
| FR-05 | Realtime tier: Redis counters/sets maintained by the same consumers for the live dashboard’s window (now-state + trailing 60 min): agents by status, active chats, queue depths + oldest waits (Doc 11’s ZSETs read directly), SLA at-risk/breach counts, alert feed; realtime values are *approximate by contract* (labeled “live”) and never the source for historical reports (the two tiers answer different questions and are never mixed in one widget). | ○ planned |  |  |
| FR-06 | Reconciliation: nightly checker recomputes a sample of aggregate buckets from raw events (drift alert per Doc 07 NFR-07 pattern); the Doc 06 AC-09 / Doc 12 AC-03 golden fixtures run against the dictionary in CI (the shared-fixture contract realized); full-rebuild runbook (Doc 18) with per-metric rebuild support. | ○ planned |  |  |
| FR-07 | Prebuilt report pages per family (FR-02’s content as designed pages): each = header KPI row + primary chart + breakdown table, with the global filter bar (date range with comparison period, department, queue, team, agent [gated], channel, language, tag, priority; family-specific: policy, template, gateway, bot/connection, widget); date semantics: tenant timezone, inclusive ranges, grain auto (hour ≤ 3 d, day ≤ 90 d, week/month beyond), comparison renders as delta chips. | ○ planned |  |  |
| FR-08 | Drill-down: every aggregate number links to its constituent list (tickets/messages/sends) rendered through Doc 07’s list components with the metric’s filter context applied — capped at 10k with export-instead guidance; drill-down respects the viewer’s scope even where the aggregate was computed tenant-wide for privileged viewers (documented duality: an All-scope manager drilling into a number sees everything; a Department-scope lead viewing a shared dashboard sees the number recomputed to their scope — see FR-15). | ○ planned |  |  |
| FR-09 | The AI daily digest (Doc 09 FR-17) and anomaly alerts render in a Reports-home feed panel with links into the relevant report at the relevant range. | ○ planned |  |  |
| FR-10 | Layout (the Doc 11/Doc 07 contracts rendered): KPI strip (waiting, oldest wait, active chats, agents online, SLA at-risk, breaches today) → queue table (per Doc 11 §8: depth, oldest, eligible/online, throughput sparkline, drag-reassign) → agent grid (status + attribution per Doc 07 FR-28, active load, time-in-status, today’s handled/resolved/CSAT [per-agent gate applies], monitor/whisper entry points per Doc 03 supervision.*) → live alert feed (SLA warnings/breaches, window expiries, routing no-skill-match, channel health changes, AI anomalies, gateway circuits — each actionable with its deep link). | ○ planned |  |  |
| FR-11 | Interactions: everything Doc 11 FR-15 (reassign, pull-in, force status, broadcast note) executes from here with the owning module’s semantics; monitor/whisper opens the conversation in the Doc 07 thread with a supervision banner (whisper messages are internal-note-typed — Doc 04 BR-01 keeps them structurally undeliverable). | ○ planned |  |  |
| FR-12 | TV mode: any dashboard (incl. this one) full-screens with auto-refresh, rotating pages (config), large-type tokens, and no interactive affordances (display-only; a TV session holds no privileged interaction surface — SEC-04). | ○ planned |  |  |
| FR-13 | Dashboard = {name, layout (12-col grid, drag/resize), widgets[], sharing (private / team / tenant; share requires reports.dashboards.share), tv_config (rotation, refresh)}. Widget = {type: kpi_card / line / bar / pie / table / heatmap(hour×day) / leaderboard / activity_feed, metric key(s) from the dictionary, dimensions/filters, comparison period, realtime/historical tier flag (type-constrained: activity_feed and now-state KPIs = realtime; charts = historical), display options (targets/thresholds with color bands, units)}. Widgets validate against the registry (a metric’s allowed aggregations/dimensions constrain the editor — invalid combinations are unbuildable, not error-prone). | ○ planned |  |  |
| FR-14 | Leaderboards render per-agent metrics only for viewers holding reports.agents.individual; shared dashboards containing gated widgets show a “restricted widget” placeholder to unentitled viewers (never partial data). | ○ planned |  |  |
| FR-15 | Shared-dashboard scope semantics: widgets recompute per viewer’s scope (the FR-08 duality) — a tenant-shared “Department performance” dashboard is safe by construction; the editor previews “as: me / as: role X” for share-sanity checks. | ○ planned |  |  |
| FR-16 | Exports: any report/dashboard → PDF (rendered snapshot with filters + generation stamp + requesting-user watermark), Excel/CSV (tabular per widget/table with the dictionary keys as headers alongside localized labels); reports.export (high) gates all; every export audited (Doc 17) with parameters. | ○ planned |  |  |
| FR-17 | Schedules: {report/dashboard, filters, cadence (daily/weekly/monthly at tenant-timezone time), format, recipients (staff users/roles — delivery via Doc 16 notification/email)}; reports.schedule gates; scheduled outputs render under the *schedule owner’s* scope frozen at save (owner deactivation pauses the schedule with an alert — no orphaned-privilege exports); each delivery audited. | ○ planned |  |  |
| FR-18 | Report API (GET /v1/reports/{key} per Doc series API catalog): dictionary-resolved, same scope rules, same exclusions — the API is a consumer, never a bypass. | ○ planned |  |  |

## Non-functional (§5)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| NFR-01 | Historical report page ≤ 1.5 s p75 warm (aggregate reads only — never raw-event scans in the request path); 13-month range renders within budget via monthly rollups layered over hourly. | ○ planned |  |  |
| NFR-02 | Realtime tiles update ≤ 2 s from source event (Reverb push); the live dashboard sustains 50 concurrent supervisor sessions per tenant. | ○ planned |  |  |
| NFR-03 | Aggregation lag ≤ 60 s p95 from event to queryable bucket (Doc 01 outbox lag budgets inherited + projector budget). | ○ planned |  |  |
| NFR-04 | Drill-down list first page ≤ 800 ms p95. | ○ planned |  |  |
| NFR-05 | Export generation: PDF ≤ 30 s, Excel 100k rows ≤ 60 s, async with progress + notification. | ○ planned |  |  |
| NFR-06 | Reconciliation: nightly sample drift = 0 tolerance (any drift alerts and blocks the “verified” badge shown on report pages — an honest freshness/integrity indicator). | ○ planned |  |  |
| NFR-07 | The exclusion rules (spam, test) are enforced in the projection layer once — no per-report reimplementation (single-point correctness). | ○ planned |  |  |

## User stories (§6)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| US-01 | As an operations manager, FRT on my Monday report equals FRT in my custom dashboard equals FRT in the export — always, provably. | ○ planned |  |  |
| US-02 | As a supervisor, the live board shows the floor as it is right now, and every alarming number is one click from the tickets behind it. | ○ planned |  |  |
| US-03 | As a team lead with department scope, the tenant-shared dashboard shows *my department’s* truth, not a forbidden peek at others. | ○ planned |  |  |
| US-04 | As an operator admin, I hover any metric and read exactly what it means, what’s excluded, and which calendar it uses. | ○ planned |  |  |
| US-05 | As a QA-conscious manager, agent leaderboards exist for those entitled — and agents aren’t ranked on a wall-TV that anyone walks past (restricted widgets stay restricted in TV mode). | ○ planned |  |  |
| US-06 | As a finance reviewer, the AI cost-per-resolution and SMS cost-per-template reports let me steer spend monthly. | ○ planned |  |  |
| US-07 | As the platform team, when a manager disputes a number, the golden fixtures and drill-down settle it in minutes, not meetings. | ○ planned |  |  |

## Business rules (§7)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| BR-01 | One dictionary, no exceptions: any surface displaying a metric resolves it through the registry — hardcoded formulas in UI or exports are a build-gate violation (CI grep + the fixture suite). | ○ planned |  |  |
| BR-02 | Spam and sandbox never count (FR-01 exclusions) — platform-wide, non-configurable (Doc 06 AC-06’s contract lands here). | ○ planned |  |  |
| BR-03 | Live and historical never blend: a widget is one tier; “now” numbers are labeled live and excluded from exports’ historical claims. | ○ planned |  |  |
| BR-04 | Per-person metrics are a privilege (reports.agents.individual), not a default — team aggregates are the universal currency; the gate applies uniformly (reports, dashboards, leaderboards, drill-downs, exports, API, TV). | ○ planned |  |  |
| BR-05 | The honest triad ships together (Doc 09 R-06): AI resolution rate is never displayable without CSAT(AI) and reopen-after-AI adjacent (registry-enforced companion metrics on the widget type). | ○ planned |  |  |
| BR-06 | Numbers must be explainable: no metric ships without drill-down or (for rates) numerator/denominator drill-downs; “trust us” aggregates are prohibited. | ○ planned |  |  |
| BR-07 | Active time derives from activity events, never status clocks (Doc 07 BR-06’s anti-surveillance stance carried into measurement). | ○ planned |  |  |

## Technical (§10)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| T-01 | Registry: code-defined metric classes (key, metadata, an aggregate-query builder, a drill-down query builder, fixture refs) — the single implementation each consumer calls; CI asserts every registered key has fixtures and every rendered metric traces to a registry call (BR-01 gates). | ○ planned |  |  |
| T-02 | Projection: Horizon consumers per family on the Doc 01 stream → idempotent hourly upserts (ON CONFLICT accumulate with event-id dedupe sets per bucket in Redis, spilled to a processed-ids table for replay safety); monthly rollup job layers long-range performance; late-event correction re-runs touched buckets (FR-04). | ○ planned |  |  |
| T-03 | Realtime: the same consumers increment Redis structures (counters, ZSETs) with TTL’d correction from periodic truth-syncs (Doc 11’s queue state read directly rather than duplicated); Reverb channel tenant.{id}.supervisor per Doc 07’s protocol. | ○ planned |  |  |
| T-04 | Query layer: report/page/dashboard/API/export all call MetricQuery(key, range, grain, dims, filters, viewer) — viewer carries Doc 03 scope + the per-agent gate; scope application happens in the builder (indexed dimension predicates), never post-filtering in PHP. | ○ planned |  |  |
| T-05 | Exports: Browsershot renders report routes in an export mode (server-side session with the requester’s frozen scope token); Excel via Laravel Excel streaming writers; schedule runner on the reports queue with the FR-17 owner-scope freeze implemented as a stored scope snapshot validated at run (owner still active + still holds the permissions → else pause). | ○ planned |  |  |
| T-06 | Drift tooling: the nightly sampler (FR-06), the golden-fixture CI suite (Docs 06/12 shared corpora executed through T-01 builders), and a rebuild {metric} {range} operator command (Doc 18 runbook). | ○ planned |  |  |
| T-07 | Dashboard storage: layout + widget configs jsonb validated against the registry at save and at render (a metric deprecated later renders the widget in a “needs update” state with the replacement suggested). | ○ planned |  |  |
| T-08 | Contract tests: dictionary formula fixtures per metric (golden inputs → exact values), exclusion enforcement (spam/test corpora produce zero deltas), scope duality (FR-08/15 matrices), the honest-triad companion rule, per-agent gate uniformity across all seven surfaces (BR-04 list), live-vs-historical tier separation, late-event correction, TV-mode privilege absence. Data flow (text diagram): Doc 01 event stream ──► family projectors ├─ hourly aggregates (idempotent upserts; late-event corrections; monthly rollups) └─ realtime Redis (counters/ZSET reads) ──► Reverb ──► live dashboard consumers (pages · dashboards · exports · schedules · API · digests) └──► MetricQuery(registry key, …, viewer{scope, gates}) ──► one truth nightly sampler + golden fixtures + rebuild command = integrity net | ○ planned |  |  |

## Security (§11)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| SEC-01 | Scope enforcement in the query builder (T-04) with the Doc 03 fixtures reused; the API (FR-18) and exports (T-05) share it — no consumer-side filtering. | ○ planned |  |  |
| SEC-02 | The per-agent gate (BR-04) is asserted across all seven surfaces by the T-08 uniformity test; drill-downs from team aggregates elide agent columns for unentitled viewers. | ○ planned |  |  |
| SEC-03 | Exports watermarked + audited with full parameters (Doc 17); scheduled exports carry the owner-scope freeze (FR-17) preventing privilege time-travel. | ○ planned |  |  |
| SEC-04 | TV mode sessions are display-only tokens (no mutation endpoints authorized) — a lobby screen is not an attack surface; restricted widgets stay placeholders in TV. | ○ planned |  |  |
| SEC-05 | Realtime channels re-authorize on subscribe per Doc 07 SEC-01; supervisor-feed alerts elide out-of-scope object details (names → “a ticket in Payments” pattern where scope lacks). | ○ planned |  |  |
| SEC-06 | Cost/spend metrics (ai cost, SMS cost) are reports.view-gated per Doc 14 SEC-06 alignment; rate-card details remain in their owning admin screens. | ○ planned |  |  |

## Edge cases (§15)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| EC-01 | Timezone-DST tenants: hourly buckets are UTC; presentation maps to tenant timezone (a “25-hour day” renders honestly on transition dates; fixtures include them — Doc 06 R-03 family). | ○ planned |  |  |
| EC-02 | A ticket merged (Doc 06 FR-20): source’s metrics contribution follows the merge contract (one body of work — merged tickets excluded from resolved-counts as superseded, contacts still counted; the registry documents it and the Doc 06 SS-02 scenario reconciles). | ○ planned |  |  |
| EC-03 | Spam unmarked on day 6 (Doc 06 FR-09) → the restoration event triggers bucket corrections (FR-04’s late-event path) — the AC-06 contract from Doc 06 lands here mechanically. | ○ planned |  |  |
| EC-04 | An agent moves teams mid-month → dimensional attribution follows the event-time team (historical truth), not current membership; the team report’s hover states this. | ○ planned |  |  |
| EC-05 | A dashboard shared to a role later losing report permissions → viewers get the restricted placeholder page (never stale cached data); the owner sees a share-health warning. | ○ planned |  |  |
| EC-06 | Deprecated metric in an old scheduled export → schedule pauses with the needs-update state (T-07) and an owner notification — silent formula swaps are prohibited (keys never repurposed, FR-03). | ○ planned |  |  |
| EC-07 | A 10k+ drill-down (FR-08 cap) → capped list + “export the full set” path with the async pipeline; the cap is stated, not silent truncation. | ○ planned |  |  |
| EC-08 | Realtime counter drift (missed decrement) → the periodic truth-sync (T-03) corrects within its interval; the live label’s approximate-by-contract framing (FR-05) makes this honest by design. | ○ planned |  |  |
| EC-09 | Two comparison periods spanning a calendar change (Doc 12 EC-05 family) → business-hours variants compute each period against its own effective calendar snapshot lineage; the hover names both calendars when they differ. | ○ planned |  |  |
| EC-10 | An export requested seconds before the requester’s permission removal → T-05’s at-run validation (schedules) and the synchronous check (one-off) both re-verify; the race window is one job-pickup, documented. | ○ planned |  |  |
| EC-11 | Widget filter references a deleted queue (Doc 11 FR-18) → renders with a “filter references removed queue” chip and the unfiltered-safe behavior (empty result, not silent broadening). | ○ planned |  |  |
| EC-12 | Leaderboard ties → deterministic secondary sort (metric value, then alphabetical) — petty, but disputes about rank #3 are real; documented. | ○ planned |  |  |

## Failure scenarios (§16)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| FS-01 | Projector down → aggregates lag (banner per §8), realtime degrades to truth-sync cadence; catch-up from the event backlog with late-event corrections; the “verified” badge withholds until the nightly sampler passes post-recovery. | ○ planned |  |  |
| FS-02 | Aggregate store degraded → reports serve last-good with the lag banner; the live dashboard (independent tier) keeps the floor running — the two-speed design as resilience. | ○ planned |  |  |
| FS-03 | Redis realtime loss → tiles rebuild from truth-syncs (≤ interval staleness); Doc 11’s own rebuild (its FS-01) restores queue depths; supervisors see the degraded banner throughout. | ○ planned |  |  |
| FS-04 | Export renderer failure (Browsershot crash) → retry ×2 then failure notice with reference; scheduled failures alert the owner and don’t skip silently (delivery history shows the gap). | ○ planned |  |  |
| FS-05 | A registry deploy error (metric class exception) → that metric’s surfaces render an error card (isolated), everything else unaffected (per-metric isolation in T-01’s design); alert with the key name. | ○ planned |  |  |

## Success scenarios (§17)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| SS-01 | The Doc 06 SS-01 lifecycle reconciles end-to-end: the golden fixture’s ticket produces exactly the FRT/resolution/SLA/CSAT values in every surface — page, dashboard, export, API — in CI and in staging. | ○ planned |  |  |
| SS-02 | Match-night on the live board: depth spikes, two pull-ins, one breach saved at the warning (the warned→save metric ticks), and the next morning’s historical report tells the same story the supervisors lived — no gaslighting gap between live and historical. | ○ planned |  |  |
| SS-03 | A number dispute (“your FRT is wrong”) dies in five minutes: hover-formula → drill-down → three tickets with odd timestamps → one was a merged duplicate behaving per EC-02 — explained, documented, closed. | ○ planned |  |  |
| SS-04 | The operator runs their monthly business review entirely off two shared dashboards and one scheduled PDF — no spreadsheet archaeology. | ○ planned |  |  |

## Acceptance criteria (§18)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| AC-01 | Golden-fixture parity: the shared Doc 06/12 corpora produce exact dictionary values across page, dashboard widget, export, and API (four-surface parity test per metric family). | ○ planned |  |  |
| AC-02 | Exclusions: spam mark/unmark (EC-03) and sandbox corpora produce the specified zero/corrected deltas platform-wide (NFR-07 single-point enforcement verified by attempting per-report bypass in test). | ○ planned |  |  |
| AC-03 | Scope duality: FR-08/FR-15 matrices (All-scope vs Department-scope viewers on shared dashboards and drill-downs) exact-set verified with Doc 03 fixtures. | ○ planned |  |  |
| AC-04 | Per-agent gate uniformity: the BR-04 seven-surface list swept with an unentitled principal — zero individual metrics anywhere (incl. TV, exports, API, drill-down columns). | ○ planned |  |  |
| AC-05 | Tier separation: builder cannot produce a mixed-tier widget; live labels present; exports contain no live-tier values. | ○ planned |  |  |
| AC-06 | Late events & corrections: replay fixtures (delayed resolution events, spam restoration) converge buckets to truth ≤ one correction cycle. | ○ planned |  |  |
| AC-07 | Live dashboard: event→tile ≤ 2 s p95 under L2 (shared measurement with Doc 07 AC-07 harness); all Doc 11 interactions round-trip with their owning-module assertions. | ○ planned |  |  |
| AC-08 | Honest triad: an AI-resolution-rate widget without its companions is unbuildable (registry rule) and un-renderable (defense in depth). | ○ planned |  |  |
| AC-09 | Exports & schedules: watermark/audit/parameters complete; owner-scope freeze incl. the pause-on-deactivation and EC-10 races; 100k-row Excel within NFR-05. | ○ planned |  |  |
| AC-10 | Integrity net: nightly sampler zero-drift over a 7-day staging soak; the rebuild command restores a deliberately corrupted metric-month to fixture truth. | ○ planned |  |  |

## Risks (§20)

| Id | Requirement | State | Built in | Proven by |
|---|---|---|---|---|
| R-01 | Metric sprawl and dueling definitions (High likelihood — every org’s chronic disease) → the registry + change control + BR-01’s build gates are the entire defense; the hover-formula habit is the cultural half. | ○ planned |  |  |
| R-02 | Projection bugs silently corrupting history (High impact) → idempotent upserts, the nightly sampler with zero tolerance (NFR-06), golden fixtures in CI, rebuildability from raw events — four independent nets. | ○ planned |  |  |
| R-03 | Live-board load spirals (many tabs, TV walls) (Medium/Medium) → read-model reads + Reverb fanout (no per-viewer queries), session budgets (NFR-02), TV display-only tokens. | ○ planned |  |  |
| R-04 | Surveillance-culture drift via per-agent metrics (Medium/High, human cost) → BR-04’s gate + BR-07’s activity-derivation + leaderboard restraint defaults; the platform ships team-first and documents why (operator onboarding). | ○ planned |  |  |
| R-05 | Export sprawl as shadow-BI (Medium/Low) → stable keys in exports keep downstream spreadsheets reconcilable; the future BI connector (§19) is the sanctioned pressure valve. | ○ planned |  |  |

## Duties handed over by other documents

| Id | Comes from | Duty | State | Built in | Proven by |
|---|---|---|---|---|---|
| H-01 | Doc 01 NFR-07 · BR-04 | Raw events live 13 months; the aggregates are kept forever and are built before the raw window closes; exports are permission-gated and audited | ○ planned |  |  |
| H-02 | Doc 02 R-03 | The quarterly report of API tokens nobody uses | ○ planned |  |  |
| H-03 | Doc 02 R-04 | The rate of locked-out sign-ins is visible | ○ planned |  |  |
| H-04 | Doc 03 FR-05/AC-01 | Denied permission checks can be counted; granted high-risk rights are visible | ○ planned |  |  |
| H-05 | Doc 05 FR-21, EC-14 | Window calibration telemetry reaches a report | ○ planned |  |  |
| H-06 | Doc 05 FR-29, SS-01, R-02 | Health history per connection; numbers per Telegram account; delivery success and failure by class | ○ planned |  |  |
| H-07 | Doc 06 FR-09, AC-06 | Spam leaves every number, and comes back after an unmark | ○ planned |  |  |
| H-08 | Doc 06 FR-24, AC-09 | The shared golden lifecycle fixtures give exactly the written values | ○ planned |  |  |
| H-09 | Doc 06 R-02 · A-13 rider | Merge rate; a merged-away ticket adds zero to close counts and one to merges | ○ planned |  |  |
| H-10 | Doc 07 BR-06 | Active time only from what a person did, never from the status clock | ○ planned |  |  |
| H-11 | Doc 08 R-01, FR-03 | Customer merge rate; repeat contacts | ○ planned |  |  |
| H-12 | Doc 08 BR-03, NFR-06 | Responsible-gaming cases are absent from every number for a person without the right to see them | ○ planned |  |  |
| H-13 | Doc 09 FR-17 | Digest, anomaly alerts, sentiment and QA pre-scores are drawn in Reports | ○ planned |  |  |
| H-14 | Doc 09 FR-20 (WeeklyOutputs) | Top unanswerable intents and the confidence calibration curve | ○ planned |  |  |
| H-15 | Doc 09 R-05, R-06, SS-01 | Token cost per resolution; the honest triad; the resolution target over time | ○ planned |  |  |
| H-16 | Doc 09 SS-04 | The post-incident report from events only | ○ planned |  |  |
| H-17 | Doc 10 FR-12, AC-08, SS-02 | The deflection formula over the shared input file; the deflection report | ○ planned |  |  |
| H-18 | Doc 10 EC-10, R-01 | Feedback anomalies are visible; usage per article | ○ planned |  |  |
| H-19 | Doc 11 §8, FR-15, FR-19 | Queue table, pull-in, drag-reassign and rescue contracts drawn on the live floor; all routing events read | ○ planned |  |  |
| H-20 | Doc 11 FR-02, A-50 | Numbers per team follow the agent's team at the time of the event | ○ planned |  |  |
| H-21 | Doc 11 FR-13 | Shown wait estimate against the real wait | ○ planned |  |  |
| H-22 | Doc 12 AC-03, FR-09…11 | SLA numbers from the same clock library and the same golden timelines | ○ planned |  |  |
| H-23 | Doc 12 FR-16, FR-05 | Macro use and rule runs are reported | ○ planned |  |  |
| H-24 | Doc 12 FR-25 · ADR 0035 | CSAT for people and AI; no survey on Telegram, so the triad says “no ratings” there | ○ planned |  |  |
| H-25 | Doc 13 FR-19, R-04, SS-02 | Widget loads, opens, errors; proactive invitations and what they led to | ○ planned |  |  |
| H-26 | Doc 14 FR-20, SEC-06, US-04, US-05, SS-02, R-02 | SMS counts, spend, latency, guard skips; morning digest; month-end spend | ○ planned |  |  |
| H-27 | Doc 14 EC-04, FS-03 | Contradicting delivery receipts and missing receipts per gateway | ○ planned |  |  |
| H-28 | Doc 16 FR-09 | Delivery of scheduled reports goes through the notification seam of Doc 16 | ○ planned |  |  |
| H-29 | Doc 17 FR-01…03, BR-05 | Every export, schedule, share and supervision act is audited | ○ planned |  |  |
| H-30 | Doc 18 NFR, runbooks | Lag and drift are alertable; a rebuild command with a runbook; probe traffic excluded | ○ planned |  |  |
| H-31 | Doc 19 FR-02… | Shared fixtures run in CI; clock-change dates are in them | ○ planned |  |  |

## Design A — Chart & data-viz foundation — the Step 1 gate

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-A01 | **Palette per dimension, stable in a session** A queue keeps its colour on every chart of the session; the mapping is shown once in a legend component rather than re-guessed per chart. (Doc 15 §9) | ○ planned |  |  |
| B5-A02 | **Second encoding on every series** Pattern, marker shape or direct label alongside hue, so a chart read in greyscale still answers its question. (Doc 15 §9 · Batch 5 design rules) | ○ planned |  |  |
| B5-A03 | **Line, bar and pie** Axes labelled with the unit taken from the registry entry; time axes in tenant timezone and labelled as such. (Doc 15 FR-13, §9) | ○ planned |  |  |
| B5-A04 | **Hour × day heatmap** Localised weekdays, row and column headers exposed programmatically, legend with value bands. (Doc 15 FR-13, §9, §13) | ○ planned |  |  |
| B5-A05 | **KPI card** Value, unit, comparison delta, optional target band with threshold colouring — and the band stated in text. (Doc 15 FR-13, §9) | ○ planned |  |  |
| B5-A06 | **Table widget and activity feed** The two non-chart widget types, sharing the table conventions of the approved system. (Doc 15 FR-13) | ○ planned |  |  |
| B5-A07 | **Leaderboard** Rank, agent, metric — with the deterministic tie rule (metric value, then alphabetical) visible in the header note. (Doc 15 FR-13, EC-12) | ○ planned |  |  |
| B5-A08 | **Sparkline** Queue throughput in the live table and headline sparks on report-home family cards; static under reduced motion. (Doc 11 §8, §9 · Doc 15 §8, §9) | ○ planned |  |  |
| B5-A09 | **Delta chip** Sign, arrow and colour together — never colour alone, and legible in both themes. (Doc 15 §9, §13) | ○ planned |  |  |
| B5-A10 | **Number formatting** Tabular numerals, locale-aware, rates to one decimal, durations humanised with the exact value on hover. (Doc 15 §9) | ○ planned |  |  |
| B5-A11 | **Data-table alternative** Every chart toggles to its own table; the toggle is a real control, not a hidden affordance. (Doc 15 §13) | ○ planned |  |  |
| B5-A12 | **Accessible trend summary** A written sentence per chart — “FRT down 12% versus last week” — not only the picture. (Doc 15 §13) | ○ planned |  |  |
| B5-A13 | **Formula disclosure** The focusable hover that every metric carries: label, formula sentence, exclusions, business-hours mode. (Doc 15 FR-03, §8, §13) | ○ planned |  |  |
| B5-A14 | **LIVE marking** The micro-label and pulse dot that separate a realtime tile from a historical one, on sight. (Doc 15 FR-05, BR-03, §9) | ○ planned |  |  |
| B5-A15 | **Chart states** Loading shimmer into draw, honest empty (“no data in range”, never a zero line pretending), and a single-metric error card that leaves its neighbours alive. (Doc 15 §8, FS-05) | ○ planned |  |  |
| B5-A16 | **Both themes, AA in both** The whole set in dark and light, contrast checked at chart-ink sizes as well as text. (Batch 5 design rules · Doc 15 §9) | ○ planned |  |  |

## Design B — Supervisor live dashboard

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-B01 | **KPI strip** Waiting, oldest wait, active chats, agents online, SLA at-risk, breaches today — six tiles, all live-labelled. (Doc 15 FR-10) | ○ planned |  |  |
| B5-B02 | **Queue table** Per queue: depth, oldest wait, eligible/online agents, throughput sparkline. (Doc 15 FR-10 · Doc 11 §8) | ○ planned |  |  |
| B5-B03 | **Queue row drill-through** Any queue number reaches its waiting tickets in one click — the ≤2-clicks-to-drill-down rule. (Doc 15 FR-08 · Batch 5 design rules) | ○ planned |  |  |
| B5-B04 | **Agent grid — status** Status with its attribution: self-set, supervisor-forced, or system-away from heartbeat loss. (Doc 15 FR-10 · Doc 07 FR-28) | ○ planned |  |  |
| B5-B05 | **Agent grid — load and time** Active load against capacity (including a trainee's overridden capacity) and time in current status. (Doc 15 FR-10 · Doc 11 FR-06, US-07) | ○ planned |  |  |
| B5-B06 | **Agent grid — today's numbers** Handled, resolved, CSAT — visible only to holders of reports.agents.individual. (Doc 15 FR-10, BR-04) | ○ planned |  |  |
| B5-B07 | **Agent grid — unentitled viewer** The same grid without any per-person metric, as a restricted state rather than blank columns. (Doc 15 FR-14, BR-04, AC-04) | ○ planned |  |  |
| B5-B08 | **Live alert feed** SLA warnings and breaches, reply-window expiries, routing no-skill-match, channel health changes, AI anomalies, gateway circuits — each row actionable with its deep link. (Doc 15 FR-10) | ○ planned |  |  |
| B5-B09 | **Alert feed behaviour** Rows age-fade; additions announce politely and in batches, not one interruption per event. (Doc 15 §8, §13) | ○ planned |  |  |
| B5-B10 | **Out-of-scope alert elision** An alert about an object the viewer cannot see reads “a ticket in Payments” — never a name. (Doc 15 SEC-05) | ○ planned |  |  |
| B5-B11 | **Loading** KPI skeletons, queue and agent table skeletons; the shell is present before the numbers are. (Doc 15 §8) | ○ planned |  |  |
| B5-B12 | **Empty — quiet floor** 3 AM: nothing waiting, one agent online. Honest emptiness, not a broken board. (Doc 15 §8 · Doc 11 BR-05) | ○ planned |  |  |
| B5-B13 | **Empty — no queues in a department** The warning-toned state: “intake falls to… nothing — create a queue”, with the fix one click away. (Doc 11 §8 Empty states) | ○ planned |  |  |
| B5-B14 | **Empty — tiny operator** One department, one queue, two agents: the board degrades to a shared-inbox view without looking unfinished. (Doc 11 EC-11) | ○ planned |  |  |
| B5-B15 | **Stale realtime** Tiles older than 10 s dim and carry a staleness chip; the value is not silently trusted. (Doc 15 §8) | ○ planned |  |  |
| B5-B16 | **Degraded realtime** Socket lost: banner plus poll fallback, the board keeps running, and the degradation is stated. (Doc 15 §8, FS-03 · Doc 07 patterns) | ○ planned |  |  |
| B5-B17 | **Error** A failed tile renders its own error card; the rest of the board is unaffected. (Doc 15 FS-05) | ○ planned |  |  |
| B5-B18 | **Live dashboard — 375, fully operable** The full board on a phone — KPI stack, queue list, agent list, alert feed, drill-through — and every intervention executable, each behind a confirmation. Deviates from Doc 15 §9 tablet+ on the owner instruction. (Doc 15 §9 (deviation) · owner ruling, v3) | ○ planned |  |  |

## Design C — Interventions and explainability

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-C01 | **Reassign — dialog** Pick a ticket, pick an agent, bypass the strategy; the result is attributed to the supervisor, not the router. (Doc 11 FR-15, BR-03 · Doc 15 FR-11) | ○ planned |  |  |
| B5-C02 | **Reassign — drag, and its equivalents** Drag at 1440; the dialog equivalent at tablet, by keyboard, and at 375 with a confirmation. Same outcome, same audit, at every size. (Doc 11 §9, §13 · Doc 15 §9 (deviation) · owner ruling, v3) | ○ planned |  |  |
| B5-C03 | **Pull-in dialog** Agent picker plus expiry defaulted to shift end from business hours, editable — the temporary grant made in one step. (Doc 11 FR-15 · Doc 03 FR-09) | ○ planned |  |  |
| B5-C04 | **Temporary-member chip** Dashed border and a live countdown wherever that agent appears while the grant lasts. (Doc 11 §9, FR-03) | ○ planned |  |  |
| B5-C05 | **Recurring pull-in hint** The third pull-in of the same agent in a week offers “make permanent?” — a nudge, never an automatic change. (Doc 11 BR-07, AC-05) | ○ planned |  |  |
| B5-C06 | **Force agent status** Supervisor sets an agent's status; the grid shows it was forced and by whom. (Doc 11 FR-15 · Doc 07 FR-28) | ○ planned |  |  |
| B5-C07 | **Broadcast note to queue members** Composer, recipient count, and what the agents will actually see. (Doc 11 FR-15) | ○ planned |  |  |
| B5-C08 | **Monitor / whisper entry** Chrome only: the supervision banner and whisper entry are drawn around Batch 1's frozen thread, never a redrawn thread. A whisper composes as an internal note and is structurally undeliverable. (Doc 15 FR-11 · Doc 04 BR-01 · Doc 03 supervision.* · owner ruling, v2) | ○ planned |  |  |
| B5-C09 | **Routing-decision record** The expandable record in the ticket timeline: numbered steps, monospace inputs, plain-language outcomes, copy-as-text for escalations. (Doc 11 FR-17, §9, §13) | ○ planned |  |  |
| B5-C10 | **Record — the hard cases** Skill match with zero agents online falling back to wait; the starvation jump at minute 30; the courtesy hold for a reopened ticket's previous assignee. (Doc 11 FR-12, EC-04, EC-08, SS-02) | ○ planned |  |  |
| B5-C11 | **Record — elided viewer** A viewer without individual-metrics rights sees the record with agent names removed, not the record hidden. (Doc 11 SEC-02) | ○ planned |  |  |
| B5-C12 | **Rescue alerts** Heartbeat-lost with live tickets, channel-unreachable, and orphaned-by-deletion each raise a distinct alert row. (Doc 11 FR-16, FR-19) | ○ planned |  |  |
| B5-C13 | **Rescue alert — auto-return on or off** The alert says which setting is in force, so a supervisor knows whether the tickets are already back in the queue. (Doc 11 FR-16a) | ○ planned |  |  |
| B5-C14 | **Confirmation semantics** Each intervention confirms per its owning spec — no invented confirmation patterns, no silent execution of a heavy action. (Doc 15 §8) | ○ planned |  |  |
| B5-C15 | **Mobile confirmation component** The popup that guards every action enabled at 375: consequence restated in nouns (who, how many, until when), a specific verb on the primary button, three weights for reversible / affects-others / irreversible, and 48px targets. It now carries the safety load the fat-finger policy used to. (owner ruling, v3 · Doc 11 FR-18 for the typed tier) | ○ planned |  |  |

## Design D — TV mode

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-D01 | **TV mode — live dashboard** Full-screen, auto-refresh, large-type tokens, high-contrast variant, no cursor. (Doc 15 FR-12, §9) | ○ planned |  |  |
| B5-D02 | **Rotation** Multiple pages rotating on the configured interval, with a page indicator that reads at distance. (Doc 15 FR-12, FR-13 tv_config) | ○ planned |  |  |
| B5-D03 | **Display-only** No interactive affordance is rendered at all — the drag handles, menus and buttons are absent, not disabled. (Doc 15 FR-12, SEC-04) | ○ planned |  |  |
| B5-D04 | **Restricted widgets in TV** A per-agent leaderboard on a wall screen stays a lock placeholder. Nobody is ranked to a corridor. (Doc 15 FR-14, US-05, AC-04) | ○ planned |  |  |
| B5-D05 | **TV config panel** Rotation, refresh and page selection with a live preview of what the wall will show. (Doc 15 §8, FR-13) | ○ planned |  |  |
| B5-D06 | **TV under reduced motion** No pulses, no animated transitions between pages. (Doc 15 §9) | ○ planned |  |  |

## Design E — Reports home

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-E01 | **Family cards** Eight cards — Agent, Team/Queue, Customer, AI, Telegram, Live Chat, SMS, SLA — each with a headline spark. (Doc 15 §8, FR-02) | ○ planned |  |  |
| B5-E02 | **Digest and anomaly feed** The AI daily digest and anomaly alerts, each linking into the right report at the right range. (Doc 15 FR-09 · Doc 09 FR-17) | ○ planned |  |  |
| B5-E03 | **Recent and pinned** The reports this user actually returns to. (Doc 15 §8) | ○ planned |  |  |
| B5-E04 | **Verified badge** The integrity indicator with its last-reconciled time, stated plainly enough for a non-technical manager. (Doc 15 §8, NFR-06) | ○ planned |  |  |
| B5-E05 | **Verified badge withheld** After drift or a recovery, the badge is absent with the reason — the honest version of the same indicator. (Doc 15 NFR-06, FS-01) | ○ planned |  |  |
| B5-E06 | **Home — loading, empty, error** A tenant with no history yet, and the failure of the feed panel alone. (Batch 5 Step 2 · Doc 15 §8) | ○ planned |  |  |

## Design F — Report page anatomy, filters and drill-down

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-F01 | **Page anatomy** Header KPI row, primary chart, breakdown table — in that order, at both viewports. (Doc 15 FR-07, §8) | ○ planned |  |  |
| B5-F02 | **Global filter bar** Date range with comparison period, department, queue, team, agent (gated), channel, language, tag, priority. (Doc 15 FR-07) | ○ planned |  |  |
| B5-F03 | **Family-specific filters** Policy, template, gateway, bot/connection, widget — shown only on the families that own them. (Doc 15 FR-07) | ○ planned |  |  |
| B5-F04 | **Date semantics** Tenant timezone, inclusive ranges, automatic grain (hour ≤ 3 days, day ≤ 90, week or month beyond) with the grain stated. (Doc 15 FR-07) | ○ planned |  |  |
| B5-F05 | **Comparison deltas** The comparison period rendered as delta chips against each KPI. (Doc 15 FR-07, §9) | ○ planned |  |  |
| B5-F06 | **Formula hover in place** Every KPI and column header discloses its formula, exclusions and calendar — including that spam and test traffic never count. (Doc 15 FR-03, BR-02, US-04) | ○ planned |  |  |
| B5-F07 | **Business-hours variant** Where a metric has both, calendar and business-hours values are distinct and named, never quietly swapped. (Doc 15 FR-01) | ○ planned |  |  |
| B5-F08 | **Two calendars in one comparison** When compared periods fall under different effective calendars, the hover names both. (Doc 15 EC-09) | ○ planned |  |  |
| B5-F09 | **Filter persistence** The bar remembers per user per report; returning tomorrow lands where you left. (Doc 15 §8) | ○ planned |  |  |
| B5-F10 | **Empty range** An honest empty chart — “no data in range” — never a zero line implying zero activity. (Doc 15 §8) | ○ planned |  |  |
| B5-F11 | **Drill-down slide-over** Any number opens its constituent list through the approved list components, with the applied context as removable chips. (Doc 15 FR-08, §8) | ○ planned |  |  |
| B5-F12 | **Drill-down — rate metrics** A rate drills into numerator and denominator separately; no aggregate ships without a way in. (Doc 15 BR-06) | ○ planned |  |  |
| B5-F13 | **Drill-down — 10k cap** The cap is stated with an export-the-full-set path, never silent truncation. (Doc 15 EC-07, FR-08) | ○ planned |  |  |
| B5-F14 | **Scope duality** The same shared number recomputed to a department-scope viewer's scope, shown side by side so the rule is legible. (Doc 15 FR-08, FR-15, US-03, AC-03) | ○ planned |  |  |
| B5-F15 | **Per-agent columns elided** An unentitled viewer drilling into a team aggregate gets the list without agent columns. (Doc 15 SEC-02, BR-04) | ○ planned |  |  |
| B5-F16 | **Export this list** The gated shortcut from a drill-down into the export pipeline. (Doc 15 §8, FR-16) | ○ planned |  |  |
| B5-F17 | **Report page — 375** KPIs stack, charts simplify to sparkline plus table, filters collapse to a sheet. (Doc 15 §9) | ○ planned |  |  |
| B5-F18 | **Print styles** A report page printed from the browser stays legible and keeps its filter stamp. (Doc 15 §9) | ○ planned |  |  |
| B5-F19 | **Loading and lag** Skeletons throughout; a “data may lag” banner when the aggregate store is degraded — never silent staleness. (Doc 15 §8, FS-02) | ○ planned |  |  |

## Design G — The eight report families

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-G01 | **Agent report** Handled, resolved, reopened rate, escalated, FRT, avg response, resolution time, CSAT avg and count, AI-assist usage, active time, tickets per active hour. (Doc 15 FR-02 Agent · Doc 06 FR-24) | ○ planned |  |  |
| B5-G02 | **Active time, derived honestly** Active time comes from activity events, never a status clock — and the hover says so. (Doc 15 BR-07 · Doc 07 BR-06) | ○ planned |  |  |
| B5-G03 | **Team / Queue report** Volume in and out, backlog with age profile, SLA attainment per stage, utilisation, workload balance, throughput, wait p50/p90. (Doc 15 FR-02 Team/Queue) | ○ planned |  |  |
| B5-G04 | **Customer report** Created and closed, repeat-contact rate, top intents, satisfaction distribution, deflection. (Doc 15 FR-02 Customer) | ○ planned |  |  |
| B5-G05 | **AI report** Resolution rate, handoff rate with reason distribution, reopen-after-AI, CSAT(AI) against CSAT(human), calibration buckets, top unanswerable intents, token cost per resolution. (Doc 15 FR-02 AI) | ○ planned |  |  |
| B5-G06 | **The honest triad, enforced** AI resolution rate never renders without CSAT(AI) and reopen-after-AI beside it — in the report, and unbuildable otherwise in the builder. (Doc 15 BR-05, AC-08 · Doc 09 R-06) | ○ planned |  |  |
| B5-G07 | **Telegram report** Messages in and out, delivery success and failure by class, media volume, active conversations, per-connection health history, window expiries and re-engagement conversion, calibration telemetry. (Doc 15 FR-02 Telegram) | ○ planned |  |  |
| B5-G08 | **Live Chat report** Loads, opens, chats started, AI-resolved, handoffs, actual wait against the banded estimate, widget error rate, proactive conversion. (Doc 15 FR-02 Live Chat) | ○ planned |  |  |
| B5-G09 | **SMS report** Sent, delivered, undelivered and expired by gateway and country, cost by template and gateway, opt-out rate, guard-skip distribution, DLR latency, missing-DLR rate. (Doc 15 FR-02 SMS) | ○ planned |  |  |
| B5-G10 | **SLA report** Attainment per policy, stage and priority; breach count and time-to-breach distribution; pause-time composition; warning-to-save rate. (Doc 15 FR-02 SLA) | ○ planned |  |  |
| B5-G11 | **Cost metrics gating** AI and SMS spend are permission-gated; rate-card detail stays in its owning admin screen and is linked, not duplicated. (Doc 15 SEC-06 · Doc 14 SEC-06) | ○ planned |  |  |
| B5-G12 | **Merged-ticket footnote** Where the merge contract changes a count, the hover states it rather than leaving a manager to find the gap. (Doc 15 EC-02 · Doc 06 FR-20) | ○ planned |  |  |
| B5-G13 | **Event-time attribution** An agent who changed teams mid-month counts where they were at the time; the team report's hover states this. (Doc 15 EC-04) | ○ planned |  |  |

## Design H — Dashboard builder

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-H01 | **Builder shell** Widget palette, 12-column grid canvas with drag and resize, inspector panel. (Doc 15 FR-13, §8) | ○ planned |  |  |
| B5-H02 | **Metric picker** Searchable dictionary with labels and descriptions; the search is the moment the semantic dictionary becomes real to a user. (Doc 15 FR-13, §8 · perf §12) | ○ planned |  |  |
| B5-H03 | **Constrained inspector** Allowed aggregations and dimensions come from the registry entry; disallowed ones are absent, not error states. (Doc 15 FR-13) | ○ planned |  |  |
| B5-H04 | **Tier flag, automatic** Activity feeds and now-state KPIs are realtime; charts are historical. A mixed-tier widget cannot be produced. (Doc 15 FR-13, BR-03, AC-05) | ○ planned |  |  |
| B5-H05 | **Target bands editor** Thresholds with their colour bands and the text that accompanies them. (Doc 15 FR-13, §9) | ○ planned |  |  |
| B5-H06 | **Comparison period control** Per widget, matching the report pages' semantics. (Doc 15 FR-13, FR-07) | ○ planned |  |  |
| B5-H07 | **Sharing** Private, team or tenant; sharing requires the permission and says what the recipients will see. (Doc 15 FR-13) | ○ planned |  |  |
| B5-H08 | **As-viewer preview** “As: me / as: role X” so the owner can sanity-check a share before making it. (Doc 15 FR-15, §8) | ○ planned |  |  |
| B5-H09 | **Restricted-widget placeholder** Lock glyph and “requires individual-metrics permission” — never partial data, never a broken chart. (Doc 15 FR-14, §9) | ○ planned |  |  |
| B5-H10 | **Honest-triad rule in the builder** Attempting an AI-resolution widget without its companions is refused at build time, with the reason. (Doc 15 BR-05, AC-08) | ○ planned |  |  |
| B5-H11 | **Needs-update widget** A metric deprecated after the dashboard was built renders as needs-update with the replacement suggested — never a silent formula swap. (Doc 15 T-07, FR-03) | ○ planned |  |  |
| B5-H12 | **Deleted-filter reference** A widget filtered on a removed queue shows a “filter references removed queue” chip and returns empty — not a silently broadened result. (Doc 15 EC-11 · Doc 11 FR-18) | ○ planned |  |  |
| B5-H13 | **Unsaved-changes guard** Leaving a half-built dashboard asks first. (Doc 15 §8) | ○ planned |  |  |
| B5-H14 | **Keyboard grid control** Drag and resize have keyboard equivalents through grid position controls — the builder is operable without a mouse. (Doc 15 §13) | ○ planned |  |  |
| B5-H15 | **Builder — 375, fully operable** Doc 15 §9 sets a 1024 px floor for building; the owner has overridden it. Widgets are created, moved, resized and edited from a phone, with grid position controls rather than free drag and a confirmation on destructive edits. (Doc 15 §9 (deviation) · owner ruling, v3) | ○ planned |  |  |
| B5-H16 | **Builder — loading, empty, error** An empty grid that invites the first widget; a metric whose registry entry fails to load. (Batch 5 Step 2 · Doc 15 FS-05) | ○ planned |  |  |

## Design I — Exports and schedules

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-I01 | **Export dialog** PDF, Excel or CSV from any report or dashboard, with the filters that will be baked in shown before committing. (Doc 15 FR-16) | ○ planned |  |  |
| B5-I02 | **PDF snapshot content** Filters, generation stamp and the requesting user's watermark on the rendered output. (Doc 15 FR-16, SEC-03) | ○ planned |  |  |
| B5-I03 | **Tabular export content** Dictionary keys as headers alongside localised labels, so a spreadsheet stays reconcilable. (Doc 15 FR-16, R-05) | ○ planned |  |  |
| B5-I04 | **No live values in exports** A historical export never carries a live-tier number; the rule is visible where a live widget is skipped. (Doc 15 BR-03, AC-05) | ○ planned |  |  |
| B5-I05 | **Progress drawer** Async generation with progress and a completion notification — not a frozen screen. (Doc 15 §8, NFR-05) | ○ planned |  |  |
| B5-I06 | **Export failure** Retry with a support reference after the automatic attempts; the failure is never silent. (Doc 15 §8, FS-04) | ○ planned |  |  |
| B5-I07 | **Schedule editor** Report or dashboard, filters, cadence with tenant-timezone time, format, recipients. (Doc 15 FR-17) | ○ planned |  |  |
| B5-I08 | **Schedule manager list** Next run, owner, format and recipients at a glance. (Doc 15 §8) | ○ planned |  |  |
| B5-I09 | **Owner-scope freeze, stated** The editor says the output will render under the owner's scope as frozen at save. (Doc 15 FR-17, SEC-03) | ○ planned |  |  |
| B5-I10 | **Paused schedule warnings** Owner deactivated, or a metric deprecated: paused with the reason and the fix — never an orphaned-privilege export, never a silent skip. (Doc 15 FR-17, EC-06) | ○ planned |  |  |
| B5-I11 | **Delivery history** Per schedule, including the gaps where a delivery failed. (Doc 15 §8, FS-04) | ○ planned |  |  |
| B5-I12 | **Permission race** An export requested seconds before the requester loses the permission is re-verified at run and refused with a plain explanation. (Doc 15 EC-10) | ○ planned |  |  |
| B5-I13 | **Exports — 375** Requesting, monitoring and retrieving an export from a phone. (Batch 5 Step 2) | ○ planned |  |  |

## Design J — Structure admin — Backoffice → Organization

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-J01 | **Three tabs** Departments, Teams, Queues — one shell, three lists. (Doc 11 §8) | ○ planned |  |  |
| B5-J02 | **Departments list** Reorderable, with queue counts and default-queue badges. (Doc 11 §8, FR-01) | ○ planned |  |  |
| B5-J03 | **Department detail** Name, slug, description, position, default queue, business-hours override, active flag — plus the danger zone. (Doc 11 FR-01, §8) | ○ planned |  |  |
| B5-J04 | **Teams tab** Member management with role-context chips and multi-team visibility; teams may span departments. (Doc 11 FR-02, §8) | ○ planned |  |  |
| B5-J05 | **Queues list** Grouped by department, with strategy badges, member avatar stacks, capacity, temporary-member chips with countdowns. (Doc 11 §8, §9) | ○ planned |  |  |
| B5-J06 | **Warning badges** Amber triangle with text for a member outside the department's access or a rule targeting an orphaned queue; hover gives the specific misconfiguration. (Doc 11 FR-04, §8, §9) | ○ planned |  |  |
| B5-J07 | **Strategy panel — round robin** The rotation preview, showing where the pointer sits and who is skipped. (Doc 11 FR-09, §8) | ○ planned |  |  |
| B5-J08 | **Strategy panel — load based** Least-loaded with the tiebreak note stated in words. (Doc 11 FR-10, §8) | ○ planned |  |  |
| B5-J09 | **Strategy panel — skill based** Matcher builder over ticket attributes plus the fallback choice: drop the language requirement, or hold for a match with an SLA-aware alert. (Doc 11 FR-11, §8) | ○ planned |  |  |
| B5-J10 | **Priority boost ordering** Drag list of boosts — urgent, VIP, window closing, SLA at-risk, reopened — with the locked starvation row pinned and captioned: “After 30 min waiting, any ticket jumps the line. Always on.” (Doc 11 FR-12, §8, §9, §13) | ○ planned |  |  |
| B5-J11 | **VIP source warning** When the VIP boost points at an agent-editable tag, the config screen warns and recommends a customer field. (Doc 11 EC-05) | ○ planned |  |  |
| B5-J12 | **Membership editor and routing tags** Direct members, members via team, temporary members with expiry; the queue's routing tag list. (Doc 11 FR-03, FR-04, §8) | ○ planned |  |  |
| B5-J13 | **RG queue special case** The single is_rg queue marked as final-routing, with deletion requiring a replacement RG target. (Doc 11 FR-01, FR-03, BR-02) | ○ planned |  |  |
| B5-J14 | **No eligible agents banner** On queue detail: the online and at-capacity breakdown behind the number. (Doc 11 §8 Empty states) | ○ planned |  |  |
| B5-J15 | **Queue-wait estimator preview** The banded contract shown as it will read to a customer — “~5 min”, “~20 min”, “over an hour”, “when we open at 08:00” — bands only, no counts or names. (Doc 11 FR-13, FR-14, SEC-05) | ○ planned |  |  |
| B5-J16 | **Restructure wizard** Reference inventory (rules, bots, SLA policies, views, ticket counts) → a choice per reference → typed confirmation → per-chunk progress. Executable at 375 as well, with the typed confirmation kept intact — the gate is not lowered for the phone, only laid out for a thumb. (Doc 11 FR-18, §8, §9 (deviation) · owner ruling, v3) | ○ planned |  |  |
| B5-J17 | **Deactivate versus delete** Deactivating stops intake and lists the rules that will fall to the department default; deleting demands empty-or-reassign. (Doc 11 FR-18) | ○ planned |  |  |
| B5-J18 | **Delete department wizard** Guided reassignment of every queue, ticket and rule reference, with the RG case called out. (Doc 11 FR-18, FR-01) | ○ planned |  |  |
| B5-J19 | **Wizard inventory failure** Per-system checks with retries when one reference source cannot be reached — the inventory is never presented as complete when it is not. (Doc 11 §8 Loading/error) | ○ planned |  |  |
| B5-J20 | **Structure admin — loading, empty, error** Skeleton lists, a department with no queues, a failed save. (Doc 11 §8) | ○ planned |  |  |
| B5-J21 | **Structure admin — tablet and 375** Tablet and phone both carry the full admin including wizard execution. The fat-finger policy is replaced by confirmation, not by restriction. (Doc 11 §9 (deviation) · owner ruling, v3) | ○ planned |  |  |

## Design K — Data honesty and degradation

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-K01 | **Live is approximate, by contract** Realtime values carry the live label everywhere they appear; the label is the honesty, not a decoration. (Doc 15 FR-05, BR-03) | ○ planned |  |  |
| B5-K02 | **Tiers never blend** No widget and no page mixes a live number with a historical one; where both appear, they are visibly separated. (Doc 15 BR-03, FR-05) | ○ planned |  |  |
| B5-K03 | **Aggregate store degraded** Reports serve last-good behind a lag banner; the live board keeps running as the independent tier. (Doc 15 FS-02) | ○ planned |  |  |
| B5-K04 | **Projector lagging** The banner that says numbers are behind, with how far, rather than serving them as current. (Doc 15 FS-01, NFR-03) | ○ planned |  |  |
| B5-K05 | **Realtime store lost** Tiles rebuild from truth-syncs; the degraded banner stays up throughout. (Doc 15 FS-03 · Doc 11 FS-01) | ○ planned |  |  |
| B5-K06 | **Counter drift** A corrected tile after a truth-sync, framed by the approximate-by-contract label rather than apologised for. (Doc 15 EC-08) | ○ planned |  |  |
| B5-K07 | **Per-metric error isolation** One broken registry entry renders one error card naming the metric; the page survives. (Doc 15 FS-05) | ○ planned |  |  |
| B5-K08 | **DST honesty** A 25-hour day renders honestly on the transition date instead of being smoothed away. (Doc 15 EC-01) | ○ planned |  |  |
| B5-K09 | **Spam and test never count** Stated in the formula hovers as a platform rule, not offered as a toggle anywhere. (Doc 15 BR-02, FR-01 · Doc 06 FR-09) | ○ planned |  |  |
| B5-K10 | **Estimator honesty check** The Live Chat family's actual-versus-banded comparison, which is the platform grading its own promise. (Doc 15 FR-02 Live Chat · Doc 11 FR-13) | ○ planned |  |  |

## Design L — Cross-cutting proof

| Row | What is drawn | State | Built in | Proven by |
|---|---|---|---|---|
| B5-L01 | **Both viewports** 1440 and 375 delivered together for every screen, with full feature parity between them. No surface is desktop-only. (Batch 5 Step 2 · owner ruling, v3) | ○ planned |  |  |
| B5-L02 | **Both themes** Dark and light, complete, including chart ink and heatmap bands. (Batch 5 Step 2 · Doc 15 §9) | ○ planned |  |  |
| B5-L03 | **Both languages** Real Amharic including long strings — department and queue names, alert sentences, routing-record outcomes, metric labels — flagged for native review. (Batch 5 Step 2 · Doc 15 §14 · Doc 11 §14) | ○ planned |  |  |
| B5-L04 | **Amharic in charts** Localised weekdays on the heatmap, Amharic axis and legend labels that do not truncate or overlap. (Doc 15 §9, §14) | ○ planned |  |  |
| B5-L05 | **Internally consistent data** Ethiopian names, deposit and withdrawal support metrics, and totals that actually add up across KPI, chart and table on the same screen. (Batch 5 Step 2 · Doc 15 US-01) | ○ planned |  |  |
| B5-L06 | **44px touch targets** Every interactive element at 375, including alert-feed rows and wizard steps. (Batch 5 design rules) | ○ planned |  |  |
| B5-L07 | **Nothing by colour alone** Charts, delta chips, status, SLA risk, warning badges and strategy badges all carry text or a glyph. (Batch 5 design rules · Doc 15 §9 · Doc 11 §9) | ○ planned |  |  |
| B5-L08 | **Keyboard operability** Structure reordering via move buttons, wizards as stepped forms with progress announced, sortable table headers announced, drag equivalents everywhere. (Doc 11 §13 · Doc 15 §13) | ○ planned |  |  |
| B5-L09 | **Announcements** Alert-feed additions announced politely and batched; countdowns follow the platform's screen-reader cadence. (Doc 15 §13 · Doc 11 §13) | ○ planned |  |  |
| B5-L10 | **Reduced motion** No sparkline animation, no live pulses, static deltas. (Doc 11 §9 · Doc 15 §9) | ○ planned |  |  |
| B5-L11 | **Timezone and locale labelling** Dates, durations and schedule times in tenant timezone with explicit labels and the recipient's local-time hint. (Doc 15 §14 · Doc 01) | ○ planned |  |  |
| B5-L12 | **Batch 1 consistency** Every reused component comes from B1-DS verbatim; the chart set extends the system rather than restyling it. (Batch 5 Step 1) | ○ planned |  |  |
| B5-L13 | **White-label neutrality** Chart palette and dashboard chrome stay tenant-brandable; the fixed status, priority, SLA and AI tokens are never re-mixed. (Batch 5 design rules · Doc 16) | ○ planned |  |  |
