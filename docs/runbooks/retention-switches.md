# Runbook: the two switches that delete old data for good

Both are **off**. Nothing old is deleted until the owner switches one on. What is deleted cannot be brought back, except from a
backup, and only as long as that is kept (35 days).

| Switch | What it deletes when it is on | What stays |
|---|---|---|
| `AUDIT_RETENTION_SCHEDULED=true` | Every month, on the 2nd: audit entries older than the company's own period (`audit.retention.months`, never under 24 months). | Entries under a legal hold. A month of a company that does not pass the tamper check (docs/runbooks/audit-mismatch.md). Every seal, so what is left can still be checked. |
| `MESSAGES_RETENTION_SCHEDULED=true` | Every day it looks, and once a month finds something: whole months of customer messages older than `retention.messages.months` (13), with their texts and earlier versions. | Conversations under a legal hold (they are copied first). Tickets, customers and reports. |

## Before switching one on

1. Look at what would go. These commands delete nothing:

   ```
   php artisan audit:retention --dry-run
   php artisan messages:retention --dry-run
   ```
2. Ask whether any dispute, audit or investigation needs something from those months, and make a legal hold for it
   (Backoffice → Audit log → Legal holds).
3. Ask whoever advises the company on the law whether 24 months, or 13 for messages, is right for a betting operator. The
   system enforces a period; it does not know the law.

## Switching on

Set the variable in the environment and restart. Audit entries go on the 2nd of the month, messages in the next night. To run once by hand:
`php artisan audit:retention --force` or `php artisan messages:retention --force`. Without `--force` both only count, as long as the switch is off.

## Switching off

Remove the variable and restart. What was deleted stays deleted.
