# 0083 — One reply with files is several messages, and a file waits on the server

## Status
Proposed with this change, 2027-01-01; the lead session and the owner have still to confirm it. Adds no dependency and no setting; one table (`message_uploads`).

## Context
Doc 07 FR-18 wants files in the reply box (pick, drop, paste). Doc 04 wants every message delivered once (T-03), in order
(FR-15), with a state of its own (FR-13), and no file before it is scanned (SEC-04). A text and three files are for Telegram
four calls or three, and each can fail alone. Doc 07 FR-29 (and ADR 0053's repair) want that nothing an agent put into the box is lost,
also in a bad network and after a reload. The documents name no number of files for one reply.

## Decision
1. **Each file is a message of its own.** One press of "Send" writes them in one transaction, in the order of the box. A text that
   fits under a file is the caption of the first one (Telegram: 1,024 letters); a longer one goes in front, split as before.
   So every file has its own state, its own "Send again" and its own place in the lane, and nothing new is needed for either.
2. **One key for the send.** The first message has the key of the page, the others `sha256(key#n)`. The same send again gives the same
   messages back; the same key with other files is another reply and is refused, as with another text.
3. **A file is uploaded when it is chosen, and waits on the server.** Order at the door: size, what the bytes are, the virus scan, then
   the store and the row. What was not scanned clean is never stored. The scanner is silent: the file is not taken, and the agent can
   try again (EC-11). The reply names its files by id. So a reload, another chat or another device loses no file, and a reply that waits for the
   connection needs to keep only ids.
4. **The last gate is in front of the channel** (`MessagePayload`): a row that does not say `clean` is not sent, whatever wrote it.
5. **A row is a promise about bytes.** The app may insert it once and may later write only `used_at`, `removed_at` and the name. It
   cannot point a row at another object. A file belongs to one person, one chat and one company; every other one gets 404.
6. **A file that nobody sent goes after 7 days** (`conversations:reply-files-sweep`, every hour). A used one lives as long as its message.
7. **A used file may go out again.** An answer was lost, the agent changes the text and sends: that is a new message (FR-29) and it has
   the same file. The page says then that the customer may have both, as it does for a text.
8. **A photo leaves without its hidden details** (BR-06): place, camera and time are cut out of the file; the picture is not
   compressed again, and "turned right" stays. HEIC is not taken, because its details cannot be cut out here.
9. **A note has no files.** The documents give it none. The files stay in the reply until the box is a reply box again.
10. **Ten files at most**, for one reply. That is what Telegram groups at most; the documents say nothing.

11. **A file goes out beside the lane worker.** One worker sends for a whole company, one chat after the other (ADR 0024), and an upload can
   take most of a minute; Doc 04 NFR-02 gives everybody two seconds. So the worker takes the reply up in its turn, writes `sending`, and a
   process of its own (`lanes:send-file`, three at once for a company) uploads it. `sending` holds the lane as always, so the order inside the chat is the
   same, and the other chats go on. The worker waits for its uploads before it stops; when it dies, they end by themselves, and a file counts as left
   behind after two minutes instead of one.

What a channel can carry, and how large, comes from its adapter (`CarriesFiles`); no other code knows a channel's name. A new
reason `file_unavailable` (try again) is for our own store: Telegram is not asked, and the channel's health is not blamed.

An upload to Telegram that broke off before its last byte did not arrive (ADR 0025): Telegram acts on whole requests only. One
that was sent whole without an answer may have arrived, and a person decides.

## Consequences and limits
- A customer gets three photos as three messages, not as one album. `sendMediaGroup` answers for all of them at once: one bad file refuses the
  others, and an unclear answer is unclear for all. That is why it is not used.
- A caption belongs to the first file only.
- A file that is not uploaded yet is only in the page. It says so, the reply is held back until it is there or taken out, and the browser
  asks before the page is closed.
- The virus scanner of a hosted installation takes 10 MB at most. The limit that the page shows is the smallest of the setting
  `media.max_mb`, the scanner, the channel and PHP (`docker/app/uploads.ini`).

## Alternatives rejected
- **One message with many files:** the state, the retry and the lane belong to a message; half a message that failed has no name.
- **The files inside the send request:** a lost answer would mean uploading everything again, and a reply in the waiting list would have to keep the files in the browser.
- **A second lane worker for files**, or a queue family: two workers would have to agree, chat by chat, who takes the next reply, and a queued job can wait or
  run twice while the row already says `sending` (ADR 0025).
- **To take the file first and scan later**, as for a customer's file: the agent would press "Send" and hear of a virus afterwards.
