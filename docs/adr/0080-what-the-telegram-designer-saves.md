# 0080 — What the Telegram menu, message and reply-window screens save

## Status
Accepted — built from Doc 05 and the frozen Batch 6 frames, 2027-01-01. Adds no dependency. One new table
(`telegram_window_observations`) and one new column (`telegram_menu_versions.note`).

## Context
Three screens were drawn and shown, and saved nothing: the menu designer (FR-27), the messages of the bot (FR-28) and the
reply window (FR-21, FR-22). Doc 05 says what they must do. It leaves open how a menu holds two languages, what a
"template that is missing" is, and who may shorten the reply window. This record says how that was settled.

## Decision
1. **One menu for each bot, with a label for each language.** The rows and what a button opens are the same in English and
   Amharic; each button carries `label` and `label_am`. The menu lives in the `en` row of `telegram_menus`. A missing
   Amharic label falls back to English (C-08) and the language tab counts it. Two separate menus would drift apart, and an
   admin would have to build and publish each change twice.
2. **The name of a target is made from the target** (`MenuTargets::key`: a hash of the type and what it opens). A published
   version holds only that name (SEC-05), and one name never changes its meaning. So a restored version opens exactly what
   it opened when it was live, and a draft cannot change the live menu.
3. **The draft and the live menu are separate.** "Save draft" changes nothing for customers. "Publish" sends the rows that
   are on the screen, under a new number, with an optional name (frame E05). "Restore" puts an old version live at once and
   leaves a draft alone.
4. **The page says which state it showed.** Save, publish and restore send a fingerprint of it, made from the content and
   not from a clock (C-11). If a colleague has changed the menu, the messages or the hours since, nothing is saved and
   the answer says so (EC-06).
5. **No row means the shipped wording, and three messages are off until the company publishes them.** All six ship in both
   languages. A row in `telegram_templates` is the company's own text; "Reset to this" deletes it. Which message goes out without
   such a row follows from who asked for it (`TemplateResolver::SWITCHED`):
   - The customer pressed Start, or a person takes over the chat: there is always an answer. The screen shows the shipped words that
     really go out. For the handoff, and for the line that agents read in the closed reply box, those are the lines the platform had before.
   - Nobody asked: `off_hours` in place of the handoff text, `resolved_csat` (the survey) and `redirect`. They are off, and a deploy
     starts none of them. The screen says "Off" and calls the shipped words a proposal. Publishing them, changed or as they are,
     writes a row, and a row in one language switches the message on for the bot: the other language has its own row or the shipped
     words, and the publish dialog says so. "Stop sending" deletes the rows.
   - A message that is off is no gap in a language (§14). One exception: a business-mode bot without its redirect.
6. **The redirect must lead to an account a customer can tap** (FR-05, BR-06). Telegram makes `t.me/name`, `@name` and an
   https address tappable in plain text; `[text](link)` and an e-mail address do not count. The shipped redirect names the
   bot's active support account. Without such an account there is no redirect, and a business bot offers no language in
   `/language` until there is one (§14).
7. **What Telegram does wins over the setting** (BR-05, EC-14). When Telegram refuses a reply as "window closed" earlier than we
   expected, `WindowCalibrationConsumer` writes down how long the window really was. From then on `WindowTracker` uses the
   smaller of that and the setting, for that support account only. The settings engine refuses a number that no connected
   account can use, by saving and by resetting.
   - Nothing is learned from a refusal we worked out ourselves (EC-08, `foreseen`): it would teach us our own guess.
   - A time under one hour is written down and is no limit. The setting has the same floor, and one odd answer must not
     close every chat of an account.
   - Rejected: lowering the setting itself. It is one number for the company, so one account would shorten all others, and
     the audit trail would show a change nobody made.
8. **The hours are saved through the settings door that exists** (`/api/staff/settings/{key}`, permission `settings.edit`).
   A person who may manage bots and may not change settings reads the page. A second door would be a second rule.

## Consequences
- A published menu is live at once for a reader that asks again, and after 10 seconds at the latest for a cached one
  (NFR-05). The cache lives 10 seconds and not 10 minutes, so a value that a reader puts back late cannot stay.
- A wrong early refusal shortens one account's window for good. The page shows the record; no button removes it.
- A chat that is open now keeps its end until the customer's next message.
- The target types stored are `kb_category`, `kb_article`, `form`, `ai_chat`, `human_handoff` and `url` (https only).
