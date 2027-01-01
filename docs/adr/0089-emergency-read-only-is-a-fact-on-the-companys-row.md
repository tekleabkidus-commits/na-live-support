# 0089 — The emergency read-only mode is a fact on the company's row

## Status
Accepted — 2027-01-01. Adds no dependency and no setting; one column (`tenants.read_only_since`) with a guard trigger.

## Context
Doc 01 FS-03 wants an "emergency read-only mode flag" for the day when the isolation of companies is in doubt. The flag
`platform.emergency_read_only` was registered and nothing read it. The flag store of this stage keeps a position only inside
one process, so a console could not turn it on for the web servers.

## Decision
1. **The position is a column on the company's row.** The door check reads that row anyway on each staff request, so the mode
   costs no query, works at once on every server, and does not depend on a cache or a flag store that may itself be in doubt.
   `FeatureRegistry::active('platform.emergency_read_only')` gives the same answer.
2. **Only `EmergencyReadOnly` can move it.** A trigger refuses every other write, the way `state` is guarded. It is moved from a
   console (`tenant:read-only`), with a reason in the audit trail. No setting, door or screen of a company can move it.
3. **Shut by default.** `EnforceTenantState` stands before every staff and machine door. In the mode it answers
   `503 emergency_read_only` to everything that is not a plain read. 503, because the request is right and works later; the inbox
   already keeps the text of a reply after a 503.
4. **The short list of doors that stay open** is `ReadOnlyDoors::STAY_OPEN`, each with its reason: what signing in and out needs,
   the sign "I am still here", cancelling a group SMS, and questions that are sent as POST and store nothing. The AI's stop switch and
   "hold everything we send" are one door for both directions each: open to stop, shut to start again. They stop work that goes on by itself. `ReadOnlySweepTest` walks the route list.
5. **What comes in stays open:** channel webhooks and the chat widget are on other surfaces and are not asked.

## Consequences
- The mode stops people, not the background work: replies already waiting, automation, AI and the schedules go on, because
  FS-03 speaks of a mode "while diagnosing" and stopping a company whole is what a suspension is for.
- `--all` is one write and one audit entry for each company, not one switch above them. A company that is created while the
  mode is on starts without it. The command names each company that failed and then ends with an error.
- When the flag store of Doc 16 arrives, this flag keeps its own source: its resolver is defined after the registry's.
