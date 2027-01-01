# 0084 — A sent reply changes here only when the channel said yes

## Status
Proposed with this change, 2027-01-01; the lead session and the owner have still to confirm it. Adds no dependency, no setting and no table.

## Context
Doc 04 FR-22: staff may edit or delete a sent message where the channel can do it. FR-21 and BR-03: every version is kept. FR-23: never
a message of the AI. B12-S02 draws the menu, the window and the versions. The code for it existed in part, without a door. It changed the
row first and asked Telegram afterwards; after a "no", the inbox would have shown words that the customer never saw.

## Decision
1. **The channel is asked last, inside the transaction.** The row is locked, the old text goes to `message_revisions`, the event and the
   audit line are written, and then the channel is asked. Its "no", or no answer, takes all of that back. What an agent reads is what the customer has.
2. **No answer is said as such.** The customer may see the change already. The agent hears this and can do it again: the same
   change twice is one change, for Telegram ("message is not modified", "message to delete not found") and for us.
3. **One place says who may do what** (`RevisionRules`); the menu and the two doors both ask it, so the page offers nothing that the door refuses:
   - **edit:** only the person who wrote the reply, with `tickets.reply`. A colleague's words under their name are not changed by somebody else.
   - **delete for everyone:** whoever has `telegram.message.delete`, the permission that Doc 03 has for it. It is asked for on every channel.
   - **never:** a message of the AI, one from the owner's phone, one that was not sent; an edit also not for a blocked customer (BR-02).
   - **time:** what the channel allows (`LimitsRevisions`; Telegram 48 hours, B12-S02), by the clock of the database (C-11).
4. **What is not possible is not in the menu**, and one line says why when a person may look for it (B12-S02: nothing is greyed out).
5. **The mark is there for everybody, the versions only for `conversations.history.full`.** Without it: the word "edited", and nothing to open.
   Opening the versions is itself recorded (as before).

## Consequences and limits
- While the channel is asked, one database connection and the row are held, up to the time limit of the channel (seconds). Few people do this at a time.
- The web chat can do neither: its adapter does not offer it. The menu says so.
- A text that is longer than one message (or than a caption) is refused; an edit never makes a second message.
- Only words are changed. Another file is a new reply.

## Alternatives rejected
- **To change the row first and send the edit through the lane:** the agent would see a text that the customer may never get, and the
  menu could not say why it was refused.
- **To let every agent edit every reply:** the customer would read words under a name that did not write them.
