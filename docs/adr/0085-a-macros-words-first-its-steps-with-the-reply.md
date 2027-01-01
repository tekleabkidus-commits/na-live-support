# 0085 — A macro's words go into the box; its other steps go with the reply

## Status
Accepted — 2027-01-01. Adds no dependency, no setting, no table and no permission. For Doc 12 FR-14..FR-16, BR-04, EC-09;
Doc 07 FR-19; frame B12-S03.

## Context
A macro is text, and it may also set a status, set a priority or add tags. Doc 12 FR-14 says these are "applied on
insert-and-send". The frame says that an insertion never sends. Between the two an agent edits the words, adds a second
macro, waits offline, or throws the text away. The documents do not say what then happens to the steps.

## Decision
1. **An insertion changes no ticket.** It gives the words, resolved for the ticket on the page, and counts one use. The page names the
   insertion, so a second press of the same one counts nothing.
2. **The steps wait beside the box, in sight, and can be taken out.** They go with the next reply, by the ids of the macros: the
   server reads what a macro does from its own table, never from the page. An empty reply box holds no steps.
3. **They run after the reply is stored, each through its own door as this person** (`BundledActions`, EC-09). What was not done
   is said under the box: not allowed, or failed. A reply is never held back or taken back because of a step.
4. **"Send and resolve" is stronger than the status of a macro.** The person has named the status with the press.
5. **A second try of the same reply does no step again.** Nobody knows there what the first one did, so the page asks the
   agent to look.
6. **A note carries no steps.** It is not sent to anybody. It may hold an open placeholder (BR-04 is about the customer).
7. **An open placeholder is refused before anything changes** (`blank_variable`, with the names). Before, a resolved ticket was opened
   again and the reply then stayed unsent. `ComposeOutbound` still refuses it for every other caller.
8. **Who gets the palette:** `tickets.reply`. The two `macros.*` permissions are about writing macros, and the catalog is closed.
   A team's macros are offered to the people of that team.

## Consequences and limits
- The steps that wait are kept in the page's memory. After a reload the words are there (the draft) and the steps are not. That is the
  safe side: a step that nobody sees is not done.
- A reply that waits offline carries its steps with it, and does them when it is sent.
- A text box cannot draw a pill inside its text. It shows the braces, selected; the pill stands beside the box and leads there.

## Alternatives rejected
- **Do the steps at the insertion:** a ticket would be resolved by a text that is never sent.
- **Send the steps from the page:** the page could then ask for a step that no macro has.
