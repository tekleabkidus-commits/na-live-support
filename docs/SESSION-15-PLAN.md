# Session 15 — plan and decisions for Document 15

Scope: Document 15 complete. The line-by-line list is `docs/SESSION-15-CHECKLIST.md`. Branch `claude/doc15-reports`; joining main and going live wait for the owner.

## 1. How it works

```
outbox relay ─► ReportTouchConsumer (queue family "reports")      one row per touched object
                 └► report_touches  (tenant, source_type, source_id)
ProjectReports (one at a time per tenant)
   takes touches ─► a FactSource per kind re-derives ALL facts of that object from the truth
                 └► report_facts        one row per counted thing, with its dimensions at event time
                 └► reports_aggregates  the touched hours, then their days (and closed months)
MetricQuery(key, range, grain, dimensions, filters, viewer)  reads reports_aggregates only
   └ pages · dashboards · exports · schedules · GET /v1/reports/{key} · TV
DrillDown  reads report_facts: the list behind a number is made of the same rows as the number
nightly: ReportSampler (re-derive a sample, compare, zero tolerance) ─► the verified badge
live:    LiveFloor (Redis, seconds) ─► the supervisor screen; never a report
```

Order of work (§21): registry and three golden metrics (first reply, SLA attainment, the AI triad) through page, dashboard, export and API; then the other families; then the live floor, builder, exports and schedules; then the proof.

## 2. Decisions (ordinary technical choices, taken in the session)

| No | Decision | Why |
|---|---|---|
| P15-1 | **Re-derive instead of accumulate** (deviation from T-02's “ON CONFLICT accumulate with event-id dedupe sets”). An event only names the object that changed; the projector replaces all facts of that object. | Repeated, late and disordered events, spam marks and unmarks, merges and edits all converge to the same rows, with no dedupe set to lose. It is the pattern of `RollupConsumer` and `ListProjector` in this repository. ADR 0065. |
| P15-2 | Two tables: `report_facts` (what drill-down lists, 13 months) and `reports_aggregates` (what numbers are read from, for ever). | BR-06: a number and its list come from the same rows, so they cannot disagree. |
| P15-3 | Median and p90 come from a value→count map kept in each bucket, so they are exact over any range. Median is the mean of the two middle values, p90 the nearest rank. | A median of medians would be a wrong number. |
| P15-4 | Buckets start on the full hour of the company's time zone and are stored as UTC instants. For whole-hour zones this is the UTC hour of EC-01. Days and closed months are rolled up from them. | A zone like +05:30 would otherwise cut every day in the wrong place. A 25-hour day has 25 buckets. |
| P15-5 | Dimensions are taken at event time from the event history. Team membership had no history, so a trigger on `team_members` writes one (`report_team_memberships`). | EC-04. |
| P15-6 | A fact is stored at the moment the thing happened: a first reply counts in the hour of the reply, a resolution in the hour of the resolution. | It is the event stream's own time, and closed periods stay closed. |
| P15-7 | **Repeat contact** = a new ticket or a reopening within 30 days after a resolution for the same customer, divided by resolutions. | FR-02 says “contacts per resolution”; 30 days is Doc 08's own window. |
| P15-8 | **Deflection** = conversations with an article view or an AI citation and no ticket in that conversation within 24 hours, divided by all conversations with a view or citation. A view with no conversation cannot be judged and is left out. A view younger than 24 hours is not counted yet. | Doc 10 FR-12. |
| P15-9 | **AI contact** = a run of chatbot turns in one chat that ends with an answer that closes it, with a handoff, or with 24 hours of silence. Resolution rate = closed by AI ÷ all AI contacts. | A Telegram chat never ends, so “conversation” would count a customer once for ever. |
| P15-10 | **Active time**: each five-minute slot in which a person did something (message, note, change on a ticket) counts as five minutes. Never the status clock. | BR-07. Every slot can be drilled into. |
| P15-11 | **Utilisation** = open assigned tickets ÷ capacity; **workload balance** = most ÷ least assigned. Both at the end of each period, both without names. | Rebuildable from the facts, and no clock. |
| P15-12 | **Active conversations** is given per day (average and peak). | Hours cannot be added for a distinct count, and an approximate number would break the one-truth rule. |
| P15-13 | Numbers with no department (widget loads, SMS campaigns, article views) are shown to people with the scope All only. Others read that the number is company-wide. | A narrower scope must not see what it cannot attribute. |
| P15-14 | Responsible-gaming rows carry a mark and are left out for people without `customers.rg_flag.view`. | Doc 08 BR-03: absent, not hidden. |
| P15-15 | PDF with the dompdf already in the lock file; Excel written as a stream with PHP's own Zip and XML writers. No Browsershot and no Laravel Excel. | Both would be new packages (one with a browser). ADR 0009 already chose dompdf and its Ethiopic fonts. ADR 0066. |
| P15-16 | The live floor is rebuilt from the truth at most once a second per company after an event, kept in Redis with an end time, and announced on `tenant.{id}.supervisor` with a version number only. Each screen then fetches what its viewer may see. | T-03 asks for counters with truth-syncs. Rebuilding is a truth-sync each time, so a counter cannot drift; and no name crosses the channel (SEC-05). |
| P15-17 | A shared dashboard is computed for each viewer. “As role X” in the preview uses that role's scopes with the previewer's own teams, and never shows more than the previewer may see. | FR-15 without giving rights away. |
| P15-18 | A TV screen opens with a link that holds a one-dashboard display token. It can read that dashboard only, as its creator's scope, without personal numbers. It ends when it is revoked, when it expires, or when its creator loses the right. | SEC-04, US-05. |
| P15-19 | Scheduled reports go to staff only, by the bell and by email with a link to the file; the file needs a sign-in. | FR-17 names staff users and roles. Sending company numbers outside would be a new decision for the owner. |
| P15-20 | The waiting for an agent's answer begins with the first customer message that is a question to the team. A command or a press that the channel's own self-service answers (`channel_meta.self_service`) begins none, except where it asks for a person (`for_staff`). Tested in `OrderOfThingsTest`. | The reply clocks of Doc 12 leave the same messages out, so the two numbers agree. The mark comes with the repairs of Doc 05; until it is there, nothing changes. |
| P15-21 | `ticket.waiting` says which department the ticket had and has. The reports take the past of a ticket from that, never from its department of today. Tested in `OrderOfThingsTest`. | EC-04. Once a place in a queue can change the department without a transfer, nothing else says when it did. |
| P15-22 | A finished file remembers whose eyes it was written with (`written_scope`); what was asked for stays frozen (`scope`). The door lets its reader in when they may see at least that much today. Tested in `ExportRightsTest`. | SEC-03, EC-10. A file kept for a week must not outlive a right. |

## 3. Where the three sessions meet (Documents 15, 16, 17)

Shared files are touched with small, separate blocks: `registries/*.php`, `routes/web.php`, `routes/api.php`, `routes/channels.php`, `routes/console.php`, `ConsumerRegistry`, `EventCatalog`, `lang/*`, the Backoffice menu. Migrations carry the date 2027-01-01 with the numbers 0015xx. ADR numbers are 0065 and 0066 (Document 16 uses 0060 to 0063, Document 17 uses 0071 and 0072).

- Document 16 delivers notifications: Doc 15 calls one class (`ReportDelivery`) and nothing else.
- Document 17 reads the audit log: Doc 15 writes through the existing `AuditLogger` and adds keys to `registries/audit-coverage.php`.
