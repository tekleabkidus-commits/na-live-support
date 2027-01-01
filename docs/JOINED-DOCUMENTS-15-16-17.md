# Documents 15, 16 and 17 and the repairs on one branch

`claude/all-documents-joined` starts at `main` (`9afd9f0f`) and joins four lines of work that were built side by side:

| Line           | Branch                                                   | What it brings                                                                                                                                     |
| -------------- | -------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| Repairs 1 to 6 | `claude/repairs-1-inbox` … `claude/repairs-6-bot-method` | files in a reply, Telegram menu and texts, links for customers, read-only mode, webhook destinations, SMS gateways, voice notes, connection method |
| Document 16    | `claude/doc16-settings-branding`                         | settings engine, modules, languages, look, notifications, configuration files                                                                      |
| Document 15    | `claude/doc15-reports`                                   | reports, live floor, dashboards, exports, schedules                                                                                                |
| Document 17    | `claude/doc17-audit-privacy`                             | audit matrix and chain, holds, erasure, customer data export                                                                                       |

Nothing of a line was left out. Where two lines had built the same thing, one of them stayed and the other one uses it. This page says which, and why.

## One builder for each thing

| Two lines had                                                                                                | What stands now                                                                                                                          | Why                                                                             |
| ------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------- |
| A page for the reply window (repairs) and a settings engine (Doc 16)                                         | The window page draws the rows of the settings engine, inside the page with what the platform learned, its record, preview and simulator | One way to save a setting: version check, second person, history (Doc 16 FR-08) |
| Two lists of the company's languages                                                                         | `Languages` of Document 16; Telegram texts and `/language` ask it                                                                        | One place decides which languages a customer is offered                         |
| Two bells for a bot without its settings at Telegram                                                         | The notice of Document 16, once a day for each bot                                                                                       | The same fact must not ring twice                                               |
| Mail of a finished report (Doc 15) and a gate for every notice (Doc 16)                                      | `ReportBell` hands the notice to `NotificationGate`; the mail of its own is gone                                                         | Quiet hours, mandates and the limit of mails hold for reports too               |
| A company that is suspended (repairs) and a module that is off (Doc 16), both at the last step before a send | The lane worker and the SMS queue ask both gates                                                                                         | One does not know the other's reason                                            |
| `AuditLogger` changed by all                                                                                 | Document 17's, which also remembers the last entry's id for Document 16                                                                  | The chain needs one writer                                                      |
| The organization page, drawn again by Doc 15                                                                 | Its new drawing with the stop button of Doc 16 and the compliance links of Doc 17                                                        |                                                                                 |

## What only the join needed

- **Every action has a class.** 55 actions of Documents 15 and 16 and of the repairs have their line in the audit matrix, a phrase in both languages, a module and an object name.
- **An erasure knows the new tables.** It also takes the files that staff chose in the reply box, whole messages that wait for a channel that is
  switched off (released later, they would bring the person back), notes about messages deleted before they arrived, notices by email and SMS to staff,
  and lists of tickets as files: nobody can take one line out of a file, so the company's lists go and can be made again. Files of figures stay.
- **The map of personal data** names all 35 new tables and 13 new event fields (`registries/personal-data.php`).
- **Every page is in the sweep** of Document 16 (T-08), the pages of Documents 15 and 17 too; the test now counts the files as well as the controllers.
- Two routes of Document 15 named their method `queue` and `file`. Laravel takes such a word for the facade once the process has used it, so these two name their class.

## The database

21 migrations come after the last one of `main`. They were run on an empty database, and on a database in `main`'s state with test companies in it.
Both end with the same schema, and no row was lost. The way back works for all but the two that give the audit log its partitions and its chain:
these only go forward (Document 17 FR-11). So after going live, going back means the older **code** on the newer schema, never `migrate:rollback`.
