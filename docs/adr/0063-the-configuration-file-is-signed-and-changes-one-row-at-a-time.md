# ADR 0063: The configuration file is signed, and changes one row at a time

**Status:** accepted
**Date:** 2027-01-01
**Touches:** Doc 16 FR-13, T-07, SEC-04, BR-03, BR-07, EC-08, FS-04; CLAUDE.md C-13.

## Decision

- **Signed with a shared key.** The file ends with an HMAC over everything before it. The key is `CONFIG_FILE_KEY`, or
  is made from `APP_KEY` when that is empty. Two systems read each other's files only when both have the same key.
- **A secret has no way in.** Each area builds its rows from a list of types, and the secret type is not in the list. A
  value that is encrypted cannot be turned into a row at all.
- **An import is a list, not a merge.** Every row is compared with the value of now, checked by the same rules as the
  page, and ticked by a person. Each applied row is an ordinary change with its own entry in the log.
- **A run stops at the first failure and takes nothing back.** What was applied was right by itself. The list shows
  what is done, what failed and what was not tried, and goes on from there.
- **The look goes into the draft.** A person looks at it and publishes it (BR-03).
- **Nothing is removed.** What the file does not name stays.

## Considered

- **A key pair.** Nobody outside the platform has to check a file, so the second key would be one more secret to keep.
- **All or nothing.** Settings, pictures, calendars and texts live behind different doors with their own events; one
  transaction over all of them would hold locks for the whole run and lose the good rows with the bad one.
