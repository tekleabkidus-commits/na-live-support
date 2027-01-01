# Document 16: plan and decisions

White-label, settings and feature flags. The checklist with one line for every requirement is
[SESSION-16-CHECKLIST.md](SESSION-16-CHECKLIST.md); this page says how the work was cut, what was
decided on the way and why, and where it meets the work next door.

**Go-ahead.** The owner asked for documents 15, 16 and 17 on 2027-01-01 and gave the approval for the
plan and the building choices in advance ("you don't need any approval from me"). What the owner did
not give is the step to the live system: this branch ends in an open pull request.

## 1. The order of the work

1. **Settings pages** (FR-08 to FR-10): the registry draws the pages; no page is written for a key.
2. **Switches** (FR-11, FR-12): store, board, off-behaviour, parked work, the stop page.
3. **Languages and texts** (FR-06, FR-07): own wording over the shipped texts, hits, import and export.
4. **Branding** (FR-01 to FR-05): draft, checks, publish, rollback, look of every surface, e-mails, senders.
5. **Notifications** (FR-09): one gate, three layers, mandates, quick mute, the events other documents left here.
6. **Configuration file** (FR-13): export and import, per row, signed.
7. **Smaller duties** of other documents: staff picture, quality criteria, review checklist.
8. **The hostile sweep** (T-08), the full test run, the checklist line by line.

## 2. What is new in the code

| Part                                      | Where                                                                                               |
| ----------------------------------------- | --------------------------------------------------------------------------------------------------- |
| Settings pages, four eyes, start list     | `app/Domain/Settings`, `resources/js/Pages/Admin/Settings`                                          |
| Configuration file                        | `app/Domain/Settings/Transfer`, `app/Jobs/Settings/RunImport.php`, `php artisan configuration:file` |
| Modules, switches, parked work, stop page | `app/Domain/Modules`, `app/Support/Flags`                                                           |
| Look, checks, pictures, senders, e-mails  | `app/Domain/Branding`, `app/Mail`, `resources/views/mail`                                           |
| Languages, own texts, hits                | `app/Domain/Translations`, `app/Support/I18n`                                                       |
| Notification gate, preferences, delivery  | `app/Domain/Notifications`                                                                          |
| Sweep of every page                       | `tests/Browser/theme-sweep.spec.ts`, `tests/Browser/support/surfaces.json`                          |

Tables, all with row protection and column grants: `pending_changes`, `tenant_feature_flags`,
`parked_module_work`, `tenant_languages`, `translation_overrides`, `translation_hits`, `brand_assets`,
`theme_versions`, `theme_drafts`, `email_template_pins`, `sender_domains`, `notification_profiles`,
`notification_user_prefs`, `notification_role_defaults`, `notification_deliveries`, `config_transfers`, `config_transfer_rows`,
`staff_pictures`. Every migration only adds (C-12).

## 3. Decisions

**Settings**

- What a page needs to know about a key stands beside the key in `registries/settings.php` (`ui`). A key that
  says nothing is placed by its name and drawn by its type, so a key of a later document is on a page on its first day.
- "Channels" is a group of its own. Document 16 names fourteen groups; the Telegram and web chat keys fit none of them.
- Four eyes waits in one table, `pending_changes`, for security settings, publishing and going back, mandates
  and imports. Switches and stops are left out: an emergency brake must not wait for a second person. ADR 0060.
- Running reply-time clocks keep their times when the company's time zone changes; the page says so before saving.
- The company's name is one value, `tenant.company_name`; the look has its own `product_name`.

**Switches**

- Thirteen modules, all on at first. Copilot and Chatbot need the Knowledge Base.
- Off means: no menu row, no surface, every door answers `feature_disabled`, new work is parked whole and
  let through in order afterwards. ADR 0061.
- Telegram off acknowledges and parks. Voice off parks a message with a voice, everything else goes on.
  SMS off keeps document 14's skip. Uploads off covers our own upload buttons; a photo a customer sends in
  Telegram still arrives, because refusing it would lose a customer's words.
- Reply-time clocks run on while SLA is off and tell nobody; what came due is told late, marked as late.
- `messaging.hold_all_sends` holds every channel; `sms.hold_all_sends` stays for SMS alone.

**Languages and texts**

- Own wording lies over the shipped text of the same language, in every hop of the fallback chain.
- Texts with a legal duty (responsible gaming, opt-out) are locked in the text table and edited in their own editor.
- A language can be shown to customers only when the company's own texts exist in it. The platform's own texts
  fall back to English and only inform.
- Oromo is in the list of languages, off everywhere, with no translation yet.

**Look**

- One accent color; the dark theme is worked out from it. The meaning colors (danger, warning, good) cannot be changed.
- The contrast check has no way past it (N-18). An unreadable color is refused with the nearest one that reads.
- E-mails are drawn when they are sent, one layout with one body each, and can be held at a version. If the layout
  fails the mail goes as plain text. ADR 0062.
- A drawing (SVG) becomes pixels for mail programs in the browser that sent it, because the server has no program for it.
- A guest sees the look of the company whose link they followed, else of their last visit, else of the only company, else the platform's.
- A page that is open takes the new look within 45 seconds without a reload.
- Only the Ethiopic font file is in the repository. The list of Latin fonts names fonts of the system until the files are there.

**Notifications**

- Choice of the person, else standard of the role, else of the platform. A mandate cannot be switched off and falls
  back from SMS to e-mail to the bell.
- The quick mute silences e-mail, SMS and the desktop; the bell still counts.
- At most twenty mails an hour for one person; a full quota is told once a day.
- If the gate cannot read the preferences, the bell gets the notice: nothing is lost in silence.

**Configuration file**

- Signed; a file that was changed by hand is refused. Secrets, people's own choices, stops and what the platform
  holds are never in it. Nothing is removed by an import, and the look goes into the draft only. ADR 0063.

**Smaller duties**

- A staff picture is put up by the person, seen by colleagues, never by customers.
- The quality criteria and the review checklist are ordinary settings now (`ai.qa.rubric`, `kb.review.checklist`);
  the file that stood in for the criteria is gone.

**From the second look over the checklist**

- From which addresses a role may sign in (document 02, SEC-05) stands on the page "Security". Nobody can shut
  themselves out with it, and it waits for a second person when the company wants two.
- The stop page opens with any one of the three rights it uses. Each control still asks for its own.
- The pages for switches and stops look again every 15 seconds: two people may work on one incident.
- When the choices of a person could not be read, the bell gets the notice at once and the e-mail is tried again
  for some hours. Before, it was lost.
- Two e-mails have a template and are sent by nobody yet: the one for a resolved ticket (a customer has no e-mail
  address here) and the one for a scheduled report (document 15). The dialog before a publish does not count them.
- Budgets in `SettingsBudgetsTest` are asserted five times over in CI, whose machines are slower and shared;
  `PERF_BUDGETS_ENFORCE=1` asserts them as they are written.

**From an independent check of the finished work**

- A message takes two jobs to be saved and its deletion takes one, so the deletion can be first. It is written down
  (`early_message_deletions`, numbers only) and made the moment the message is there. This also holds without a
  switch, when both come close together.
- The DNS of an own sender address needs a fourth record, made for the one company. SPF and DKIM are the same for
  every company here, so they cannot say whose domain it is. A domain is verified for one company at a time.
- A change that waits for a second person keeps what it was based on. If that moved, it is refused and the page says
  what stands there now.
- The pixels of a drawn logo are taken once, before the first publish, with an entry in the log.
- The list of sign-in addresses needs the right to manage roles. The right to change settings is not enough.
- Every write changes a mark beside the shared copy, for switches, texts, looks, languages and settings. A server
  that read the table before the write cannot put its answer back after it.
- While everything is held, the door for the chat by e-mail answers that e-mails cannot be sent now. E-mails to the
  own team, like a new password, still go; the stop page says both.
- Two notices to a colleague within ten minutes are two text messages. The rule against doubles is for customers.
- What was handed out from behind a switch is removed after 30 days. What waits cannot be removed, by the database's
  own rule.
- In the dark website chat a company's color is the lighter shade that can be read there, as in the staff app.

- The menu of the website chat had a "Privacy" button that only closed the menu. The company's own links stand
  there now; a company without a link has no row for it.

**Left out, on purpose**

- A company's own web address for the staff app (§19 names it as later work).
- MJML: document 16 names it as one way; plain templates with inline styles do the same without a new dependency.

## 4. Where documents 15, 16 and 17 meet

| Place                            | What to do when they join                                                                                                                                                       |
| -------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `registries/*.php`, `lang/*`     | Each document adds its own block at the end. Both sides stay.                                                                                                                   |
| Reports module card              | `ModuleUsage` counts nothing for reports yet. Document 15 adds the number of saved reports there. The routes `reports.*` are switched by the module already.                    |
| Scheduled reports                | Document 15 announces a finished report with its own event; `NotificationGate` delivers it. The family for it is the one line to add in `registries/notification-families.php`. |
| Audit log page (document 17)     | The rows of an import result get their link when that page exists. An import and a published look link to their entries by the entry's id (`AuditLogger::last()`).              |
| Erasing a customer (document 17) | `parked_module_work` holds a customer's words while a module is off, `notification_profiles` a colleague's phone number. Both belong into its list of places.                   |
| Retention settings (document 17) | They are on the Files page and carry the note about legal hold. New keys of document 17 appear there without a change.                                                          |

**Files that two branches changed** (tried on 1 January, 01:33 UTC). Git cannot join these by itself; in every one
both sides add, so both stay:

- with 15: `SafeToRunAgain.php`, `PageCapabilities.php`, `bootstrap/app.php`, both exempt lists in `ci/`,
  `EVENT-CATALOG.md`, `lang/*/org.php`, `audit-coverage.php`, `notifications.php`, `design-tokens.css`,
  both `BackofficeShell.vue`, `NotificationBell.vue`, `Organization.vue`, `tests/Pest.php`.
- with 17: `AuditLogger.php`, `LandingPage.php`, `PageCapabilities.php`, `bootstrap/app.php`, `BUILD-STATUS.md`,
  `EVENT-CATALOG.md`, `audit-coverage.php`, `traceability.yaml`, both `BackofficeShell.vue`, `Organization.vue`.

After a join three checks say what was missed: `SurfaceInventoryTest` (a new page belongs into the list the sweep
reads), `OneGateForNoticesTest` (a notice goes through the gate) and the gate `string-lint`. No migration, decision
number or test helper has the same name on two branches.

**Order to join:** 15, then 16, then 17. Document 16 reads what 15 counts, and 17 reads everything's entries.
Any order works; the later one takes main in and keeps both sides of the shared files.

## 5. Open for the owner

1. Font files for Latin letters, or the system fonts as they are.
2. The mail service, and with it the values a company adds to its DNS (`MAIL_SENDER_*`).
3. One `CONFIG_FILE_KEY` for the test system and the live one, if files are to be carried between them.
4. A native reader for the new Amharic texts.
5. The step to the live system.
