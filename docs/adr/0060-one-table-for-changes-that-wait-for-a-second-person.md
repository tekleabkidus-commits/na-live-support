# ADR 0060: One table for changes that wait for a second person

**Status:** accepted
**Date:** 2027-01-01
**Touches:** Doc 16 SEC-01, FR-10; Doc 03 T-06, EC-08; CLAUDE.md N-08.

## Context

Document 16 wants the four-eyes option for security settings, publishing a look, mandates and imports. Document 03
has it for permissions, in `pending_grants`: a table made of a permission, a person and an effect. None of the new
changes fits into those columns.

## Decision

`pending_changes` holds an action, its payload and the words in which both people read it. A module says once how its
action is carried out (`PendingChanges::applyWith`). The rules are the same for all of them: the second person is
another person, holds the same right, sees the old and the new value, and the change is checked again at the moment it
is made, because the world moved on while it waited. It waits until somebody agrees, refuses or takes it back.

Module switches and stop controls do **not** wait. They are what somebody reaches for at night while customers are
harmed, and one person has to be enough.

## Considered

- **More columns in `pending_grants`.** It would have carried both meanings for ever, and its approval is part of the
  permission cache.
- **A table for each kind of change.** Four times the same rules, four chances to forget one.

## Consequences

- A secret is never put into the table: a changed secret is saved at once, by one person, and its entry says so.
- Taking it away again: switch `rbac.four_eyes` off; the table can stay empty.
