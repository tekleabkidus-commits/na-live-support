# ADR 0053 — A saved reply draft says which save it is, and which reply stands above it

**Status:** accepted
**Date:** 2026-12-31
**Owner trigger:** repair of the reply box, decided by the advisor session for the owner.
**Touches:** Doc 04 T-07, FR-20, EC-06, T-03; Doc 07 FR-22, EC-03; CLAUDE.md C-11, C-12.

**No rule of T-07 is changed.** There is one draft per person and conversation, the last writer wins, and the
`updated_at` guard and EC-06 (two tabs, two devices) work as before. This record adds three fields to the table T-07 names.

## Context

Doc 04 T-07 names the drafts table: `user_id`, `conversation_id`, `body`, `updated_at`, last writer wins. Two
things cannot be decided with these fields alone:

1. **Two saves of one page can arrive in the other order.** The page saves while the agent types and once more when
   they leave the chat. On a slow line the earlier save can be the last to arrive.
2. **A reply is on its way and the agent types the next line below it.** The box, and so the draft, holds both. When
   the reply is stored, FR-20 clears the draft of the sent text. This draft is longer than that text: only the part
   that was sent should go.

## Decision

Three nullable columns on `message_drafts`:

| Column | Meaning |
|---|---|
| `writer` | the page (one load of the inbox in one tab) that saved the draft |
| `writer_seq` | the number of this save within that page. The page counts; no clock is compared (C-11) |
| `reply_key` | the send key of the reply that stands at the beginning of the body and is on its way |

- A save that a later save of the **same** page has overtaken is not stored; the door answers 200 with `late: true`.
  Between two pages or devices nothing changes: the last writer wins (EC-06).
- When a reply is stored, a draft that names **its** key loses the reply's words, and what stands on a new line below
  them stays. A draft that names no key, or another one, is never cut, also when it begins with the same words: that is
  a text the agent wrote anew.
- A save that names a reply which has arrived already is stored without that reply's words. The key of an internal note
  that has been stored works the same way: its words are no reply draft (N-04). With `only_clear` such a save takes a
  sent text away and stores nothing, also when the server does not know the key.
- A save without the numbers is treated as before: it is never refused, and it wins as the last writer. So a page
  that was loaded before the change goes on working, and so does the program of before with the new columns in the table.

## Considered

- **One save at a time in the page.** The words would wait in the page behind a slow request, up to its time limit; a
  page that closes, or a second box of the same chat, does not know of them.
- **Comparing the texts only.** "Hello" on its way and a new text "Hello / …" look the same. The key says which it is.

## Consequences

- One add-only migration; no backfill and no later "enforce" step: null is a valid state.
- `DraftStore` stays the only writer of the table.
- **Taking it away again:** first a release in which `DraftStore` neither reads nor writes the three columns and the
  page does not send them; the columns are dropped two releases later (C-12). No draft is lost by it: `body` is always
  complete without them.
