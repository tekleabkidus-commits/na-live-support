# 0086 — A link we send to a customer opens a page

## Status
Accepted — 2027-01-01. Adds no dependency. One new value in Doc 01 FR-03's list of ways to find a company, one column, one database function,
one setting of the host (`SMS_LINK_HOSTS`).

## Context
Doc 14 FR-04 / SEC-05 want `{{link}}` in an SMS to become a short address on the company's domain that opens a page of ours. Doc 10 FR-16 / T-06
and Doc 09 FR-27 want an article cited in a chat to be a link that never ends in "not found". Both kinds of address were written, and nothing
answered them: `/s/…` had no route, no template could say which article it means, and a chat answer carried `/kb/cite/…` without a host, whose
only page asks for a staff sign-in. Doc 10 §19 leaves a public help centre for later.

## Decision
1. **One page for one link, not a help centre.** `/s/<reference>` (SMS) shows the current version of an article. `/kb/cite/<article>/<version>`
   (chat) shows the version that was cited, or says that it was updated (with the current one) or removed. No list, no search, no script, no
   session, no cookie, not for search robots. Only what HelpContent lets a customer read: public and published.
2. **The address says no company.** The company is found from the article, by one narrow function in the database
   (`resolve_kb_article_tenant`, the shape of `resolve_tenant_state`). `ResolutionSource::CustomerLink` is the name of this way. FR-03's list is
   closed by the document, so this ADR is the change it asks for: the rule behind it (FR-04, never a company from the client) stays whole.
3. **The short reference is signed and stored nowhere:** kind, language, the article's id in 22 characters, and 48 bits of an HMAC with
   `APP_KEY`, compared in constant time. 37 characters instead of 60, because an Amharic SMS holds 67. A replaced key counts while it is listed
   in `APP_PREVIOUS_KEYS`.
4. **Everything else gets one and the same page** (C-10): a wrong signature, an unknown or an internal article, a version customers never saw, a
   company that is not active. It names nobody. An address that once worked never becomes a 404 (FR-16).
5. **No SMS with a dead link.** The article belongs to the VERSION of the template, so a rollback and a pinned broadcast keep theirs. A
   template with `{{link}}` is published only with a published public article and with a domain that leads to this installation: the
   platform's own address, or a name in `SMS_LINK_HOSTS`. The same is asked again when the message is written; if it fails then, the
   template's own rule for a missing variable decides (FR-06).
6. **Opening a page is a view** (`kb.article.viewed`, surface `link`, Doc 10 FR-12). The link of a test-send, a robot that draws link previews
   and a HEAD request are not counted (N-14). Doc 14 names no count of clicks, so there is none, and nothing about the reader is kept.

## Consequences
- A citation is an address of the platform (`APP_URL`), not of the company; a domain per company is Doc 16's.
- The page is drawn with the design tokens in the light colours. The company's own colours come with Doc 16.
- There is no 👍/👎 on this page: Doc 10 FR-11 names the widget and the Telegram flow, and both know their visitor.
- `ticket_status` stays without a page until Doc 06 §19 has one, and so without a link.
