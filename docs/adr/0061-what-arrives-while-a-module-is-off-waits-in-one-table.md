# ADR 0061: What arrives while a module is off waits in one table

**Status:** accepted
**Date:** 2027-01-01
**Touches:** Doc 16 FR-12, T-06, EC-06, BR-04, NFR-03; Doc 05 (suspension), Doc 14 A-67; CLAUDE.md C-06, C-09.

## Context

T-06 speaks of pausing a module's consumers with Horizon's supervisor signals. Horizon's queues are shared by all
companies: a paused supervisor would stop the module for everybody, and the switch belongs to one company. Jobs left
on the queue would also lose their place when they are tried again, and a Telegram update is acknowledged before
anything is queued at all.

## Decision

A module names its durable consumers in the registry (`parks`). While it is off for a company, the consumer
(`HoldWhileModuleIsOff`) writes the event's id, or the whole Telegram update, to `parked_module_work` and ends. When
it is on again, one job for each company hands the work out, oldest first, one at a time in its conversation, and
newer work queues up behind what still waits. A sweep each minute finds what a stopped release left.

## Considered

- **Releasing the job back to the queue with a delay.** Ten thousand jobs would go round every minute, and the order
  would be lost (C-09 protects against twice, not against the wrong order).
- **Pausing Horizon.** It stops every company.

## Consequences

- Handed out in order is not saved in order: a message takes a second job. What refers to a message that may still
  be on its way, its deletion, is kept until the message is there (`early_message_deletions`).
- The table forgets what was handed out 30 days ago. A rule of the database keeps what still waits.
- The number on the card is a count of rows and is right.
- SMS has its own answer and keeps it: a text that would have gone is written down as skipped (A-67).
- A stop (AI, rules, sending) is no module: what waited behind it is let go by a person, now or never.
