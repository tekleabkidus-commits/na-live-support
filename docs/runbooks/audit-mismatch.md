# Runbook: a day of the audit log does not match its seal (Sev-1)

The alarm is the log line `AUDIT CHAIN MISMATCH` (metric `audit.verify_mismatch`), the entry `audit.verify.mismatch`, and a red
banner on every page of Backoffice → Audit log. It means that an entry, a link or a seal was changed or removed by something
with full power over the database. The application itself has no right to do that.

**First, keep everything as it is.** Do not repair, delete or re-seal anything. The difference is the evidence.

1. **Note the place.** The alarm names the company, the day, the position and the kind:

   | Kind | What was found |
   |---|---|
   | `entry_changed` | The entry is there, but its content is not what was linked. |
   | `link_missing` | A position in the chain is empty. |
   | `link_changed` | A link does not follow from the one before it. |
   | `entry_missing` | An entry is gone that retention did not remove. |
   | `entry_missing`, at once and not at night | Somebody removed the entry within the minute before it was linked. The alarm comes from the linking itself, and the empty place stays in the chain. |
   | `entry_without_link` | An entry of a sealed day stands outside the chain: it was put in afterwards. |
   | `seal_changed` | The seal itself, or its tie to the day before, was changed. |
   | `seal_differs` | The links are whole, but not the ones that were sealed. |

2. **Check it again, and keep the signed report.**
   `php artisan audit:verify {company} {day} --out=mismatch.json`
   Check the days before and after too, to see how far it goes.
3. **Stop the automatic deletion** if it is switched on (`AUDIT_RETENTION_SCHEDULED=false`), so that nothing else goes.
4. **Take a copy of the database now**, before the oldest backup expires. Keep the backup from before the day, too.
5. **Compare the entry with a backup** from before the alarm: `audit_log`, `audit_chain`, `audit_day_seals`, for that company and day.
   If the seals are anchored outside, compare `seal_hash` with the copy there: that copy cannot have been changed.
6. **Find out who could.** Only the owner role of the tables (`migrator`) and a superuser can write there. Look at who
   signed in to the database host and which migrations, restores or manual commands ran since the last check that was `ok`
   (`audit_verifications` lists them).
7. **Tell** the owner of the system and the company concerned. If personal data could be involved, their duty to report
   may have a deadline; that decision is theirs.
8. **Afterwards**, write a new entry that says what happened (BR-01: nothing is corrected in place). The day stays marked
   as not matching. That is right: it does not match.

**A false alarm** is possible after a restore from a backup that was taken between two tables, or if somebody changed the
canonical form instead of adding a version (docs/AUDIT-CANONICAL-FORM.md). Both show up as many days at once.
