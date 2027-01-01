<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

/*
|------------------------------------------------------------------------------
| Scheduled foundation jobs (Doc 01)
|------------------------------------------------------------------------------
|
| The scaffolded `inspire` command is gone — a platform whose console prints
| inspirational quotes but not its own maintenance schedule has its priorities
| inverted. Everything here runs platform-scope on the scheduler container.
|
| EC-10's pairing is deliberate: maintain keeps the partition window rolling
| monthly; check verifies DAILY that it worked and that nothing has landed in
| the DEFAULT partition. The monitor's non-zero exit is the alert channel until
| Doc 18 wires real alerting.
|
| withoutOverlapping always names its minutes. Without a number the lock of a run that was killed
| lives for a day, and that command stands still so long. Two runs at once then become possible:
|   auth:close-ended-connections  closing a connection twice changes nothing that is stored
|   tickets:timers-sweep          row lock; the status is read again under it
|   routing:expiry-sweep          row lock on "not ended yet"
|   telegram:connection-watch     row lock, and one fixed event key for one wait
|   csat:expiry-sweep             updates only what is not expired; an event only if a row changed
|   inbox:consistency-check       repairs towards the database's truth
|   customers:consistency-check   writes counted numbers, never adds to them
|   sms:missing-dlr-rate          the same end state; the change can be written down twice
|   conversations:ticketless-sweep  each message has a lock of its own (MessageTurnLock); a chat has one slot for an open ticket
|   conversations:media-sweep     one worker at a time has a file (MediaPipeline); a second job finds nothing to do
|   kb:index-refresh              only asks for the work; a second job for the same company ends at once (RefreshKbIndex)
|   audit:chain                   each company's chain has a lock of its own (AuditChain)
|   audit:verify-sample           reads only; a check can be written down twice
|   audit:anchor                  the same seal written twice is the same seal
|   audit:access-summary          marks what it has told in the same transaction
|   erasures:resume               one run at a time holds the lock of its request (ErasureRunner)
|   exports:tidy                  a package that is gone is not there for the second run
|   audit:retention, messages:retention  a month that is gone is not there for the second run
|   ops:doctor                    it ends itself after 90 seconds (operations.limits)
| The other nine would do harm, so they run alone (App\Support\Operations\RunsAlone).
|
*/

// Doc 18 NFR-03: `ops:doctor` every minute, with an email when a problem starts and when it ends.
// FIRST, and in the background: the others run one after the other, and each can wait for a database
// that does not answer. The alarm must not stand in that line, and nobody waits for the alarm.
// The lock ends by itself after five minutes: a deploy that kills a run must not silence the next ones.
Schedule::command('ops:doctor --scheduled')->everyMinute()->withoutOverlapping(5)->runInBackground();

Schedule::command('partitions:maintain')->monthlyOn(1, '02:00')->timezone('UTC');
Schedule::command('partitions:check')->dailyAt('02:30')->timezone('UTC');

// FS-05: Redis quota counters reconciled against the durable ledger.
Schedule::command('quota:reconcile')->hourly();
Schedule::command('quota:thresholds')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('modules:release-parked')->everyMinute()->withoutOverlapping(5); // Doc 16 FR-12: what waited behind a switch
Schedule::command('modules:release-parked --tidy')->dailyAt('03:40')->timezone('UTC');
Schedule::command('branding:check-senders')->hourlyAt(20)->withoutOverlapping(30); // Doc 16 EC-11
Schedule::command('translations:count-hits')->everyFiveMinutes()->withoutOverlapping(10); // Doc 16 US-07
Schedule::command('translations:count-hits --forget')->dailyAt('03:50')->timezone('UTC');

// Doc 02 FS-05: expired API tokens pruned nightly (platform role — the app
// role cannot DELETE on that table, by grant). 03:00, after the partition
// jobs, so the maintenance window stays one contiguous block.
Schedule::command('tokens:prune')->dailyAt('03:00')->timezone('UTC');

// Doc 03 FR-09: expired overrides tidied (revoke + event + audit). Enforcement
// never waits for this — the resolver's DB-time check already denies; the
// cadence is bookkeeping latency only (AC-07's event within ≤15 min).
Schedule::command('rbac:expire-overrides')->everyFifteenMinutes();

// Doc 02 FR-11 / Doc 07 SEC-01: a session that ran out by itself ends its live connection too.
Schedule::command('auth:close-ended-connections')->everyMinute()->withoutOverlapping(5);

// Doc 06 T-03: the 1-minute auto-close sweep. withoutOverlapping because a slow
// pass stacking behind itself would double-visit candidates; each visit is
// individually safe (in-transaction re-check), so overlap costs noise, not
// correctness — but noise every minute forever is still noise.
Schedule::command('tickets:timers-sweep')->everyMinute()->withoutOverlapping(5);

// Doc 11 T-07: the 1-minute temporary-membership expiry sweep — a deadline-ZSET timer
// (the Doc 06 shape above), NOT a queue poll; NoPollingLoopTest's allowlist names it.
// Cleanup only: the resolver's DB-time check is the security (FS-05).
Schedule::command('routing:expiry-sweep')->everyMinute()->withoutOverlapping(5);

// Doc 11 FR-16a / EC-08 (P-C3 amendment): the deadline sweep for heartbeat-lost rescue flags and
// reopen courtesy holds — a timer, not a poll; allowlisted by the filed amendment.
Schedule::command('routing:rescue-sweep')->everyMinute()->withoutOverlapping(5);

// Doc 12 FR-01: the schedule-trigger sweep (min interval 5 min is the WRITER's
// floor; the sweep's 1-minute cadence is resolution, not rate). Late-not-early.
Schedule::command('automation:schedule-sweep')->everyMinute()->withoutOverlapping(5);

// Doc 12 FR-10/NFR-02: the SLA warn/breach sweep — next-fire-at candidates
// re-verified against row truth + the clock library (the T-03 posture).
Schedule::command('sla:timers-sweep')->everyMinute()->withoutOverlapping(5);

// Doc 12 EC-11: unanswered surveys past their materialized window expire and
// emit csat.expired (five-minute resolution is generous against a 72 h window).
Schedule::command('csat:expiry-sweep')->everyFiveMinutes()->withoutOverlapping(10);

// Doc 12 FR-06: execution-log retention (90 d) — platform role, app holds no DELETE.
Schedule::command('automation:executions-prune')->dailyAt('03:20')->timezone('UTC');

// Doc 06 T-04: unmerge snapshots pruned after their 24 h window. Hourly is hygiene,
// not correctness — FS-04's window check refuses a stale-but-unpruned row identically.
Schedule::command('tickets:merge-snapshots-prune')->hourly();

// Doc 06 FS-05: the nightly invariant auditor — exists precisely because it should
// never fire. A non-zero exit IS the page (the PartitionsCheck idiom); the critical
// log entry carries the row ids.
Schedule::command('tickets:invariant-audit')->dailyAt('02:30');

// Doc 05 FR-22: the reply-window sweep's 5-minute drift bound (event-driven
// updates bypass the cadence). Step-8 gap closed at step 11 — see BUILD-STATUS.
Schedule::command('telegram:window-sweep')->everyFiveMinutes()->withoutOverlapping(10);

// Doc 05 FR-29/FS-02: getWebhookInfo poll + silent-broken detection, 5-minute
// cadence per the document; event-driven health rides Doc 04's tracker.
Schedule::command('telegram:health-poll')->everyFiveMinutes()->withoutOverlapping(10);

// Doc 05 SEC-04: "alert after 10 min" — every minute, so the bell is at most a minute late.
Schedule::command('telegram:connection-watch')->everyMinute()->withoutOverlapping(5);

// Doc 07 NFR-07/SS-04 (S07 step 15): the read-model consistency checker —
// every view ZSET compared against its direct scoped query, hourly, with
// drift ALERTING through the command's own non-zero exit + error log (the
// SS-04 "week with zero drift alerts" measurement runs on exactly this).
Schedule::command('inbox:consistency-check')->hourly()->withoutOverlapping(55);

// Doc 08 NFR-05: the WEEKLY rollup checker (drift ≤ 0; non-decay drift
// alerts; contacts_30d_count window decay heals silently — the command's
// docblock carries the reasoning).
Schedule::command('customers:consistency-check')->weekly()->withoutOverlapping(720);
Schedule::command('ai:partitions-maintain')->monthlyOn(1, '02:10')->timezone('UTC'); // Doc 09 (SCHEMA AMENDMENT 3): the ai_decisions window
Schedule::job(new App\Jobs\Ai\ReduceAiDecisionPayloads)->dailyAt('03:10')->timezone('UTC'); // Doc 09 SEC-06: the 30-day payload reduction (privacy by schedule)
Schedule::command('ai:embed-ticket-summaries')->dailyAt('02:40')->timezone('UTC');
Schedule::command('kb:index-refresh')->hourlyAt(25)->withoutOverlapping(30); // Doc 10 FS-01, ADR 0087: what an outage left pending, and articles without vectors
Schedule::command('kb:chunks-prune')->dailyAt('03:40')->timezone('UTC'); // Doc 10 T-01 (SCHEMA AMENDMENT 4, STOP-A): superseded generations pruned under the PLATFORM role — app never deletes // Doc 09 T-05: nightly resolved-ticket summary embeddings (Copilot similar tickets)
Schedule::command('ai:supervisor-hourly')->hourlyAt(5)->timezone('UTC'); // Doc 09 FR-17: anomaly scan + sentiment watch
Schedule::command('ai:supervisor-daily')->dailyAt('04:10')->timezone('UTC'); // Doc 09 FR-17: qa_prescore sample + daily digest

// Doc 14 FR-09 / NFR-05 (S14 step 4): the circuit-breaker probe — open circuits past their cooldown
// (DB time from circuit_opened_at) go half_open and are probed; a deadline sweep, not a poll.
Schedule::command('sms:circuit-probe')->everyMinute()->withoutOverlapping(5);
// Doc 14 FR-16 half (S14 step 5; A-65): the held-release sweep — DueSet
// candidates re-verified against the row + the live setting; held, never dropped.
Schedule::command('sms:release-held')->everyMinute()->withoutOverlapping(5);
// Doc 14 step 7 (A-65's other two kinds): the honest terminals — expiry and the queued TTL.
Schedule::command('sms:sweep-expired')->everyMinute()->withoutOverlapping(5);
Schedule::command('sms:sweep-queued-ttl')->everyMinute()->withoutOverlapping(5);
// FR-09's quiet half: the hourly missing-DLR-rate health signal.
Schedule::command('sms:missing-dlr-rate')->hourly()->withoutOverlapping(55);

// Doc 09 FR-07 / Doc 06 FR-11: a customer message whose "ai" job was lost has no ticket and
// nobody is told. Every minute such a message (60 s old, no ticket that was open after it, no decision) goes through
// the classify door again (after an earlier ticket that ended, the reopen job is sent before it), and a decided RG override that is not finished is finished (FR-13). A deadline check on rows, not a poll of a queue.
// OFF until somebody switches it on (TICKETLESS_SWEEP_SCHEDULED=true): on a live system
// run `conversations:ticketless-sweep --dry-run` by hand first and look at the number.
// withoutOverlapping(5): the mark of a run that was killed is gone after 5 minutes, not 24 hours.
Schedule::command('conversations:ticketless-sweep')->everyMinute()->withoutOverlapping(5)
    ->when(static fn (): bool => config()->boolean('ai.ticketless_sweep.scheduled'));

// Doc 04 FR-10 step 5 / FS-02: a customer's file whose job was lost is sent in again. A deadline check on
// rows, not a poll of a queue. Two runs at once send one job too many; the pipeline lets only one work.
Schedule::command('conversations:media-sweep')->everyMinute()->withoutOverlapping(5);

// ADR 0083: files that were added to a reply and never sent go after seven days, with their object in the store.
Schedule::command('conversations:reply-files-sweep')->hourly()->withoutOverlapping(30);
// Doc 15 FR-04, T-02: what the projection jobs left is counted, a new company's store is filled. One writer at a time by a
// lock in the database, so two runs at once only take turns.
Schedule::command('reports:project')->everyMinute()->withoutOverlapping(5);
// Doc 15 FR-04: the numbers that change because time passes. It names things to be counted again; twice is once.
Schedule::command('reports:look')->hourlyAt(7)->withoutOverlapping(55);
// Doc 15 NFR-06: a sample of the numbers is compared with the events behind them. A non-zero exit IS the alarm.
Schedule::command('reports:check')->dailyAt('01:20')->timezone('UTC')->withoutOverlapping(180);

// Doc 15 FR-17, T-05: due report schedules become exports, missed due times are written down, lost export jobs are started
// again. A deadline check on rows under a row lock: two runs at once start nothing twice.
Schedule::command('reports:run-schedules')->everyMinute()->withoutOverlapping(5);
// Doc 15 FR-16: exported files live for a week.
Schedule::command('reports:exports-prune')->hourly()->withoutOverlapping(55);
// Doc 17 FR-12, NFR-03: link new audit entries and seal closed days, a job per company. A deadline
// check on rows, not a poll of a queue. Two runs at once find the company's lane taken.
Schedule::command('audit:chain')->everyMinute()->withoutOverlapping(5);
// FR-12: the nightly sample. After midnight's seals, before the working day.
Schedule::command('audit:verify-sample')->dailyAt('01:15')->timezone('UTC')->withoutOverlapping(60);
// FR-12, FS-04: waiting seals to the outside anchor; nothing waits while no anchor is configured.
Schedule::command('audit:anchor')->everyFiveMinutes()->withoutOverlapping(10);
// FR-06: who looked at the audit log yesterday, one entry per reader.
Schedule::command('audit:access-summary')->dailyAt('00:20')->timezone('UTC')->withoutOverlapping(30);
// FR-14, FR-17: a finished export can be downloaded for three days; this removes the copy after that.
Schedule::command('exports:tidy')->hourlyAt(25)->withoutOverlapping(30);
// FR-15, FS-03: an approved erasure whose worker was lost goes on.
Schedule::command('erasures:resume')->everyFiveMinutes()->withoutOverlapping(10);
// FR-10 and Doc 04 T-08. These two DELETE old data for good, so they are OFF until the owner
// switches them on (docs/runbooks/retention-switches.md). `--dry-run` shows what would go.
Schedule::command('audit:retention')->monthlyOn(2, '04:30')->timezone('UTC')->withoutOverlapping(120)
    ->when(static fn (): bool => config()->boolean('audit.retention.scheduled'));
Schedule::command('messages:retention')->dailyAt('04:50')->timezone('UTC')->withoutOverlapping(120)
    ->when(static fn (): bool => config()->boolean('audit.retention.messages_scheduled'));

// ADR 0026: the scheduler's sign of life for `ops:doctor` (it runs on another machine there).
Schedule::call(static fn () => App\Support\Operations\Heartbeat::beat(App\Support\Operations\Heartbeat::SCHEDULER))->everyMinute()->name('platform:heartbeat');
