# ADR 0062: E-mails from plain templates, drawn when they are sent

**Status:** accepted
**Date:** 2027-01-01
**Touches:** Doc 16 T-02, FS-02, SEC-02, FR-04; Doc 02 §14; Doc 18 FR-12.

## Context

T-02 names MJML. MJML is a Node program: every mail would need Node beside PHP, on the live host and in every worker,
or a build step that freezes the HTML before a company's colors and words are known. The product has seven e-mails with
one frame.

## Decision

One Blade frame made of tables and inline styles, one body for each e-mail, words from the translation manager. What
goes in is escaped; the only markup a text may bring is bold and a link (SEC-02). An e-mail is drawn in the moment it
is sent, so it carries the look that is live now. Each e-mail can be held at an earlier version of the look. The plain
text is made first and always goes along: if the frame cannot be drawn, the plain text goes alone and the people who
can repair it are told (FS-02).

## Consequences

- No new dependency. The checks that run before a look is published draw every e-mail in every language a customer
  can have, with the real frame.
- Mail programs are not asked in CI; that the frame looks right in them is a manual check before launch (Doc 19).
