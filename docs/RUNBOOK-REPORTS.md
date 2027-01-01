# Runbook — the numbers of the reports are late or wrong (Doc 15 FS-01, NFR-03, NFR-06; Doc 18 FR-22)

The reports are counted from the event history. Nothing in them is the only copy: every number of the last 13 months can
be worked out again. Older months cannot (Doc 01 NFR-07), so never delete rows of `reports_aggregates`.

## What tells you

| Sign | Where | Meaning |
|---|---|---|
| `reports.projection_lag` (error, every minute) | log of `reports:project` | the counting is more than two minutes behind the events (the budget is one) |
| `reports.drift` (critical) and exit code 1 of `reports:check` | the nightly run, 01:20 UTC | stored numbers differ from the events; the check has already put the found ones right |
| `reports.projection_failed` (error) | log | one object cannot be counted; the others go on, it is tried again |
| `reports.metric_broken`, `reports.panel_failed` (error) | log, with the key | one number cannot be built; its card says so, the rest of the page works |
| “Figures may be up to … behind”, “Figures not verified”, “Verification paused” | top of every report | what the readers see meanwhile |

The live floor does not depend on any of this (FS-02). Nobody has to stop working.

## First fork: late or wrong?

**Late.** The numbers are right, only old.

1. Is the scheduler alive? `php artisan ops:doctor` names it. `reports:project` runs every minute and is the net under the
   queue `reports`.
2. Count what waits by hand, for one company: `php artisan reports:project --tenant=<id>`. Run it again until it says
   `0 objects counted`. It may run beside the scheduler; a lock in the database lets only one of them count.
3. The lag grows all the same: look for `reports.projection_failed`. The source and its id stand in the line.

**Wrong.** A check found a difference, or somebody disputes a number.

1. Open the list behind the number on the page first. Most disputes end there: a merged ticket, another calendar, spam.
2. Work the number out again for the days in question:

   ```
   php artisan reports:rebuild tickets.frt_bh.median 2026-12 --tenant=<id>                    # one number, one month
   php artisan reports:rebuild all 2026-12-01..2026-12-07 --tenant=<id>                       # everything, one week
   ```

   The range is in the company's own time zone. The command can be stopped and started again. The last good numbers stay
   on the pages until the new ones are there, with the banner “Verification paused”.
3. Check: `php artisan reports:check --tenant=<id>`. It must say `0 differ`; then the badge comes back by itself.
4. It differs again after a rebuild: this is a fault in the counting, not in the data. Keep the keys from the
   `reports.drift` line, write a fixture that shows it (`database/seeders/Support/GoldenWeek.php`), fix it, rebuild.

## After a new version of a number

A change to how something is counted must be followed by `reports:rebuild <key> <range>` for every company, or the nightly
check will report the old rows as drift. Do it outside the busy hours: one number over one month takes minutes.

## Done when

- `reports:check` ends with exit code 0, and the badge on the pages says “Figures verified”;
- `reports.projection_lag` is quiet for an hour;
- the cause is written down with the fixture that proves it is gone.
