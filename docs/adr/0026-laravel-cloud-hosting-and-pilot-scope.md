# ADR 0026 — The pilot runs on Laravel Cloud, with Telegram only

**Status:** accepted
**Date:** 2026-12-27
**Owner trigger:** owner ruling 2026-12-27: "we deploy on Laravel Cloud, not on an Ubuntu server.
AI, SMS and website chat stay off for the pilot. Telegram only."

## Context

CLAUDE.md §3 and Doc 18 describe containers we run ourselves. Laravel Cloud runs the
application, its background processes, Postgres, two caches, WebSockets and file storage. It
does not run our other containers: the egress proxy, ClamAV, Meilisearch, Mailpit.

Laravel itself rewrites part of the configuration there, after our files are read: it adds log
channels and replaces the attached storage disk.

## Decision

1. **Same code, two hosts.** Docker stays the development and CI stack. The few differences are
   settings, chosen by `laravel_cloud()` where the platform tells us, and nothing in domain code.
2. **What Laravel Cloud changes at start-up is put right again** in `ManagedHostServiceProvider`:
   the log cleaner (Doc 02 SEC-08) on its log channels, and storage errors that are loud
   (Doc 04 T-04). Two more things: the build saves its own log channel (`LOG_STACK=stderr`). The
   running processes do not have the owner's variables; those are in the `.env` file, which Laravel no
   longer reads once the configuration is saved. So the log channel and level are read from it; and the app starts with nothing attached
   yet, so that `ops:doctor` can say what is missing.
3. **Processes.** One App cluster (Octane) serves the web. One worker cluster with exactly one
   replica runs `horizon`, `outbox:relay` and `lanes:supervise`, one process each, and the
   scheduler. We do not use Laravel Cloud's managed queues: our worker groups per family
   (CLAUDE.md §3) live in Horizon.
4. **`ops:doctor`** tests every service by using it and answers in plain words. The processes that
   have no other sign of life leave a mark in the queue cache (`Heartbeat`).
   Log lines never appear on its screen; they go to the platform's log.
5. **AI, SMS and website chat are off.** AI and SMS addresses are refused (`EGRESS_OFF=ai,sms`,
   ADR 0030), whatever a screen says. Website chat is off because no widget is created;
   `ops:doctor` warns when one exists.
6. **AI off must be quiet.** With every AI provider refused, the first message of a chat goes to a
   person, as Doc 09 FS-01 orders. Every LATER message crashed: the outage path did not know the
   rule the normal path has — an open ticket means a person owns the chat (Doc 06 BR-05). It does
   now (`InboundClassification`).

## Consequences

- **Nobody is flagged for a gambling problem automatically.** The two checks (Doc 09 FR-13) are AI
  calls. With AI off, such a message gets no flag, does not reach the Responsible Gaming queue and
  gets the normal first answer. Agents must do it by hand; the guide says how. Nothing was built.
- The customer's first answer still says "I'm an AI assistant" before it hands over. N-08 forbids
  removing that sentence, and it is sent by the AI path. The owner should know this wording.
- Doc 18's own servers, restore drill in CI, staging copy and dashboards are not built by this.
- Frankfurt is the region. Doc 18 names no country for the data; the owner must be sure that
  Ethiopian law and the operators allow it.
- Proof: `ManagedHostConfigTest`, `OpsDoctorTest`, `ChatbotTurnTest` (last test).
