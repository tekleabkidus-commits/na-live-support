# Document 16: checklist

Every numbered requirement of Document 16, every duty another document or ruling hands to it, and every row of the two frozen design checklists that belongs to it (B6 sections J to P, B7 sections J to V). One line each: where it is built and which test proves it. The wording of the requirement is the document's own.

States: **done** means built and proven by the named test. **partly** means some of it is missing and the line says what. **not done** says why. **not ours** means another document owns the work and the line says which.

Written before the code. The last column was filled in while building, and the whole list was compared with the source documents again at the end.

**307 lines: 277 done, 23 partly, 0 not done, 7 not ours.**

## Functional requirements (§4)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| FR-01 | Theme = versioned JSON {company_name, product_name, logos (light/dark, constraints validated: SVG/PNG, ≤ 512 KB, aspect guidance), favicon set (generated from one upload), color tokens (primary, accent, surface adjustments — validated per FR-04), font selection (curated set incl. Inter, Noto Sans Ethiopic; custom font upload deferred §19), login page (background image/color, welcome copy per language), email header/footer (logo, address block, legal footer per language), copyright line, footer links (label+URL pairs, per language), sender identities (email from-name + from-address per purpose: auth, notifications, reports — domain status read from Doc 18), AI assistant identity slots (name/avatar — content edited in Doc 09’s persona screen, referenced here for inventory completeness), widget brand token hand-off (Doc 13 reads the same token set)}. | partly | ThemePayload, DraftDesk. Missing: font files for Latin letters (only the Ethiopic one is in the repository; the others are fonts of the device), which the owner has to choose | DraftAndPublishTest, PicturesTest |
| FR-02 | Brandable-surface inventory (normative checklist, each themed surface listed with its consuming doc): staff app chrome + login (Doc 02), emails (Doc 02 auth, Doc 12/15 schedules, Doc 16 notifications), chat widget (Doc 13), Telegram persona surfaces (Doc 05/09), SMS sender IDs (Doc 14 — referenced, managed there), exports/watermarks (Docs 04/15), error pages, PDF transcripts (Doc 04). The inventory page renders live thumbnails per surface from the draft theme — the preview IS the checklist. | done | BrandSurfaces, InventoryTab: nine surfaces, each drawn from the draft, each to be looked at closer, every email in every language. Telegram and SMS have no look of their own: their tiles show what the company has there and open its page | settings-branding.spec.ts, OutsideTheAppTest |
| FR-03 | Lifecycle: exactly one published theme per tenant + at most one draft; edit → live preview (per-surface thumbnails + full-app preview mode banner “PREVIEWING DRAFT — visible only to you”) → publish (validation gate) → instant propagation (CSS-variable + config-cache swap ≤ 60 s cluster-wide) → version history with one-click rollback (rollback is a publish of a prior version — same pipeline, same audit). | partly | ThemePublisher, ThemeStore, PageLook; going back is a publish. An open page asks every 45 s. The 60 s are not measured over several live servers | DraftAndPublishTest, LookOfPagesTest, settings-branding.spec.ts |
| FR-04 | Validators (publish gates): color contrast (WCAG AA pairs computed across the token matrix; failing combinations block publish with auto-suggested nearest-passing values — the Doc 13 validator is this one, shared); asset constraints (type/size/dimensions); footer-link URLs (https, no javascript:); email templates render-tested (variable resolution + client-safe HTML subset); missing-language completeness warnings (non-blocking for optional surfaces, blocking where a language is customer-enabled — Doc 12/13/14 completeness-gate family). | done | ThemeChecks, ContrastMatrix, ImageContrast, LinkRule, EmailSafety | DraftAndPublishTest, PicturesTest, SendersAndEmailsTest, tests/Unit/Theme/ContrastValidatorTest |
| FR-05 | Nothing-hardcoded enforcement: the CI string-lint (Doc 01 FR-09) fails builds on user-visible literals outside the i18n/theme layer; a release-gate visual sweep renders the surface inventory under a hostile test theme (garish colors, long names, RTL strings) asserting zero unthemed remnants — the “find the hardcoded blue” test, automated. | done | ci/string-lint.php, shown a page with a word in it; TestLanguage and the sweep over every page, every settings group, every part of the branding, the error page, a printed chat and every email | tests/Unit/StringLintGateTest, theme-sweep.spec.ts, widget-sweep.spec.ts, SurfaceInventoryTest |
| FR-06 | Two string classes, one manager: (a) platform UI strings — code-registered keys (the auth.*, inbox.*, tickets.*… namespaces from every doc) shipped in en + am, operator-overridable per key per language (override renders instead of the shipped value; a “modified” badge + reset-to-shipped per key); (b) operator content strings — customer-facing template text the modules registered (bot greetings/templates Doc 05 FR-28, widget welcome Doc 13, CSAT labels Doc 12, RG template Doc 09 [edit gated by ai.guardrails.edit, cross-linked], SMS templates linked out to Doc 14’s own editor). Search across keys/values; filters (namespace, language, modified, missing); missing-translation telemetry (Doc 01 §14) surfaces the actually-hit gaps first. | done | TextManager, TextOverrides, OperatorTexts, TextHits | TextsTest, OwnTextsTest, settings-screens.spec.ts |
| FR-07 | Language administration (languages.manage): enable/disable languages from the Doc 01 reference list; enabling shows the readiness panel (platform strings coverage %, operator-content completeness per module with links); customer-facing enablement is gated per the owning modules’ completeness rules; the default language and fallback chain (Doc 01) are edited here with a plain-language explanation of resolution order. | done | Languages, Readiness; the page explains the order in which a text is looked for | LanguagesTest |
| FR-08 | Information architecture (the Doc 07-era Backoffice grouping realized; each screen renders registered keys with Doc 01 T-04’s control contract — label, description, typed control, validation, provenance “changed by X at Y”, reset-to-default): General (company/timezone/default language — timezone changes show the Doc 12 EC-10 recompute warning), Business Hours & Holidays (Doc 12’s editor embedded), Languages (FR-07), Security (Doc 02’s auth.* keys: password policy, 2FA enforcement, session timeouts, IP allowlists, lockout tuning — platform minimums shown as locked floors), Files & Media (media.max_mb, retention keys with the Doc 04/01 legal-hold notes), Tickets & SLA (auto-close, reopen windows, implicit-claim — cross-links into Doc 12’s SLA policies), Routing (Doc 11’s routing.* keys: capacities, starvation cap [shown with its always-on explanation], rescue timing), AI (links into Doc 09’s config screens; the quota keys render here), SMS (quiet hours, quotas — templates/gateways link to Doc 14), Notifications (FR-09), Quotas & Usage (Doc 01 NFR-06 quotas with usage bars and the 80% alert thresholds), Feature Flags (FR-11), Branding (the theme editor), Config Export/Import (FR-13). | done | SettingsCatalog, SettingsPage, Group.vue, SignInPlaces (addresses for each role). A group "Channels" is added for keys that fit none of the fourteen | SettingsScreenTest, GroupPagesTest, SignInPlacesTest, settings-screens.spec.ts |
| FR-09 | Notification preferences: category matrix — categories registered by modules (assignment, mention, follower events, escalation-to-me, SLA warnings, window-closing, bulk-completed [Doc 06/07], broadcast notes [Doc 11], schedule deliveries [Doc 15], channel-health + gateway alerts + AI anomalies [admin categories]) × channels (in-app, email, SMS-to-staff where the staff user has a phone + opted in) — with three layers: platform defaults → role defaults (admin-managed) → per-user preferences (profile screen); per-user quick-mute (Doc 07 FR-26’s bell control writes here); admin categories can be role-mandated (a supervisor cannot mute SLA breaches — mandated rows render locked with the reason). | done | registries/notification-families.php, Choices, NotificationGate, RoleDefaults; each event is one text message, also within ten minutes | NotificationsTest, NoticeResolutionTest, settings-pages.spec.ts |
| FR-10 | Every settings write flows Doc 01 T-04 (cache invalidation ≤ 2 s, audit with old/new); high-risk keys (Doc 03’s high-risk class: security policy, branding publish, flags, quotas) get the confirm-with-consequences dialog pattern; settings search (⌘K within Backoffice) finds any key by label/description/key-name. | done | SettingsWriter, Consequences, AskDialog; search with Ctrl or ⌘ K | SettingsScreenTest, FourEyesTest, settings-screens.spec.ts |
| FR-11 | The flag screen renders Doc 01 FR-11’s registry: module cards (Telegram, Live Chat, SMS, AI Chatbot, AI Copilot, Knowledge Base, Reports, Surveys, File Uploads, Voice Messages, Translation, SLA, Automation, + every registered sub-flag) with state, dependency graph edges (“AI Copilot requires AI Chatbot infrastructure”), and per-flag blast-radius data (live usage counts from Doc 15’s realtime tier: “Telegram: 3 bots, ~1,200 conversations/day”). | partly | SwitchBoard, ModuleUsage: thirteen cards, parts, edges, live numbers counted from the tables. The Reports card shows no number until document 15 is joined | ModuleSwitchesTest, settings-screens.spec.ts |
| FR-12 | Toggle semantics (normative per-module off-behavior, each owning doc’s contract referenced): OFF removes navigation + UI surfaces, returns feature_disabled (Doc 01 error format) on APIs, pauses the module’s queue consumers gracefully (in-flight jobs complete; new work parks per the owning doc’s degradation contract — e.g., Telegram OFF = webhooks ACK-and-park per Doc 05 suspension semantics, SMS OFF = guards skip with feature_disabled reason per Doc 14); dependencies enforce order (disabling a dependency prompts the dependents list; enabling a dependent auto-prompts the dependency); toggles are instant, evented (features.toggled high-visibility audit), and reversible with state preserved (nothing is deleted by a flag — BR-04). | done | ModuleGate, HoldWhileModuleIsOff, ModuleSwitches (two people at once: the second looks again), ModuleOffAnswer | ModuleOffSurfacesTest, ModuleSwitchesTest, ParkedWorkTest, HoldAndOffTest |
| FR-13 | Config export/import: export = a signed JSON bundle of {settings values, theme version, flags, translations overrides, business calendars} (excludes: secrets, credentials, per-user preferences); import to another tenant/environment renders a full diff-preview (adds/changes per key with validation results) → selective apply → audited as individual changes; the staging-rehearsal path (Doc 11 R-05, Doc 12 SS-01 family) and the platform’s tenant-templating tool for onboarding. | done | app/Domain/Settings/Transfer, also `php artisan configuration:file` | TransferTest, settings-pages.spec.ts |

## Speed and scale (§5)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| NFR-01 | Theme publish propagation ≤ 60 s cluster-wide (FR-03); preview rendering ≤ 2 s per surface thumbnail. | partly | All checks with every email: 0.11 s. The 60 s: by design (a version in the cache, a question every 45 s), not measured on several servers | SettingsBudgetsTest, settings-branding.spec.ts |
| NFR-02 | Settings screens load ≤ 500 ms p95 (registry-driven rendering from cache); writes apply per Doc 01 NFR-03. | done | Slowest page 0.22 s (p99, test machine); document 19 measures under load | SettingsBudgetsTest |
| NFR-03 | Flag toggle end-to-end (click → UI/API/consumers reflect) ≤ 10 s (Doc 01/03 propagation budgets). | done | A switch is read from a copy at most 2 s old; the copy is dropped when it is moved, and no answer from before the move can come back (ChangeMark). Several live servers are not measured yet | SettingsBudgetsTest, ModuleSwitchesTest, ChangeMarkTest |
| NFR-04 | Translation manager searches 10k keys ≤ 100 ms; override application is next-render (no deploy, no cache-flush wait beyond Doc 01’s 2 s). | done | 15 ms (p99) over all texts of today, 6,724; 10,000 is document 19's data size. A change is shown from the next view on, also when a page was opened in the same moment | SettingsBudgetsTest, TextsTest, ChangeMarkTest |
| NFR-05 | The FR-05 hostile-theme sweep runs in CI ≤ 10 min across the surface inventory (visual regression harness shared with the docs’ §8 state suites). | done | 1.3 minutes for 60 pages in two widths, and two more for the chat | theme-sweep.spec.ts, widget-sweep.spec.ts |
| NFR-06 | Config export ≤ 10 s; import diff-preview ≤ 5 s for full bundles. | done | A file with 2,000 own texts is written in under 10 s and compared in under 5 s | TransferTest |

## User stories (§6)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| US-01 | As an operator admin, I rebrand for a sponsorship deal — logo, colors, emails, widget, login — preview every surface, publish at midnight, and roll back in one click when marketing changes its mind at 00:15. | done | The whole way, in one test: draft, checks, publish, go back | settings-branding.spec.ts, DraftAndPublishTest |
| US-02 | As an operator admin, I reword the bot’s Amharic greeting and the ticket-resolved email without asking anyone technical, and both show a “modified” badge with reset available. | partly | The greeting of the bot, of the chat and the survey: done by a person without help, with the mark and the way back. The words of the email "ticket resolved" can be changed too, but that email is not sent to anybody yet: a customer has no email address in this system (documents 04 and 08) | TextsTest, OwnTextsTest, settings-screens.spec.ts |
| US-03 | As a platform owner onboarding tenant #12, I import the standard config bundle, review the diff, apply, and hand over a branded, configured instance the same afternoon. | done | Import with its list; the look goes into the draft and is published by a person | TransferTest |
| US-04 | As a supervisor, my notification preferences let me mute bulk-completed pings but the platform honestly tells me SLA breaches are mandated for my role. | done | A mandated row is locked and says who and why | NotificationsTest, settings-pages.spec.ts |
| US-05 | As an operator admin during an incident, I flip Voice Messages off, see exactly what that touches first, and nothing breaks — it’s just gone until I bring it back. | done | The confirmation lists what the switch touches; on again restores it | ModuleSwitchesTest, settings-screens.spec.ts |
| US-06 | As a compliance reviewer, every branding publish, flag flip, and security-setting change has an actor, a timestamp, and old/new values in one audit trail. | done | One audit log with old and new values for look, switches and settings | DraftAndPublishTest, ModuleSwitchesTest, SettingsScreenTest, ci/audit-coverage.php |
| US-07 | As a translator, the missing-strings view shows me the 14 Amharic gaps players actually hit last week, not an alphabetical wall of 10,000 keys. | done | The page opens on what is missing, most often met first | TextsTest |

## Business rules (§7)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| BR-01 | Nothing hardcoded is a build gate, not a guideline (FR-05): the lint + hostile-theme sweep make regressions unshippable — the master requirement’s strongest claim gets the strongest enforcement. | done | Blocking gate and sweep | ci/string-lint.php, theme-sweep.spec.ts |
| BR-02 | Accessibility outranks brand preference: the contrast validator blocks publish; the platform offers nearest-passing suggestions but never a “publish anyway” override (the one validator without an escape hatch — a deliberate stance, documented to operators). | done | No field, right or address leads past the check | DraftAndPublishTest, tests/Unit/Theme/ContrastValidatorTest |
| BR-03 | Preview before publish, always: no theme, template, or customer-facing string change reaches customers without a rendered preview having been available (the pipeline enforces the draft stage; publishes record that preview existed). | done | A look goes live only from a draft; the record of the publish names the draft that was looked at. A text shows how it will read before it is saved | DraftAndPublishTest, settings-screens.spec.ts |
| BR-04 | Flags hide, never destroy: toggling off preserves all data and configuration; re-enabling restores the module as it was (parked work drains per each module’s contract). | done | Nothing is deleted; parked work is handed out in order | ModuleSwitchesTest, ParkedWorkTest, SettingsBudgetsTest |
| BR-05 | Platform minimums are floors (Doc 02 BR-05 family): security settings render their locked floors visibly; white-label extends to identity, never to weakening the platform’s safety or the AI disclosure (Doc 09 BR-05 cross-referenced on the branding screen where the assistant identity is edited). | done | Floors of the platform are shown with a lock and hold on the server; the AI notice cannot be removed by a look or a text | SettingsScreenTest, TextsTest |
| BR-06 | Mandated notifications are honest (FR-09): a locked row says who mandated it and why — silent force-delivery and silent suppression are both prohibited. | done | NoticePage says by whom and why | NotificationsTest |
| BR-07 | Config import never merges silently: every applied key is an individual, previewed, audited change (FR-13) — bulk convenience without bulk opacity. | done | Each row ticked, each row its own change and entry | TransferTest |

## How the screens behave (§8)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| UX-01 | Branding editor: left nav by surface group (Identity, Colors & Fonts, Login, Emails, Links & Legal, Senders, Inventory); center = per-group forms; right = live preview pane switching per group (login mock, email mock, app-chrome mock); the Inventory page = FR-02’s thumbnail wall with per-surface open-preview; publish dialog = validator results (contrast matrix with pass/fail pairs and suggestions, asset checks, completeness warnings) + blast summary (“applies to staff app, 4 email templates, 2 widgets”) + typed confirm; version history with visual diffs (before/after thumbnails). | done | Branding.vue and its eight tabs (the history is the eighth), PreviewPane, PublishDialog | settings-branding.spec.ts |
| UX-02 | Preview mode: a full-app draft preview toggle (banner per FR-03) for the editing admin only; email previews send-to-self. | done | PageLook, preview banner; a test email goes to the person who asked | LookOfPagesTest, SendersAndEmailsTest, settings-branding.spec.ts |
| UX-03 | Translation manager: table (key, namespace chip, shipped value, override editor inline, modified badge, last-hit column from telemetry), filters per FR-06, bulk export/import CSV for external translators (round-trip safe, audited); the missing-first smart view (US-07). | done | Texts.vue, TextImport.vue | TextsTest, settings-screens.spec.ts |
| UX-04 | Settings screens: per FR-08 IA with a persistent left nav + settings search; each key row per the Doc 01 §8 contract; locked floors render with a lock + “platform minimum” caption; cross-links (“Edit SLA policies →”) styled distinctly from settings rows; the timezone-change and similar consequence warnings inline before save. | done | SettingsShell, SettingRow; a page that takes longer than a quarter of a second shows its frame first | SettingsScreenTest, GroupPagesTest, settings-screens.spec.ts |
| UX-05 | Notification matrix: categories × channels grid with three-layer indicators (platform default ○, role default ◉, your override ●, mandated 🔒 with tooltip); per-user screen shows effective results with “why” hovers; the role-defaults admin view edits the middle layer with affected-user counts. | done | Notifications.vue, NotificationRoles.vue | NotificationsTest, settings-pages.spec.ts |
| UX-06 | Flags screen: module cards per FR-11 with state switches, dependency edges drawn as connecting lines on hover, blast-radius stats, last-toggled provenance; the confirm dialog per FR-12 with the dependents/dependency prompts; an “all stop buttons” link to the incident page (Doc 12 R-04’s one-page rule — AI kill switches + rules-pause + flags in one place). | done | Flags.vue, Stops.vue; both look again every 15 s, so what a colleague switched is seen | ModuleSwitchesTest, StopControlsTest, settings-screens.spec.ts |
| UX-07 | Export/import: export button with content summary; import = upload → diff table (grouped by area, per-row apply checkboxes, validation badges) → apply progress → results with per-row audit links. | partly | Everything but the last words: a row of the result says what happened and when, but the page of the audit log that a link could open belongs to document 17 | TransferTest, settings-pages.spec.ts |
| UX-08 | Empty/loading/error: fresh tenant shows the provisioning-seeded theme with a “make it yours” checklist; validator failures list every failing pair with jump-to-fix; import validation failures annotate rows, partial apply allowed for the valid subset (explicit, per BR-07). | done | StartList; every failure with its way to the field; rows with their refusal | DraftAndPublishTest, TransferTest, GroupPagesTest |

## How the screens look (§9)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| UI-01 | The theme editor edits tokens but renders in the *platform* design system (the editor itself is not themed by the draft — separation prevents “broke the editor with the theme” states; only previews render the draft). | done | The editor page is never drawn in the look of the company | LookOfPagesTest |
| UI-02 | Contrast matrix: pair grid with computed ratios, pass/fail glyphs + values, suggestion chips applying on click. | done | ColorsTab: ratio as text, a sign, and a suggestion to press | settings-branding.spec.ts |
| UI-03 | Modified/override badges consistent across translation + settings (one visual language for “differs from shipped/default”). | done | One chip, in settings.css, used by the texts, the settings and the switches | settings-screens.spec.ts |
| UI-04 | Dependency edges on the flags screen: drawn lines with direction arrows, color-coded (requires vs required-by), text list equivalent below (accessibility). | done | DependencyLines: drawn while the mouse or the keyboard is on a card, two colors, arrows; the same edges as sentences under the board | settings-screens.spec.ts |
| UI-05 | Locked floors and mandated rows share the lock treatment (one meaning: “the platform or your admin holds this”). | done | The same lock for a floor, a mandate and a switch the platform holds | SettingsScreenTest, settings-pages.spec.ts |
| UI-06 | Responsive: settings/translations phone-readable, edit tablet+; branding editor desktop (previews need room; fat-finger policy family); flags screen tablet+ with the confirm dialogs full-screen mobile-capable for incident use (deliberate exception — you flip kill switches from a phone at 2 AM). | done | Read on a phone, edit from a tablet on; the stop page works fully on a phone | settings-screens.spec.ts, settings-branding.spec.ts |
| UI-07 | Dark/light; reduced-motion; the preview banner is high-contrast in both themes. | done | Dark and light, no motion that matters | settings-screens.spec.ts (both themes), settings-branding.spec.ts |

## Technical requirements (§10)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| T-01 | Theme storage: versioned rows (tenant, version, payload jsonb, published_at, published_by) + assets via Doc 04 pipeline (brand assets bucket, long-cache immutable URLs per version); runtime resolution = Redis-cached published payload → CSS custom properties injected at app shell + config endpoints for widget (Doc 13 T-01’s shim reads it) and email renderer. | done | theme_versions, brand_assets; ThemeStore, ThemeTokens; the chat shim reads WidgetLook | LookOfPagesTest, OutsideTheAppTest, PicturesTest |
| T-02 | Email templates: MJML-based platform templates with theme-token + content-slot injection; per-language content slots from the translation manager; the render-test validator (FR-04) compiles + screenshots in CI and at publish. | partly | Plain templates instead of MJML (ADR 0062): same slots, same checks at publish. No pictures from real mail programs are compared in CI | SendersAndEmailsTest |
| T-03 | Translation storage: shipped catalogs in code (per Doc 01 FR-09); overrides table (tenant, key, language, value, updated_by) merged at the i18n layer’s resolution with the telemetry counter on misses/hits (sampled); CSV round-trip with key-stability validation (unknown keys rejected with row annotations). | done | translation_overrides merged in TelemetricTranslator; table file out and in | TextsTest |
| T-04 | Settings screens are registry-rendered (Doc 01 T-04’s settings_registry drives grouping/controls via per-key UI metadata added to the registry schema: group, order, control hints, consequence-warning refs) — new keys from any module appear without Backoffice code changes (the IA is data). | done | registries/settings.php `ui`, SettingsCatalog | SettingsScreenTest (a key made up by the test appears by itself) |
| T-05 | Notification preferences: notification_categories registry (module-registered like flags/settings), role_notification_defaults, user_notification_prefs; the resolution function (platform → role → user, mandate override) is the single delivery gate Docs 06/07/11/12/15 call before any notification dispatch; channels: in-app (Reverb + bell store), email (T-02 templates), staff-SMS (Doc 14’s security_notification-class plumbing, opt-in). | done | NotificationGate is the only writer of the bell, and of staff email and SMS. The notice about a new device goes straight out on purpose: nobody can switch it off (document 02, T-03) | tests/Unit/OneGateForNoticesTest, NotificationsTest, NoticeResolutionTest |
| T-06 | Flags: Pennant tenant scope with the registry’s dependency metadata; toggle handler orchestrates the FR-12 semantics (nav/API middleware checks read Pennant; consumer pause/resume via Horizon supervisor signals per module’s registered hooks); the blast-radius stats query Doc 15’s realtime tier. | partly | Pennant with a store per company (TenantFlagDriver). Work is parked in a table, not by pausing Horizon, which would stop every company (ADR 0061). Numbers come from the tables until document 15 is joined | ModuleSwitchesTest, ParkedWorkTest |
| T-07 | Export/import: signed bundles (platform key), schema-versioned; import executes as individual Doc 01 T-04 writes + theme/translation/flag ops in a saga with per-row results (BR-07); secrets structurally absent from the export schema (not filtered — never serializable). | done | ConfigFile, ImportRun; a secret has no row type (ADR 0063) | TransferTest |
| T-08 | The hostile-theme CI sweep (FR-05): a fixture theme + pseudo-locale (accented-long-strings + RTL sample) rendered across the surface-inventory routes with visual assertions (no clipped/unthemed/overflowing elements) — shared harness with the modules’ state suites. | done | TestLanguage, hostile.ts, surfaces.json | theme-sweep.spec.ts, widget-sweep.spec.ts, SurfaceInventoryTest |
| T-09 | Contract tests: validator matrices (contrast incl. suggestion correctness, assets, URLs, email renders); propagation timing (NFR-01/03); flag off-behavior per module (each owning doc’s degradation contract exercised with the flag as the trigger); notification resolution truth table (three layers × mandates × quick-mute); import diff/apply/partial fixtures; export secret-absence proof. | done | The suites named in this list | tests/Feature/Settings, Branding, Notifications |

## Security (§11)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| SEC-01 | Branding publish, flag toggles, security-setting changes, mandate changes, and imports are high-visibility audit events (Doc 03/17 classes); the four-eyes option (Doc 03 T-06) applies where enabled. | done | PendingChanges for settings, look, mandates, sign-in places and imports; a request that is no longer true is not made. The pixels of a logo are taken once.  Switches and stops do not wait, on purpose (ADR 0060) | FourEyesTest, DraftAndPublishTest, NotificationsTest, TransferTest |
| SEC-02 | Footer/legal link URLs validated (https, domain-visible in the editor); email templates restricted to the safe HTML subset (no scripts/forms; link targets rendered visibly in preview) — brand surfaces cannot become phishing surfaces. | done | LinkRule, EmailSafety | SendersAndEmailsTest |
| SEC-03 | Sender-identity changes surface Doc 18’s domain-verification status inline; an unverified sender cannot be published for customer-facing purposes (deliverability + spoofing posture). | done | SenderDomains looks the records up itself, one of them made for this company only; a domain belongs to one company; there is no way to call an address good | SendersAndEmailsTest |
| SEC-04 | Export bundles contain no secrets by schema (T-07) and are signed; import verifies signature + platform version compatibility; cross-tenant import is a platform-owner operation (Doc 01 console) — tenant admins import only into their own tenant. | done | ConfigFile; another company's import does not exist here | TransferTest |
| SEC-05 | Translation overrides render through the same inert-output escaping as shipped strings (an override cannot inject markup beyond the safe subset where a key is HTML-slotted — per-key content-type enforced). | done | TextRules | TextsTest |
| SEC-06 | The theme editor’s asset uploads ride Doc 04’s scanning; SVG logos sanitized (script/foreignObject stripped) at ingest. | done | SvgCleaner, MediaScanner; nothing is stored while the scanner is away | PicturesTest |

## Performance budgets (§12)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| PERF-01 | Budgets NFR-01–06 under L2; theme CSS-var payload ≤ 4 KB; the published-theme cache read is on the app-shell hot path (≤ 0.5 ms, Doc 01 settings budget family). | done | CSS under 4 KB; live look 0.02 ms (p99) | SettingsBudgetsTest |
| PERF-02 | Notification resolution ≤ 1 ms per dispatch (cached three-layer merge per user, invalidated on pref/role changes). | partly | 0.6 ms in the middle, 1.1 ms at p99 on the test machine: one read of the truth instead of a kept copy, so a mute counts at once. Document 19 decides on real hardware | SettingsBudgetsTest |
| PERF-03 | Flags middleware check ≤ 0.2 ms (Pennant + local cache). | done | 0.05 ms (p99) | SettingsBudgetsTest |
| PERF-04 | Translation resolution adds ≤ 0.1 ms per string over shipped-catalog lookup (merged map per tenant+language, cache-invalidated on override writes). | done | No measurable difference with 2,000 own texts | SettingsBudgetsTest |
| PERF-05 | The visual sweep (T-08) parallelized within the NFR-05 CI budget. | done | See NFR-05 | theme-sweep.spec.ts |

## Accessibility (§13)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| A11Y-01 | The branding editor is itself WCAG 2.2 AA (platform chrome, per T-01’s separation); the contrast validator is the *product’s* accessibility enforcement for operator choices (BR-02) with its matrix fully screen-reader readable (ratios as text); dependency edges have the text-list equivalent (§9); the notification matrix grid exposes proper row/column headers with the three-layer state as text (“Role default: on; your setting: muted; effective: muted”); locked/mandated rows announce their reason; settings search results announced; import diff tables navigable with per-row apply controls labeled; preview-mode banner announced on entry/exit. | done | Headers of the grids, states as text, reasons of locks, live regions | settings-screens.spec.ts, settings-pages.spec.ts, settings-branding.spec.ts (axe on every settings group and every part of the branding, both themes) |

## Languages (§14)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| L10N-01 | This module hosts the localization tooling and is itself fully localized (settings.*, branding.*, flags.* namespaces, en + am); the translation manager’s own UI never mixes with the strings it edits (meta-level separation in the key namespace); per-language theme content (login copy, email slots, footer links) follows the completeness-gate family; the pseudo-locale (T-08) is a permanent test language invisible to tenants; RTL readiness asserted by the sweep; exported CSVs are UTF-8 with BOM handling for translator-tool compatibility (round-trip tested). | partly | English and Amharic complete; files with the mark spreadsheets need. A native reader has not read the new Amharic texts yet | LocalizationParityTest, TextsTest, theme-sweep.spec.ts |

## Edge cases (§15)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| EC-01 | Theme published while an agent mid-session → CSS vars swap live (no reload); in-flight modals keep functioning (tokens only change values); the visual sweep includes a mid-interaction snapshot. | done | look.ts swaps the values; what is being written stays | settings-branding.spec.ts |
| EC-02 | Rollback to a version referencing a since-deleted asset → publish gate re-validates assets; missing assets block with a re-upload prompt (versions pin asset URLs, but deletion via retention is possible — Doc 10 EC-05 family). | done | ThemeChecks looks for every picture again | DraftAndPublishTest |
| EC-03 | A translation override for a key later removed by a platform release → orphaned overrides listed in a maintenance view (never rendered, never silently deleted; operator cleans with one click). | done | TextOverrides::orphans | TextsTest |
| EC-04 | Role default changed while a user holds an explicit override → user override wins (the three-layer contract); the role-admin view’s affected-count excludes overriders with a note. | done | RoleDefaults counts who is reached and who chose for themselves | NotificationsTest |
| EC-05 | A mandated category the user’s channel can’t deliver (SMS-mandated, user has no phone) → delivery falls back in-channel-priority order (in-app always exists); the mandate means “cannot mute,” not “must SMS” — documented on the lock tooltip. | done | Resolution::NEXT | NoticeResolutionTest, NotificationsTest |
| EC-06 | Flag off while its module’s queue holds 10k jobs → consumers pause post-in-flight; parked work per module contract; the flag card shows the parked count live; re-enable drains (BR-04 proven at scale in the drill). | done | ParkedWork, ReleaseParkedWork; the drill runs with 10,000 pieces. A message and its deletion meet whichever comes first (EarlyDeletions), tried in the order of the real queue | ParkedWorkTest, SettingsBudgetsTest |
| EC-07 | Two admins editing the theme draft → single-draft model with the Doc 10 FR-05 lock pattern (soft lock + takeover, audited). | done | DraftDesk: one writer, take over, on record | DraftAndPublishTest |
| EC-08 | Import bundle from a newer platform version → compatibility check rejects with the version delta named; partial-schema imports are never attempted. | done | ConfigFile names both versions | TransferTest |
| EC-09 | Contrast-passing colors that fail on a surface with an image background (login) → the login preview computes contrast against the uploaded background’s sampled regions; failures block with the overlay-scrim suggestion (the one surface needing image-aware validation). | done | ImageContrast measures where the words stand and offers the lightest cover | PicturesTest |
| EC-10 | A tenant disables its last customer-facing channel flag (Telegram + Live Chat both off) → allowed (SMS-notification-only operation is conceivable) but the confirm states the consequence plainly (“customers will have no way to contact support through the platform”). | done | The words CLOSE ALL have to be typed | ModuleSwitchesTest |
| EC-11 | Sender domain verification lapses (DNS change, Doc 18 detects) → affected sender identities flip to warning state; customer-facing sends fall back to the platform default sender with an alert (deliverability continuity over brand purity, stated in the warning). | done | Emails::sender, notify.workspace.sender | SendersAndEmailsTest, NotificationsTest |
| EC-12 | Quick-mute (Doc 07) set “today” spanning midnight in the user’s local vs tenant timezone → mute windows compute in the user’s profile timezone (personal preference = personal clock; documented). | done | Choices::mute | NotificationsTest |

## Failure cases (§16)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| FS-01 | Theme cache loss → app shell falls back to the platform-default theme (branded-but-generic, never broken) while the cache rebuilds from DB; a banner notes degraded branding to admins only. | done | HeldCopy: the last good look stays, which is better than the general one; without any the platform's look | LookOfPagesTest |
| FS-02 | Email template render failure post-publish (client-quirk discovered) → per-template rollback (versioned independently within the theme’s email group); the send pipeline falls back to the plain-text alternative part (always generated) — deliveries continue, notification to admins. | done | EmailPins for one email alone; plain words go out, and who can repair it is told once a day | SendersAndEmailsTest |
| FS-03 | Pennant/flag store unavailable → flags resolve from the last local cache (fail-static: no spontaneous module flips during the outage); toggling disabled with an honest error until recovery. | done | HeldCopy, FlagStoreUnavailable; the stop page opens too | ModuleSwitchesTest |
| FS-04 | Import saga failure mid-apply → per-row results show applied/failed/not-attempted; no rollback of applied rows (each was individually valid — BR-07’s model); the results screen is the recovery worklist. | done | ImportRun, TransferResult | TransferTest |
| FS-05 | Notification gate failure → fail-open to in-app only (the always-available channel) with metric + alert; email/SMS deliveries pause rather than misroute (Doc 02 NFR-04’s fail-posture family, direction chosen per channel risk). | done | NotificationGate::plan; AskAgain sends the email and the SMS once the choices can be read again | NotificationsTest |

## Success scenarios (§17)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| SS-01 | The US-01 midnight rebrand: full preview wall reviewed, published in 60 s, rolled back in 60 s, both audited — marketing crisis contained to fifteen minutes and two audit rows. | done | See US-01 | settings-branding.spec.ts, DraftAndPublishTest |
| SS-02 | The FR-05 gate catches a real regression: a PR adds a hardcoded “Submit” — CI fails with the exact file/line; the string ships as a key instead; the guarantee stays true without anyone being the hero. | done | The gate names the file and the line | tests/Unit/StringLintGateTest |
| SS-03 | Tenant #12 onboarding (US-03): import → diff → apply → branded instance in an afternoon, every applied key individually audited — the platform’s own operations run on the product’s guarantees. | done | See US-03 | TransferTest |
| SS-04 | The incident page (one screen: AI kill switches, rules-pause, module flags) is used in anger during a bad deploy at a gateway partner; Voice + SMS flipped off, incident contained, both restored next day with parked work drained (EC-06 in production) — the “all stop buttons” design pays for itself. | done | Built and tried in tests; a real incident has not happened yet | StopControlsTest, HoldAndOffTest, settings-screens.spec.ts |

## Acceptance criteria (§18)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| AC-01 | The nothing-hardcoded pair: string-lint catches seeded literals (SS-02 fixture) AND the hostile-theme/pseudo-locale sweep passes across the full surface inventory (FR-05/T-08). | done |  | as in registries/traceability.yaml |
| AC-02 | Theme lifecycle: draft/preview isolation (only the editor sees it), publish validation matrix (contrast incl. EC-09’s image-aware login case, assets, URLs, email renders), ≤ 60 s propagation, rollback-as-publish, version history with visual diffs. | partly | Everything but the 60 s over several live servers | as in registries/traceability.yaml |
| AC-03 | Contrast validator: known-failing palettes blocked with correct nearest-passing suggestions; no override path exists (BR-02 asserted). | done |  | as in registries/traceability.yaml |
| AC-04 | Translation manager: override/reset round-trip, modified badges, missing-first telemetry view, CSV round-trip incl. rejection annotations, orphaned-override maintenance (EC-03), escaping per SEC-05. | done |  | as in registries/traceability.yaml |
| AC-05 | Settings rendering: a test module registering new keys appears in the Backoffice without UI code changes (T-04 proven); locked floors, consequence warnings, provenance lines, and audit completeness per key class. | done |  | as in registries/traceability.yaml |
| AC-06 | Notification resolution truth table: three layers × mandates × quick-mute × channel-fallback (EC-05) exact; the single-gate rule (every module’s dispatch calls T-05) swept by integration fixtures. | done |  | as in registries/traceability.yaml |
| AC-07 | Flags: per-module off-behavior contracts exercised (each owning doc’s degradation fixtures triggered via the flag), dependency prompts, blast-radius accuracy vs Doc 15 realtime, parked-work drain drill (EC-06), fail-static outage behavior (FS-03). | partly | Everything but the comparison with the live numbers of document 15, which are not joined yet. The drill with 10,000 waiting pieces is run | as in registries/traceability.yaml |
| AC-08 | Export/import: secret-absence by schema (attempted injection fixture fails at serialization), signature + version checks (EC-08), diff accuracy, partial-apply results, per-row audits (BR-07). | done |  | as in registries/traceability.yaml |
| AC-09 | Sender identities: verification-status gating (SEC-03), lapse fallback (EC-11) with continuity + alert. | done | With DNS answers given by the test, for two companies; a real domain is part of the launch check | as in registries/traceability.yaml |
| AC-10 | The incident page: every stop control (AI switches, rules-pause, flags) present, functional, and reachable ≤ 2 clicks from anywhere in Backoffice (SS-04’s design requirement made testable). | done | The hold covers every message to a customer and the chat by email; emails to the own team still go, and the page says so | as in registries/traceability.yaml |

## Risks (§20)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| R-01 | Theme flexibility vs product coherence (Medium/Medium) → the token set bounds what varies (colors/assets/copy, never layout); the hostile sweep keeps every combination shippable; custom-CSS requests are the named scope wall (declined in v1, revisit only with the sweep extended). | done | Values change, never the layout; no CSS of a company's own | theme-sweep.spec.ts |
| R-02 | Translation-override drift from shipped intent (Medium/Low) → modified badges, reset paths, orphan maintenance, and the shipped value always visible beside the override. | done | Badge, reset, shipped text beside it, orphans | TextsTest, settings-screens.spec.ts |
| R-03 | Flag misuse as a pseudo-permission system (Medium/Medium) → flags are tenant-wide by design; per-role visibility is Doc 03’s job — the flags screen says so where admins will look for it. | done | The switches page says it and points at the roles | settings-screens.spec.ts |
| R-04 | Settings sprawl overwhelming operators (High likelihood, Doc 01 R-03 inherited) → the registry-driven IA with search, grouped screens, and consequence warnings is the containment; the registry sign-off gate is the prevention. | done | Groups, search, warnings | SettingsScreenTest, settings-screens.spec.ts |
| R-05 | Import-driven misconfiguration at scale (Low/High) → diff-preview + per-row validation + individual audits (BR-07) make imports the *safest* bulk path, not the riskiest — provided the preview habit holds (onboarding materials). | done | List first, each row checked | TransferTest |

## Recommendations (§21)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| REC-01 | Build the FR-05 enforcement pair (lint + hostile sweep) before the theme editor itself — the guarantee is worthless if even one release shipped without the gate, and retrofitting the sweep against accumulated violations is the expensive order. | partly | Both are in place before anything of this document goes live, but the sweep was written after the editor, not before; it then found five faults, which are repaired | theme-sweep.spec.ts |
| REC-02 | Ship the incident page (AC-10) in the same milestone as the first kill switch it hosts; scattered stop buttons are how 2 AM incidents get worse. | done | The stop page came with the switches | StopControlsTest |
| REC-03 | Seed every new tenant from a maintained config bundle (FR-13) that the platform team dogfoods on its own staging tenant — onboarding quality then improves as a side effect of normal operations. | partly | The tool is there. Nobody has written the standard file for new companies yet; that is a choice of the owner | TransferTest |
| REC-04 | Keep BR-02’s no-override contrast stance through the first operator complaint about their brand orange; the moment one inaccessible palette ships, the validator becomes advisory forever. | done | See BR-02 | DraftAndPublishTest |
| REC-05 | Treat the notification-category registry with the same governance as metrics and permissions (the three registries are the platform’s constitution) — a module shipping notifications outside T-05’s gate reintroduces exactly the ungovernable noise this design eliminates. *End of Document 16. Next in series: Document 17 — Audit Logging & Compliance.* | done | registries/notifications.php and the families; the gate refuses what is in neither | php artisan registry:check, NotificationsTest |

## Work that other documents and rulings hand to Document 16

Found by reading the other documents, the rulings, the build notes and every mention of Document 16 in the code.

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| H-01 | A place to keep the module switches per company, with the same row protection as all company data. Until now every switch only had its built-in default. *(Doc 01 FR-11, ADR 0005, config/pennant.php, traceability row 'features registry')* | done | tenant_feature_flags with row protection | ModuleSwitchesTest, tests/Isolation |
| H-02 | The settings pages over the settings engine: the engine and its API exist since Doc 01, no page did. *(Doc 01 T-04, §8; registries/settings.php; routes/api.php settings doors)* | done | See FR-08 | SettingsScreenTest |
| H-03 | A page for the message, media and revision retention settings, with the legal-hold note. *(Doc 04 (retention.*), registries/settings.php)* | done | Files & Media group with the note about legal hold | GroupPagesTest |
| H-04 | The waiting-time cap on the settings page, always on, never removable. *(Doc 11 (routing.starvation.minutes), N-12)* | done | Routing group; no switch, and its explanation | GroupPagesTest |
| H-05 | The Telegram reply-window setting rows (window hours, closing notice) carry the shared row contract on their own screen; no fifteenth settings group. *(Doc 05 FR-05, B6-X01 finding 2)* | done | WindowSettings.vue keeps its address and shows the real setting rows, saved through the one door | GroupPagesTest, telegram-screens.spec.ts |
| H-06 | The sign-in screens in the company's own look, light and dark. *(Doc 02 §9, AuthCard.vue, traceability row Doc02 AC-09)* | done | AuthCard, SignInScene | LookOfPagesTest, settings-branding.spec.ts, auth-screens.spec.ts |
| H-07 | The password-reset, invitation and new-device e-mails in the company's own look, one design with one body each, nothing in the reset e-mail that depends on whether an account exists. *(Doc 02 §14, B7-S09, resources/views/mail/auth)* | done | EmailTemplates: one frame, one body each | SendersAndEmailsTest, PasswordMailTest |
| H-08 | Delivering a supervisor's note to a queue's members (Doc 11 only records and announces it). *(Doc 11 FR-15(d), fixtures/routing/contracts/doc16-broadcast-delivery.json)* | done | notify.routing.broadcast | NotificationsTest |
| H-09 | Delivering the notice an automatic rule asks for (automation.notify.requested). *(Doc 12 FR-01, fixtures/automation/doc16-notify-contract.json)* | done | automation.notify.requested | ExternalContractsTest, NotificationsTest |
| H-10 | Consuming the ticket events that name Doc 16: assigned, follower events, reopened, escalated, escalation re-routed, bulk finished. *(EventCatalog, fixtures/tickets/consumers/doc16.json)* | done | Recipients | NotificationsTest |
| H-11 | Consuming the routing events that name Doc 16: rescue flagged, auto-returned, no skill match, repeated pull-in. *(EventCatalog, fixtures/routing/consumers/doc16-events.json)* | done | Recipients | NotificationsTest |
| H-12 | Consuming the reply-time events: warning and missed. *(EventCatalog sla.*, Doc 12 FR-10)* | done | Recipients | NotificationsTest |
| H-13 | Consuming the SMS events: gateway health, cost threshold, broadcast finished. *(EventCatalog sms.*, notify.sms.*)* | done | Recipients | NotificationsTest |
| H-14 | A staff member's own phone number with their consent, so staff SMS has somewhere to go. *(Doc 14 (notify.security.staff_sms, VerificationCodeSender), Doc 16 FR-09)* | done | notification_profiles: number encrypted, consent belongs to the number | NotificationsTest |
| H-15 | The one gate every staff notice passes (platform, role, person, mandates, quick mute). The bell writes rows only through it. *(ListProjector bell arms, Doc 07 FR-26, Doc 16 T-05)* | done | NotificationGate, ListProjector | NotificationsTest, tests/Feature/Inbox |
| H-16 | Quick mute on the bell writes to the notification preferences. *(Doc 07 FR-26, NotificationBell.vue)* | done | One mute, wherever it is pressed | settings-pages.spec.ts, inbox-bell.spec.ts |
| H-17 | The widget transcript by e-mail (widget.transcript.mode = email). *(Doc 13 SEC-06, WidgetTranscriptController)* | done | VisitorTranscript, TranscriptMail.tsx | OutsideTheAppTest, WidgetTranscriptTest, widget-transcript.spec.ts |
| H-18 | The words a company wrote itself (bot greetings, widget welcome, survey labels, responsible-gaming text) listed in the text manager, SMS texts linked out. *(Doc 05 FR-28, Doc 09, Doc 12, Doc 13, Doc 14, Doc 16 FR-06b)* | done | OperatorTexts | TextsTest |
| H-19 | Survey labels a company may reword. *(Doc 12, lang/en/workflow.php (white-label note))* | done | OperatorTexts, kind survey | TextsTest |
| H-20 | More languages than English and Amharic can be switched on from the reference list. *(Doc 02 ApplyUserLocale, Doc 10 TranslateAll)* | done | tenant_languages; Oromo is on the list and off | LanguagesTest |
| H-21 | The shared contrast check with no way past it, used by the theme as by the widget designer. *(A-62, App\Support\Theme\ContrastValidator, N-18)* | done | The same class for both | tests/Unit/Theme/ContrastValidatorTest |
| H-22 | The SMS switch and 'hold all sends' on the stop page. *(A-67, Doc 14 guards, B6-S16)* | done | messaging.hold_all_sends for every channel and the chat by email, sms.hold_all_sends for SMS | StopControlsTest |
| H-23 | The AI stop switches and the rules pause on the same page. *(Doc 09 FR-18, Doc 12 R-04)* | done | StopControls | StopControlsTest |
| H-24 | The Settings rows in the Backoffice menu, and one stop button in the top bar of every Backoffice screen. *(B6-S11 v2, B6-S16, AC-10)* | done | BackofficeNav, StopButton | settings-screens.spec.ts (every Backoffice page of the list) |
| H-25 | Where a staff picture is stored (the inbox shows initials until now). *(R-D10-2)* | done | StaffPictures | StaffPictureTest, settings-pages.spec.ts |
| H-26 | The quality-review rubric text a company may edit. *(Doc 09 FR-17 [D16] half)* | done | ai.qa.rubric | ListsTest, settings-pages.spec.ts |
| H-27 | The article review checklist rows a company may edit. *(Doc 10, Admin/Kb/Editor.vue)* | done | kb.review.checklist | ListsTest, settings-pages.spec.ts |
| H-28 | A company's own web address for the staff app. *(Doc 16 §19, D-ruling)* | not ours | Document 16 §19 names it as later work |  |
| H-29 | Transcripts, print views and exports carry the company's name and mark. *(Doc 04, Doc 16 FR-02)* | done | PaperLook, TranscriptExporter | OutsideTheAppTest |
| H-30 | The stop page as the first tab in an incident, parked counts on the switches. *(Doc 18 FR-22, §8; EC-06)* | partly | Page and counts are there. The run book for an incident that opens with it is document 18's | StopControlsTest, ModuleSwitchesTest |
| H-31 | The configuration file kept with each release. *(Doc 18 FR-25)* | not ours | The command that writes the file exists (`configuration:file`); keeping one with each release belongs to document 18 |  |
| H-32 | A made-up test language that no company can see, for the length and direction sweep. *(Doc 18 FR-01, Doc 19 FR-13, T-08)* | done | See T-08 | SurfaceInventoryTest, theme-sweep.spec.ts |
| H-33 | Scheduled reports handed over for delivery. *(Doc 15 FR (schedule delivery), notify category owned by Doc 15)* | partly | Family and email template are ready; document 15 sends the report | NotificationsTest |

## Settings and switches, drawn screens: Settings Backoffice — shell & the per-key contract (B6-J)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B6-J01 | Settings shell and left nav: All fourteen groups exactly as FR-08 names them: General · Business Hours & Holidays · Languages · Security · Files & Media · Tickets & SLA · Routing · AI · SMS · Notifications · Quotas & Usage · Feature Flags · Branding · Config Export/Import. Branding renders as a cross-link row (J10 treatment) to its Batch 7 screen — present in the IA, not a destination in this batch. *(Doc 16 FR-08, §8 · Owner scope ruling)* | partly | SettingsShell; "Channels" is added as a fifteenth group. Business Hours opens the editor of document 12 on its own page, not inside this frame, because that page is in use as it is | SettingsScreenTest, settings-screens.spec.ts |
| B6-J02 | Settings search: ⌘K within Backoffice finds any key by label, description or key name. *(Doc 16 FR-10, §8)* | done | SettingsShell | SettingsScreenTest, settings-screens.spec.ts |
| B6-J03 | The per-key row contract: Label, description, typed control, validation — the same anatomy on every key in the product. *(Doc 16 FR-08 · Doc 01 T-04)* | done | SettingRow | SettingsScreenTest |
| B6-J04 | Provenance line: “Changed by X at Y” on every key that differs from its default. *(Doc 16 FR-08, §8)* | done | SettingRow | SettingsScreenTest, settings-screens.spec.ts |
| B6-J05 | Reset to default: Per key, always available, with the default value shown beside the current one. *(Doc 16 FR-08)* | done | SettingRow | SettingsScreenTest, settings-screens.spec.ts |
| B6-J06 | Modified badge: One visual language for “differs from shipped/default”, shared with the translation manager. *(Doc 16 §9)* | done | One chip | settings-screens.spec.ts |
| B6-J07 | Locked floors: Platform minimums render with a lock and the caption “platform minimum” — the same lock treatment as mandated notification rows, because it means the same thing. *(Doc 16 §8, §9, BR-05)* | done | SettingRow | SettingsScreenTest |
| B6-J08 | Consequence warnings inline: Shown before save, not after — the timezone change and its recompute warning is the worked example. *(Doc 16 FR-08, §8)* | done | Consequences | SettingsScreenTest, settings-screens.spec.ts |
| B6-J09 | High-risk confirm dialog: Security policy, branding publish, flags and quotas get the confirm-with-consequences pattern. *(Doc 16 FR-10 · Doc 03 §4.1)* | done | AskDialog | SettingsScreenTest |
| B6-J10 | Cross-link rows: “Edit SLA policies →” styled distinctly from a settings row so it never reads as a value. *(Doc 16 §8)* | done | Group.vue | GroupPagesTest |
| B6-J11 | General group: Company, timezone, default language. *(Doc 16 FR-08)* | done | General | SettingsScreenTest, settings-screens.spec.ts |
| B6-J12 | Security group: The auth.* keys — password policy, 2FA enforcement, session timeouts, IP allowlists, lockout tuning — with their locked floors visible. *(Doc 16 FR-08 · Doc 02)* | done | Security, with the addresses of each role | SettingsScreenTest, SignInPlacesTest, settings-screens.spec.ts |
| B6-J13 | Files & Media group: media.max_mb and the retention keys carrying their legal-hold notes. *(Doc 16 FR-08)* | done | Files & Media | GroupPagesTest |
| B6-J14 | Tickets & SLA, Routing, AI, SMS groups: Each rendering its own registered keys — including the starvation cap with its always-on explanation — and cross-linking out to the editors other documents own. *(Doc 16 FR-08)* | done | One page each | GroupPagesTest |
| B6-J15 | Quotas & Usage: Usage bars against quota with the 80% alert threshold marked. *(Doc 16 FR-08 · Doc 01 NFR-06)* | done | QuotaBars | GroupPagesTest |
| B6-J16 | Registry-rendered proof: A newly registered key appears in its group with no Backoffice design work — shown as a state in the delivery, because it is the claim the whole IA rests on. *(Doc 16 T-04, AC-05)* | done | SettingsCatalog | SettingsScreenTest |
| B6-J17 | Fresh-tenant state: Seeded theme plus the “make it yours” checklist as the empty state. *(Doc 16 §8)* | done | StartList | GroupPagesTest |
| B6-J18 | Validation and error states: Per-key validation failures announced, not just tinted; a save failure names the key. *(Doc 16 §8, §13)* | done | Group.vue | SettingsScreenTest, settings-screens.spec.ts |
| B6-J19 | 375 is read-only — ruled: Doc 16 §9 holds: phone-readable, editable at tablet and above. Every key, its value, its provenance and its locked floors read correctly at 375; the controls are inert behind the notice. *(Doc 16 §9 · Doc 03 §9 · Owner ruling)* | done | `useWide` | settings-screens.spec.ts |

## Settings and switches, drawn screens: Notification preferences (B6-K)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B6-K01 | Category × channel matrix: Categories as the documents register them — assignment, mention, follower events, escalation-to-me, SLA warnings, window-closing, bulk-completed, broadcast notes, schedule deliveries, channel health, gateway alerts, AI anomalies — against in-app, email and staff-SMS. *(Doc 16 FR-09)* | done | NoticePage | NotificationsTest, settings-pages.spec.ts |
| B6-K02 | Staff-SMS gating: The SMS column is only offered where the staff user has a phone and has opted in; otherwise it says why it is unavailable. *(Doc 16 FR-09)* | done | Choices::smsProblem | NotificationsTest |
| B6-K03 | Three-layer indicators: Platform default, role default, your override, mandated — each with its glyph and its text equivalent, never a colour or a symbol alone. *(Doc 16 §8, §9, §13)* | done | Notifications.vue | settings-pages.spec.ts |
| B6-K04 | Effective result with a why: The per-user screen shows what will actually happen and explains it: “Role default: on; your setting: muted; effective: muted”. *(Doc 16 §8, §13)* | done | Notifications.vue | settings-pages.spec.ts |
| B6-K05 | Role-defaults admin view: Edits the middle layer, with affected-user counts before saving. *(Doc 16 FR-09, §8)* | done | NotificationRoles.vue | NotificationsTest, settings-pages.spec.ts |
| B6-K06 | Mandated rows: Locked, naming who mandated it and why — a supervisor cannot mute SLA breaches, and the screen says so rather than silently ignoring the toggle. *(Doc 16 FR-09, BR-06)* | done | NotificationRoles.vue | NotificationsTest, settings-pages.spec.ts |
| B6-K07 | Override beats role default: When a role default changes under an explicit user override, the override wins, and the admin's affected-count excludes those users with a note saying so. *(Doc 16 EC-04)* | done | RoleDefaults | NotificationsTest |
| B6-K08 | Mandated but undeliverable: SMS-mandated with no phone falls back in channel-priority order; the lock tooltip states that a mandate means “cannot mute”, not “must SMS”. *(Doc 16 EC-05)* | done | Resolution | NoticeResolutionTest, NotificationsTest |
| B6-K09 | Quick-mute lands here: The inbox bell's quick-mute writes to this model, and the window is computed in the user's own profile timezone. *(Doc 16 FR-09, EC-12 · Doc 07 FR-26)* | done | Choices::mute | NotificationsTest, settings-pages.spec.ts |
| B6-K10 | Grid accessibility: Real row and column headers, the three-layer state exposed as text, lock reasons announced. *(Doc 16 §13)* | done | Notifications.vue | settings-pages.spec.ts |
| B6-K11 | Loading, empty, error: Matrix skeleton; a category set with nothing registered yet; a save failure that names the row. *(Doc 16 §8)* | done | Notifications.vue | settings-pages.spec.ts |

## Settings and switches, drawn screens: Feature flags (B6-L)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B6-L01 | Module cards: Telegram, Live Chat, SMS, AI Chatbot, AI Copilot, Knowledge Base, Reports, Surveys, File Uploads, Voice Messages, Translation, SLA, Automation, plus registered sub-flags — each with state, switch and last-toggled provenance. *(Doc 16 FR-11, §8)* | done | SwitchBoard | ModuleSwitchesTest, settings-screens.spec.ts |
| B6-L02 | Blast radius per flag: Live usage from the realtime tier: “Telegram: 3 bots, ~1,200 conversations/day”. *(Doc 16 FR-11)* | partly | ModuleUsage counts from the tables; Reports has no number until document 15 is joined | ModuleSwitchesTest |
| B6-L03 | Dependency edges: Drawn lines with direction arrows, colour-coded requires versus required-by, and the text-list equivalent underneath. *(Doc 16 §8, §9, §13)* | done | DependencyLines.vue, and the sentences under the board | settings-screens.spec.ts |
| B6-L04 | Confirm dialog: Disabling prompts with the dependents list; enabling a dependent auto-prompts its dependency. Full-screen on mobile by the document's own exception. *(Doc 16 FR-12, §8, §9)* | done | AskDialog | ModuleSwitchesTest, settings-screens.spec.ts |
| B6-L05 | Off-behaviour stated honestly: Off removes navigation and UI, returns feature_disabled on APIs, and parks new work per the owning module's contract — written on the card in plain language, not left implied. *(Doc 16 FR-12)* | done | SwitchBoard | ModuleSwitchesTest |
| B6-L06 | Nothing is destroyed: The dialog states that data and configuration are preserved and re-enabling restores the module as it was. *(Doc 16 BR-04, FR-12)* | done | SwitchBoard | ModuleSwitchesTest |
| B6-L07 | Parked work while off: The card shows the parked count live, and the drain on re-enable. *(Doc 16 EC-06)* | done | ParkedWork::counts | ModuleSwitchesTest, SettingsBudgetsTest |
| B6-L08 | Last customer channel off: Turning off the last customer-facing channel is allowed, but the confirm states the consequence plainly: customers will have no way to contact support through the platform. *(Doc 16 EC-10)* | done | CLOSE ALL | ModuleSwitchesTest |
| B6-L09 | Flags are tenant-wide: The screen says it where admins will look for per-role visibility, and points at roles instead. *(Doc 16 R-03)* | done | Flags.vue | settings-screens.spec.ts |
| B6-L10 | Fail-static during an outage: If the flag store is unavailable, flags hold their last state, toggling is disabled, and the error is honest about why. *(Doc 16 FS-03)* | done | SwitchBoard | ModuleSwitchesTest |
| B6-L11 | Link to the incident page: The “all stop buttons” link, from the flags screen into Section P. *(Doc 16 §8, AC-10)* | done | Flags.vue | settings-screens.spec.ts |
| B6-L12 | Loading, empty, error: Card skeletons; a registry with no sub-flags; a toggle that failed and says so rather than silently reverting. *(Doc 16 §8, NFR-03)* | done | Flags.vue | ModuleSwitchesTest |

## Settings and switches, drawn screens: Translation manager & language administration (B6-N)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B6-N01 | Manager table: Key, namespace chip, shipped value, inline override editor, modified badge, last-hit column from telemetry. *(Doc 16 §8, FR-06)* | done | Texts.vue | TextsTest, settings-screens.spec.ts |
| B6-N02 | Two string classes: Platform UI strings (code-registered keys, en + am) and operator content strings (bot greetings and templates, widget welcome, CSAT labels, the RG template gated on ai.guardrails.edit, SMS templates linking out) — visibly distinguished, not blended. *(Doc 16 FR-06)* | done | Two tabs | TextsTest |
| B6-N03 | Override and reset: An override renders instead of the shipped value, carries a modified badge, and resets to shipped in one action with the shipped value always visible beside it. *(Doc 16 FR-06, R-02)* | done | Texts.vue | TextsTest, settings-screens.spec.ts |
| B6-N04 | Search and filters: Across keys and values, filtered by namespace, language, modified and missing. *(Doc 16 FR-06)* | done | TextManager | TextsTest |
| B6-N05 | Missing-first smart view: Ordered by what customers actually hit, from missing-translation telemetry. *(Doc 16 FR-06, US-07)* | done | TextHits | TextsTest |
| B6-N06 | CSV round-trip: Bulk export and import for external translators, round-trip safe and audited; unknown keys rejected with per-row annotations. *(Doc 16 §8, T-03, AC-04)* | done | TextFile, TextImport | TextsTest |
| B6-N07 | Orphaned overrides: Overrides whose key a release removed are listed in a maintenance view — never rendered, never silently deleted, cleaned in one click. *(Doc 16 EC-03)* | done | TextOverrides::orphans | TextsTest |
| B6-N08 | Content-type enforcement: An override cannot introduce markup beyond the safe subset its key allows; the editor rejects and explains. *(Doc 16 SEC-05)* | done | TextRules | TextsTest, settings-screens.spec.ts |
| B6-N09 | Language administration: Enable and disable languages from the reference list, gated by languages.manage. *(Doc 16 FR-07 · Doc 03 §4.1)* | done | Languages.vue | LanguagesTest |
| B6-N10 | Readiness panel: On enabling: platform string coverage %, operator-content completeness per module with links to each gap. *(Doc 16 FR-07)* | done | Readiness | LanguagesTest |
| B6-N11 | Default language and fallback chain: Edited here with a plain-language explanation of the resolution order. *(Doc 16 FR-07)* | done | Languages.vue: the same setting row as on the page "General" | LanguagesTest, GroupPagesTest, settings-screens.spec.ts |
| B6-N12 | The manager's own UI is separate: The translation manager's interface never mixes with the strings it edits — a meta-level separation in the key namespace. *(Doc 16 §14)* | done | `translations.*` cannot be changed in its own table | TextsTest |
| B6-N13 | 375 is read-only — ruled: Doc 16 §9 holds. Keys, shipped values, overrides, modified badges and the missing-first view all read at 375; the inline override editor is inert behind the notice. *(Doc 16 §9 · Doc 03 §9 · Owner ruling)* | done | `useWide` | settings-screens.spec.ts |

## Settings and switches, drawn screens: Config export & import (B6-O)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B6-O01 | Export: One button with a content summary — settings values, theme version, flags, translation overrides, business calendars — and an explicit statement of what is excluded: secrets, credentials, per-user preferences. *(Doc 16 FR-13, §8, SEC-04)* | done | Transfer.vue | TransferTest, settings-pages.spec.ts |
| B6-O02 | Import diff preview: Upload → diff table grouped by area, per-row apply checkboxes, validation badges per row. *(Doc 16 FR-13, §8)* | done | TransferList | TransferTest, settings-pages.spec.ts |
| B6-O03 | Apply and results: Progress, then per-row results with audit links — the results screen is the recovery worklist. *(Doc 16 §8, FS-04)* | partly | See UX-07: the link to the audit log waits for the page of document 17 | TransferTest, settings-pages.spec.ts |
| B6-O04 | Partial apply: The valid subset can be applied explicitly while invalid rows stay annotated; nothing merges silently. *(Doc 16 §8, BR-07)* | done | TransferList | TransferTest |
| B6-O05 | Version incompatibility: A bundle from a newer platform version is rejected with the version delta named; partial-schema imports are never attempted. *(Doc 16 EC-08)* | done | ConfigFile | TransferTest |
| B6-O06 | Mid-apply failure: Applied, failed and not-attempted shown separately; applied rows are not rolled back, and the screen explains why that is correct. *(Doc 16 FS-04)* | done | TransferResult | TransferTest |
| B6-O07 | Cross-tenant is not a tenant action: Tenant admins import only into their own tenant; the screen states it rather than failing mysteriously. *(Doc 16 SEC-04)* | done | Transfer.vue | TransferTest |

## Settings and switches, drawn screens: The incident page (B6-P)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B6-P01 | One page, every stop control: AI kill switches, rules-pause and module flags together — the document's one-page rule, not three screens linked by a breadcrumb. *(Doc 16 §8, AC-10 · Doc 12 R-04)* | done | Stops.vue: the AI, the rules, the sending, the channels and every other module | StopControlsTest |
| B6-P02 | Reachable in two clicks: From anywhere in Backoffice, and from the flags screen's “all stop buttons” link. *(Doc 16 AC-10, §8)* | done | StopButton | settings-screens.spec.ts |
| B6-P03 | Phone-first at 375: Full-screen confirms, 44 px minimum targets, consequence named before the action, legible one-handed in the dark — the document's own deliberate exception. *(Doc 16 §9, SS-04 · Batch 6 Step 2)* | done | Stops.vue | settings-screens.spec.ts |
| B6-P04 | State after the stop: What is now off, what is parked, who flipped it and when — so the morning after is readable. *(Doc 16 FR-12, EC-06)* | done | StopControls::log | StopControlsTest, settings-screens.spec.ts |

## Branding, drawn screens: Branding editor — shell, navigation & live preview (B7-J)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-J01 | Seven-group left nav: Identity · Colours & Fonts · Login · Emails · Links & Legal · Senders · Inventory, exactly as §8 names them. *(Doc 16 §8)* | done | Branding.vue; the history is an eighth tab | settings-branding.spec.ts |
| B7-J02 | Three-pane layout: Nav, per-group forms, and a preview pane that switches with the group — login mock, email mock, app-chrome mock. *(Doc 16 §8)* | done | PreviewPane | settings-branding.spec.ts |
| B7-J03 | The editor is not themed by the draft: Platform chrome throughout; only previews render the draft. Stated on the surface, because it looks like a bug otherwise. *(Doc 16 §9, T-01)* | done | PageLook | LookOfPagesTest |
| B7-J04 | Draft and published state: Exactly one published theme and at most one draft, both named in the header with what differs between them. *(Doc 16 FR-03)* | done | BrandingDesk | DraftAndPublishTest |
| B7-J05 | Permission gate: The whole editor sits behind branding.edit, named on the surface as every Batch 6 backoffice screen names its key. *(Doc 03 §4.1 · Doc 16 §4.3)* | done | Read with settings.view, edit with branding.edit | DraftAndPublishTest |
| B7-J06 | Two admins, one draft: Soft lock with takeover: who holds it, since when, and takeover audited. *(Doc 16 EC-07)* | done | DraftDesk | DraftAndPublishTest |
| B7-J07 | Loading and error: Form skeletons and preview placeholders per group; a save failure that names the field rather than the screen. *(Doc 16 §8, §13)* | done | desk.ts | DraftAndPublishTest |

## Branding, drawn screens: Branding — Identity group (B7-K)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-K01 | Company and product name: Both, separately, because they appear in different places — chrome, emails, legal line. *(Doc 16 FR-01)* | done | IdentityTab | DraftAndPublishTest |
| B7-K02 | Logo, light and dark: Two uploads, previewed on both backgrounds, with the aspect guidance shown before the upload rather than after the rejection. *(Doc 16 FR-01)* | done | PictureField | PicturesTest |
| B7-K03 | Asset constraints validated: SVG or PNG, 512 KB ceiling, dimensions checked — with the failure naming which constraint and by how much. *(Doc 16 FR-01, FR-04)* | done | BrandAssets | PicturesTest |
| B7-K04 | Favicon set from one upload: One image in, the generated set shown back. *(Doc 16 FR-01)* | done | BrandAssets | PicturesTest |
| B7-K05 | SVG sanitisation stated: Uploaded SVGs are scanned and stripped of script and foreignObject at ingest; the upload says so. *(Doc 16 SEC-06 · Doc 04 media pipeline)* | done | SvgCleaner | PicturesTest |
| B7-K06 | Empty state: A fresh tenant carries the provisioning-seeded theme and the “make it yours” checklist, not a blank form. *(Doc 16 §8)* | done | StartList | SettingsScreenTest |

## Branding, drawn screens: Branding — Colours & Fonts (B7-L)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-L01 | Colour tokens: Primary, accent and surface adjustments — the bounded set, with the statement that tokens change values and never layout. *(Doc 16 FR-01, R-01)* | done | ColorsTab | DraftAndPublishTest |
| B7-L02 | Curated fonts only: The curated set including Inter and Noto Sans Ethiopic; custom font upload is deferred and the editor says so rather than hiding an absent control. *(Doc 16 FR-01, §19)* | partly | The list is there and says that own fonts come later; the files of the Latin fonts are missing (owner's choice) | settings-branding.spec.ts |
| B7-L03 | Live preview per group: App-chrome mock updating as tokens change, within the two-second per-surface budget. *(Doc 16 §8, NFR-01)* | done | ChromeMock | settings-branding.spec.ts |
| B7-L04 | Contrast matrix as you edit: The pair grid with computed ratios, pass/fail glyph and the value in text — not a colour-coded grid a screen reader cannot read. *(Doc 16 §9, §13)* | done | ColorsTab | settings-branding.spec.ts |
| B7-L05 | Suggestions, and no override: Failing pairs offer nearest-passing suggestion chips that apply on click. There is no publish-anyway control here or anywhere, and the surface states that this is deliberate. *(Doc 16 BR-02, FR-04, AC-03)* | done | ColorsTab | settings-branding.spec.ts |
| B7-L06 | Fixed tokens are not re-skinnable: Status, priority, SLA, reply-window, connection state, channel health, internal note and the violet AI accent carry meaning and are outside the theme; the editor says which colours a tenant does not own. *(Doc 16 R-01 · Doc 09 BR-05 · B1-DS)* | done | ColorsTab | settings-branding.spec.ts |
| B7-L07 | Amharic type previewed: Noto Sans Ethiopic selectable and shown with real Amharic at real length, not Latin stretched to look like it. *(Doc 16 FR-01, §14)* | done | Ethiopic font file in the repository; a real sentence in both languages | settings-branding.spec.ts |

## Branding, drawn screens: Branding — Login page (B7-M)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-M01 | Background image or colour: Either, with the asset constraints and the preview at the real card position. *(Doc 16 FR-01)* | done | LoginTab | PicturesTest |
| B7-M02 | Welcome copy per language: English and Amharic, each with its own field and its own completeness state. *(Doc 16 FR-01, §14)* | done | PerLanguage | DraftAndPublishTest |
| B7-M03 | Login preview is the real card: The Section A card rendered under the draft theme — the same component, not a mock of it. *(Doc 16 §8, FR-02)* | done | LoginMock uses the real SignInScene with the real card frame; only the fields in it stand still. The full preview shows the page itself | settings-branding.spec.ts, LookOfPagesTest |
| B7-M04 | Image-aware contrast: Contrast computed against sampled regions of the uploaded background; a failure blocks publish and suggests the overlay scrim. *(Doc 16 EC-09, FR-04)* | done | ImageContrast | PicturesTest |
| B7-M05 | Long-name and long-copy survival: A long tenant name and long Amharic welcome copy render without clipping — the hostile-theme condition, shown as a state. *(Doc 16 FR-05, T-08)* | done | The sweep signs in with a name of 59 letters | theme-sweep.spec.ts |

## Branding, drawn screens: Branding — Emails (B7-N)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-N01 | Header and footer: Logo, address block and legal footer, each per language. *(Doc 16 FR-01)* | done | EmailsTab | SendersAndEmailsTest |
| B7-N02 | Template previews: Rendered per template and per language in the preview pane, with the render-test result shown. *(Doc 16 T-02, FR-04)* | done | EmailsTab | SendersAndEmailsTest |
| B7-N03 | Send preview to self: The email preview path the document names — you read it in a real client before a customer does. *(Doc 16 §8)* | done | EmailsTab | SendersAndEmailsTest |
| B7-N04 | Safe HTML subset: No scripts, no forms; link targets rendered visibly in the preview so a brand surface cannot become a phishing surface. *(Doc 16 SEC-02)* | done | EmailSafety | SendersAndEmailsTest |
| B7-N05 | Per-template rollback: Email templates version independently inside the theme's email group, so one broken template rolls back alone. *(Doc 16 FS-02)* | done | EmailPins | SendersAndEmailsTest |
| B7-N06 | Plain-text fallback stated: The alternative part always exists and the surface says so — deliveries continue when a render fails. *(Doc 16 FS-02)* | done | EmailsTab | SendersAndEmailsTest |

## Branding, drawn screens: Branding — Links & Legal (B7-O)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-O01 | Copyright line: Per language, previewed where it renders. *(Doc 16 FR-01)* | done | LinksTab | OutsideTheAppTest |
| B7-O02 | Footer links: Label and URL pairs, per language, ordered. *(Doc 16 FR-01)* | done | LinksTab | OutsideTheAppTest |
| B7-O03 | URL validation: https only, no javascript:, and the domain visible in the editor rather than hidden behind the label. *(Doc 16 SEC-02, FR-04)* | done | LinkRule | SendersAndEmailsTest |
| B7-O04 | Missing-language state: A link set complete in English and missing in Amharic shows as incomplete here and blocks publish where Amharic is customer-enabled. *(Doc 16 FR-04, §14)* | done | ThemeChecks | SendersAndEmailsTest |

## Branding, drawn screens: Branding — Sender identities (B7-P)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-P01 | From-name and from-address per purpose: Auth, notifications and reports as three separate identities. *(Doc 16 FR-01)* | done | SendersTab | SendersAndEmailsTest |
| B7-P02 | Domain verification status inline: Read from Doc 18 and shown on the identity itself, not on a help page. *(Doc 16 SEC-03)* | done | SendersTab | SendersAndEmailsTest |
| B7-P03 | Unverified cannot be published: For customer-facing purposes the gate holds, and the reason is stated where the person is trying to publish. *(Doc 16 SEC-03, AC-09)* | done | ThemeChecks | SendersAndEmailsTest |
| B7-P04 | Verification lapsed: The identity flips to a warning state, sends fall back to the platform default sender, and the warning states that continuity was chosen over brand purity. *(Doc 16 EC-11)* | done | SendersTab, notice to who can repair it | SendersAndEmailsTest, NotificationsTest |
| B7-P05 | Cross-link, not a rebuild: DNS and SPF/DKIM execution is Doc 18; this surface shows status and links out. *(Doc 16 §3 · Doc 18)* | done | The three values come from MAIL_SENDER_*, which the owner gets from the mail service | SendersAndEmailsTest |

## Branding, drawn screens: Branding — surface inventory (B7-Q)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-Q01 | The thumbnail wall: Every themed surface rendered live from the draft, each opening its own full preview. *(Doc 16 FR-02, §8)* | done | InventoryTab, SurfaceDrawing | settings-branding.spec.ts |
| B7-Q02 | Staff app chrome and login: Built in this batch — the app shell and the Section A card under the draft. *(Doc 16 FR-02 · Doc 02)* | done | LoginMock, ChromeMock | settings-branding.spec.ts |
| B7-Q03 | Emails: Auth, schedule and notification templates, thumbnailed per language. *(Doc 16 FR-02)* | done | EmailWall: eight templates in every language | SendersAndEmailsTest, settings-branding.spec.ts |
| B7-Q04 | Error pages: Themed and in the inventory — the surface everyone forgets until the hostile sweep finds it. *(Doc 16 FR-02, FR-05)* | done | errors/page.blade.php | OutsideTheAppTest |
| B7-Q05 | Chat widget: Thumbnail and link out; appearance is owned by Doc 13 and is not rebuilt here. *(Doc 16 FR-02 · Doc 13 FR-19)* | done | InventoryTab | settings-branding.spec.ts |
| B7-Q06 | Telegram persona surfaces: Thumbnail and link out; content is owned by Docs 05 and 09. *(Doc 16 FR-02 · Doc 05, Doc 09)* | done | InventoryTab | settings-branding.spec.ts |
| B7-Q07 | AI assistant identity: Name and avatar slots shown for inventory completeness with an edit link into Doc 09's persona screen — and the AI disclosure rule restated, because white-label never extends to hiding it. *(Doc 16 FR-01, BR-05 · Doc 09 FR-18, BR-05)* | done | InventoryTab, LookNotes | settings-branding.spec.ts |
| B7-Q08 | SMS sender IDs: Referenced, managed in Doc 14. *(Doc 16 FR-02 · Doc 14)* | done | InventoryTab | settings-branding.spec.ts |
| B7-Q09 | Exports, watermarks and PDF transcripts: Thumbnailed, owned by Docs 04 and 15. *(Doc 16 FR-02 · Doc 04, Doc 15)* | partly | Print views, copies of a chat and exports of a chat carry the name and the mark; the exports of reports come with document 15 | OutsideTheAppTest |
| B7-Q10 | Per-surface completeness: A surface missing an asset or a language reads as incomplete here before the publish dialog repeats it. *(Doc 16 FR-02, FR-04)* | done | BrandSurfaces::tiles | settings-branding.spec.ts |

## Branding, drawn screens: Draft preview mode (B7-R)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-R01 | Full-app preview toggle: The editing admin browses the real product under the draft theme; nobody else sees it. *(Doc 16 FR-03)* | done | PageLook | LookOfPagesTest, settings-branding.spec.ts |
| B7-R02 | The preview banner: “PREVIEWING DRAFT — visible only to you”, verbatim, high-contrast in both themes and announced on entry and exit. *(Doc 16 FR-03, §9, §13)* | done | preview-banner.blade.php | settings-branding.spec.ts |
| B7-R03 | Per-surface thumbnails: The inventory wall rendered from the draft, each within the two-second budget. *(Doc 16 FR-03, NFR-01)* | done | InventoryTab; the whole wall of emails stands within two seconds | settings-branding.spec.ts |
| B7-R04 | Preview is isolated: Only the editor sees the draft; the surface states it, because publishing by accident is the fear this removes. *(Doc 16 FR-03, AC-02)* | done | PageLook | LookOfPagesTest |
| B7-R05 | Exit preview: Always available, never trapped behind the banner. *(Doc 16 FR-03, §13)* | done | preview-banner.blade.php | settings-branding.spec.ts |
| B7-R06 | Live swap mid-session: A publish while someone is working swaps CSS variables without a reload and in-flight modals keep functioning — shown as a state, since it is what the sweep snapshots. *(Doc 16 EC-01)* | done | look.ts; an open dialog keeps what was written in it | settings-branding.spec.ts, settings-screens.spec.ts |

## Branding, drawn screens: Publish dialog & validators (B7-S)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-S01 | Dialog anatomy: Validator results, then blast summary, then typed confirm — in that order, so nobody types before they read. *(Doc 16 §8)* | done | PublishDialog | settings-branding.spec.ts |
| B7-S02 | Contrast results: The full pair matrix with ratios as text, every failing pair listed, each with jump-to-fix. *(Doc 16 FR-04, §8, §13)* | done | PublishDialog | settings-branding.spec.ts |
| B7-S03 | Asset checks: Type, size and dimensions per asset, with the specific failure named. *(Doc 16 FR-04)* | done | ThemeChecks | PicturesTest |
| B7-S04 | URL checks: Footer links validated https and javascript-free before anything reaches a customer. *(Doc 16 FR-04, SEC-02)* | done | LinkRule | SendersAndEmailsTest |
| B7-S05 | Email render tests: Variable resolution and client-safe HTML compiled and checked at publish, not only in CI. *(Doc 16 FR-04, T-02)* | done | ThemeChecks | SendersAndEmailsTest |
| B7-S06 | No override, said in the dialog: Failing contrast blocks publish. The dialog offers suggestions and a way to fix, never a way past — and states that this validator deliberately has no escape hatch. *(Doc 16 BR-02, AC-03)* | done | PublishDialog | settings-branding.spec.ts |
| B7-S07 | Completeness warnings: Missing-language warnings are non-blocking for optional surfaces and blocking where that language is customer-enabled; the dialog distinguishes the two. *(Doc 16 FR-04, §14)* | done | ThemeChecks | SendersAndEmailsTest |
| B7-S08 | Blast summary: “Applies to the staff app, 4 email templates, 2 widgets” — what changes, before it changes. *(Doc 16 §8)* | done | PublishDialog | settings-branding.spec.ts |
| B7-S09 | Typed confirmation: The high-risk confirm pattern, consistent with Batch 6's settings and flags dialogs. *(Doc 16 FR-10 · Doc 03 §4.1)* | done | PublishDialog | DraftAndPublishTest, settings-branding.spec.ts |
| B7-S10 | Audit stated: A branding publish is a high-visibility audit event and the dialog says the change is recorded, by whom, with old and new values. *(Doc 16 SEC-01, US-06)* | done | PublishDialog | DraftAndPublishTest |
| B7-S11 | Four-eyes where enabled: Where the tenant has four-eyes on, the publish waits for a second admin and the dialog says so rather than appearing to fail. *(Doc 16 SEC-01 · Doc 03 T-06)* | done | PendingChanges | DraftAndPublishTest |
| B7-S12 | Publishing and published: Progress, then propagation confirmed within sixty seconds cluster-wide — an honest wait, not an instant lie. *(Doc 16 FR-03, NFR-01)* | partly | The dialog says that open pages follow within a minute; it does not wait until every server has answered | settings-branding.spec.ts |
| B7-S13 | Publish blocked: The blocked state is a worklist: every failure, grouped, each with its jump-to-fix. *(Doc 16 §8, FR-04)* | done | PublishDialog | settings-branding.spec.ts |

## Branding, drawn screens: Version history & rollback (B7-T)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-T01 | Version list: Every published version with who published it and when, newest first, the live one marked. *(Doc 16 FR-03, T-01)* | done | HistoryTab | DraftAndPublishTest |
| B7-T02 | Visual diffs: Before-and-after thumbnails per surface, not a JSON diff of token names. *(Doc 16 §8, AC-02)* | done | HistoryTab | settings-branding.spec.ts |
| B7-T03 | One-click rollback: With the confirmation stating that rollback runs the same validators and is audited identically. *(Doc 16 FR-03)* | done | HistoryTab | DraftAndPublishTest, settings-branding.spec.ts |
| B7-T04 | Rollback blocked on a missing asset: A version referencing a since-deleted asset re-validates and blocks with a re-upload prompt rather than publishing a broken brand. *(Doc 16 EC-02)* | done | ThemeChecks | DraftAndPublishTest |
| B7-T05 | Empty state: A tenant with only the seeded theme — one version, and what that means. *(Doc 16 §8)* | done | HistoryTab | DraftAndPublishTest |

## Branding, drawn screens: Branding — degraded states (B7-U)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-U01 | Theme cache loss: The app shell falls back to the platform default — branded-but-generic, never broken — with a banner shown to admins only while the cache rebuilds. *(Doc 16 FS-01)* | done | ThemeStore::away | LookOfPagesTest |
| B7-U02 | Hostile-theme survival: Garish colours, very long names and long Amharic rendered across the inventory with nothing clipped, unthemed or overflowing — the sweep's condition, shown as a designed state. *(Doc 16 FR-05, T-08, NFR-05)* | done | hostile.ts | theme-sweep.spec.ts, widget-sweep.spec.ts |
| B7-U03 | Nothing hardcoded: No literal colour, name or string survives a re-skin; where a colour is deliberately fixed it is a meaning token and L06 says which. *(Doc 16 FR-05, BR-01)* | done | string-lint; the sweep looks for every color | theme-sweep.spec.ts |
| B7-U04 | Preview render failure: A thumbnail that cannot render says so on its tile instead of showing a stale or blank surface. *(Doc 16 §8, NFR-01)* | done | TileBox, EmailWall: the tile itself says it, the others stand | settings-branding.spec.ts |

## Branding, drawn screens: Cross-cutting — states, access, language, discipline (B7-V)

| Id | What it asks | State | Where it is built, or why not | Proof |
|---|---|---|---|---|
| B7-V01 | Universal state set: Normal, loading/skeleton, empty and error on every screen, plus each document-named edge state in its own row. *(Batch 7 Step 2)* | done | On every page | settings-screens.spec.ts, settings-pages.spec.ts, settings-branding.spec.ts |
| B7-V02 | Both themes: Dark and light on every screen, AA contrast verified in both — including the preview banner and the contrast matrix itself. *(Batch 7 Step 2 · Doc 02 §13 · Doc 16 §9, §13)* | done | Every settings page and every part of the branding in both themes | settings-screens.spec.ts, settings-branding.spec.ts |
| B7-V03 | Both viewports: 1440 and 375 on every screen. Ruled 3 Aug and now a program rule: a document's viewport floor outranks Step 2. Sections A–I are fully functional at 375 and exempt from any floor by Doc 02 NFR-05 — a weak mobile login is a rejection on the document's own force. Sections J–U edit at desktop per Doc 16 §9 and ship 375 as the read-only preview rendering behind the explicit notice. *(Owner ruling, 3 Aug · Doc 02 NFR-05 · Doc 16 §9 · Doc 03 §9)* | done | 1440 and 375 | settings-screens.spec.ts, settings-branding.spec.ts, theme-sweep.spec.ts |
| B7-V04 | 44 px touch floor: The program floor holds on mobile variants; where a component's desktop metric conflicts, the floor wins and the deviation is flagged in the delivery note. *(Batch 7 design rules · Doc 02 §9)* | done | Stop page measured; buttons on small screens | settings-screens.spec.ts |
| B7-V05 | Never colour alone: Pass/fail glyphs, verification status, connection and session state, strength meters and validation all carry text or a glyph. *(Doc 02 §13 · Doc 16 §9)* | done | Signs and words | settings-screens.spec.ts |
| B7-V06 | Errors announced: role="alert" on auth errors, aria-describedby tying every message to its field — announced, not merely tinted. *(Doc 02 §13 · Doc 16 §13)* | done | role="alert" and aria-describedby | settings-screens.spec.ts, auth-screens.spec.ts |
| B7-V07 | Keyboard operability: Full keyboard operation of the code input, the wizard, the devices table, the contrast matrix and every dialog; focus moves to the step heading on wizard transitions. *(Doc 02 §13 · Doc 16 §13)* | done | Dialogs, tables and grids | settings-pages.spec.ts, auth-screens.spec.ts |
| B7-V08 | Reduced motion: Step transitions and success checks honour prefers-reduced-motion; nothing pulses. *(Doc 02 §9 · Doc 16 §9)* | done | `prefers-reduced-motion` | theme-sweep.spec.ts |
| B7-V09 | English and Amharic first-class: Every labelled element in both, with real Amharic including long strings on the tightest surfaces — the six-digit input, the recovery grid, the devices row, the contrast matrix. Flagged for native review. *(Batch 7 design rules · Doc 02 §14 · Doc 16 §14)* | partly | All texts in both languages; native review is open | LocalizationParityTest |
| B7-V10 | Realistic operator data: Ethiopian staff names, a real-looking Ethiopian betting-operator tenant brand in the editor, real device strings and Addis Ababa locations. No lorem ipsum. *(Batch 7 Step 2)* | not ours | A rule for the drawings; the test company has made-up names on purpose |  |
| B7-V11 | RTL-safe markup: Logical properties from day one, as Doc 02 §14 requires, even though neither launch language is RTL. *(Doc 02 §14 · Doc 16 §14)* | done | Logical properties only; the sweep turns every page around | theme-sweep.spec.ts |
| B7-V12 | Permission gating shown: Each surface names the key that guards it — branding.edit for the editor, settings.edit for the auth keys it reflects, the admin keys on Section H. *(Doc 03 §4.1 · Doc 16 §4.3)* | done | PageCapabilities | SettingsScreenTest, DraftAndPublishTest |
| B7-V13 | Audit honesty: Where a document classes a change as high-visibility — branding publish, admin 2FA reset, disable, token creation and revocation — the UI says the change is recorded and by whom. *(Doc 02 §4.8 · Doc 16 SEC-01)* | done | Said in the dialogs | DraftAndPublishTest |
| B7-V14 | White-label neutrality: No invented brand personality; the fixed meaning tokens are never re-mixed and no screen restyles an approved element to suit itself. *(Batch 7 design rules · Doc 16 R-01)* | done | The colors with a meaning cannot be changed | DraftAndPublishTest |
| B7-V15 | The four absences hold: No impersonation, no contrast override, no admin-set passwords, no account-existence disclosure — each stated on its surface and audited as a row. *(Doc 02 SEC-01, SEC-07, BR-02 · Doc 16 BR-02)* | done | None of the four exists | DraftAndPublishTest, PasswordResetFlowTest |
| B7-V16 | B1-DS verbatim: Every reused component comes from B1-DS and its two approved addenda unchanged; anything new is proposed as an addition, never as a restyle of an approved element. *(Batch 7 Step 1 · B12-R01 drift report)* | not ours | A rule for the delivery of the drawings |  |
| B7-V17 | AC-09 baseline pack: On approval of each auth screen, its states are exported en + am × light + dark as the Doc 02 AC-09 pixel-comparison baselines the build is waiting on. *(Doc 02 AC-09 · Owner routine)* | not ours | Document 02 AC-09; the baselines are the owner's approval of the sign-in screens |  |
| B7-V18 | Owner-ruled rows are labelled as such: The eight H08–H15 rows and the three Q2–Q4 conditions carry their provenance in the row itself, so the closing audit can tell a document requirement from your decision without reading this header. *(Owner rulings, 3 Aug 2026)* | not ours | A rule for the delivery of the drawings |  |
| B7-V19 | Delivery gates: No screen starts until B1-DS v3 is frozen and the Amharic destructive tier is cleared. Both are upstream of this batch; neither is mine to declare met. *(Owner ruling, 3 Aug 2026 · B12-R01)* | not ours | A rule for the delivery of the drawings |  |
