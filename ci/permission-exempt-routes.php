<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Routes legitimately outside the permission system — each with a reason.
|------------------------------------------------------------------------------
|
| Key: route URI (as shown by `route:list`) or route name.
| Value: the reason it needs no permission key.
|
| Public ≠ unprotected: webhook/widget routes still authenticate via their
| channel keys (Doc 01 FR-03); they are exempt from STAFF permissions only.
|
*/

return [
    'health.platform' => 'Asked by an outside uptime checker (Doc 18 FR-04/FR-19), which has no account: answers the one word "ok" or "bad", never any data.',
    'customer.short_link' => 'Opened by a customer from an SMS (Doc 14 SEC-05, ADR 0086): no account; the address is signed, and shows one published public article.',
    'customer.citation' => 'Opened by a customer from a chat answer (Doc 10 FR-16, ADR 0086): no account; shows the public article that was cited, or that it was updated or removed.',
    'customer.media' => 'A picture inside those pages (Doc 10 FR-05 / SEC-02): only while its article is public and published.',
    '/' => 'The front door: login-gated, shows nothing, only redirects to the first page the person\'s own permissions open (LandingPage)',

    /*
     | Doc 01's ingress probes. The three inbound ones authenticate via their
     | channel keys (telegram bot key, widget key, SMS gateway key — Doc 01
     | FR-03c/d/e), not via a staff principal, so no staff permission key can
     | apply. The two context probes report only the requester's OWN resolved
     | context — there is no object to authorize beyond what authentication
     | already established. Docs 05/13/14 replace the inbound handlers and must
     | revisit these lines with their real surfaces, exactly as they must the
     | audit exemptions.
     */
    /*
     | Doc 02's authentication surface. Requiring a permission to log in is
     | circular: authentication is what ESTABLISHES the principal whose
     | permissions could be checked. Logout is the same — a session's owner may
     | always end it, and a permission that could be revoked mid-session would
     | leave someone unable to sign out.
     */
    'login' => 'The login card (GET): renders the form that establishes a principal; no principal exists yet to hold a permission.',
    'auth.login' => 'Authentication establishes the principal; there is no principal yet to hold a permission.',
    'auth.logout' => 'A session owner may always end their own session; no permission gates it.',

    /*
     | Doc 02 FR-12's Security page: self-service over the caller's OWN sessions
     | only — no parameter can name another user, so there is no object to
     | authorize beyond authentication. Doc 03's catalog is closed (BR-03) and
     | deliberately contains no profile.* key; inventing one here would violate
     | the catalog's authority the same way a free-text permission would.
     */
    'auth.security.page' => 'Self-service Security page shell; the caller sees only their own sessions.',
    'auth.session.deadline' => 'Self-service heartbeat for the §8 timeout toast (owner-ruled): reports the caller\'s OWN session clocks; rolls idle exactly as any authenticated request does, never the absolute cap.',
    'auth.sessions.index' => 'Self-service: lists only the authenticated caller\'s own sessions (FR-12).',
    'auth.sessions.revoke' => 'Self-service: a session owner may always end their own session, as with logout.',
    'auth.sessions.revoke_others' => 'Self-service: bulk form of the same right; scoped to the caller by construction.',

    /*
     | Doc 02 FR-06/FR-07: 2FA on the caller's OWN account. Same self-service
     | reasoning as the sessions routes; every mutation demands a current code
     | (or, for begin, is only reachable while 2FA is off). The one 2FA route
     | that touches ANOTHER user — FR-08's admin reset — is NOT here: it
     | carries admin.2fa.reset.
     */
    /*
     | Doc 02 FR-16/FR-17: the password-lifecycle guest surface. Same circularity
     | as /login — every route here exists to (re)establish a credential for
     | someone who cannot authenticate, so no staff principal exists to hold a
     | permission. The token IS the authorisation on the redemption routes,
     | validated by ActionTokenRedeemer against SEC-02's bindings.
     */
    'auth.password.forgot.form' => 'Guest form: requesting a reset is what someone who cannot log in does; no principal exists yet.',
    'auth.password.forgot' => 'Guest request: uniform SEC-01 response; the token it may mint is the eventual authorisation.',
    'auth.password.reset.form' => 'Guest form: the presented token is the authorisation, checked by the redeemer.',
    'auth.password.reset' => 'Guest redemption: single-use token authorises exactly this action (SEC-02).',
    'auth.invitation.form' => 'Guest form: the presented invite token is the authorisation, checked by the redeemer.',
    'auth.invitation.accept' => 'Guest redemption: the invited person\'s first credential; no principal exists until it is set (FR-17).',
    'auth.invitation.resend' => 'Guest request: EC-04 self-service resend, uniform SEC-01 response.',
    'auth.password.change' => 'Self-service: changes the caller\'s OWN password after re-proving the current one (FR-14).',

    'auth.2fa.begin' => 'Self-service: starts enrolment on the caller\'s own account (FR-06).',
    'auth.2fa.confirm' => 'Self-service: activates the caller\'s own enrolment with a valid code (FR-06).',
    'auth.2fa.regenerate_codes' => 'Self-service: reissues the caller\'s own recovery codes, code-proven (FR-07).',
    'auth.2fa.disable' => 'Self-service: turns the caller\'s own 2FA off, code-proven (§4.8).',
    'auth.2fa.challenge' => 'The login\'s second half: no principal exists until the code verifies (FR-07, SS-02).',

    /*
     | Doc 02 FR-18: personal tokens, self-service. Doc 03 §4.1's catalog was
     | checked end to end per the step-9 ruling: it contains NO personal-token
     | key — apikeys.machine.manage governs machine tokens only and is mapped
     | on those routes. Every query here starts from the caller's own tokens()
     | relation, so there is no object to authorize beyond authentication —
     | the sessions-routes shape exactly.
     */
    'auth.tokens.index' => 'Self-service: lists only the caller\'s own tokens; Doc 03 §4.1 has no personal-token key (step-9 ruling).',
    'auth.tokens.store' => 'Self-service: mints a token on the caller\'s own account; scope ceiling enforced by T-05 at use, not by a management permission the catalog does not define.',
    'auth.tokens.revoke' => 'Self-service: a token owner may always revoke their own token, as with sessions and logout.',

    'auth.token.context' => 'Resolution probe on the bearer surface: reports the token\'s own resolved context; the first product routes here arrive with Docs 04/06 and will carry permission keys.',

    'foundation.staff.context' => 'Resolution probe: reports the authenticated requester\'s own context only; Doc 07 replaces the staff surface.',
    'foundation.api.context' => 'Resolution probe on the machine-key surface: no staff principal exists to hold a permission.',
    'foundation.webhook.telegram' => 'Channel-key-authenticated machine ingress (Doc 01 FR-03c; Doc 05 S23 step 4 revisited): Telegram authenticates with the URL key + secret_token header, staff permissions structurally do not apply. Admin surfaces are separate routes mapped to telegram.* keys.',
    'foundation.webhook.sms_dlr' => 'Channel-key-authenticated machine ingress (Doc 01 FR-03e; Doc 14 S14 step 7, P-DLR-AUTH): the gateway authenticates with the URL key + the URL callback secret (url_secret), staff permissions structurally do not apply. Admin surfaces are separate routes mapped to sms.* keys.',
    'foundation.webhook.sms_dlr_signed' => 'Channel-key-authenticated machine ingress (Doc 01 FR-03e; Doc 14 S14 step 7, P-DLR-AUTH): the gateway authenticates with the URL key + FR-24 body_hmac headers, staff permissions structurally do not apply.',
    'foundation.webhook.sms_mo' => 'Channel-key-authenticated machine ingress (Doc 01 FR-03e; Doc 14 S14 step 8, FR-15): the gateway posts inbound STOP words with the URL key + callback secret; staff permissions structurally do not apply; the door parses and mints nothing else (N-15).',

    /*
     | Doc 02 step 10: the visitor surface (FR-21/FR-22, BR-06).
     |
     | Staff permission keys CANNOT apply here as a matter of structure, not
     | convenience: the principal is a WidgetVisitor, which holds no roles and
     | no permissions, and BR-06 forbids any path from this surface into the
     | staff permission model. Authentication is the widget key (tenant
     | resolution) plus the visitor token+cookie pair (the widget guard);
     | authorization is "your own session, your own channels", enforced by
     | construction in the guard and the channel callbacks. Doc 13's real
     | endpoints inherit these exemptions' SHAPE (visitor-token scoped, per
     | its T-03), not staff keys.
     */
    'auth.widget.session' => 'Widget-key-authenticated issuance (FR-21); the caller is an anonymous visitor — no staff principal exists to hold a permission.',
    'auth.widget.context' => 'Resolution probe on the visitor surface: reports the visitor\'s own resolved context; visitor-token + cookie authenticated (widget guard).',
    'auth.widget.broadcast' => 'Reverb auth for the visitor\'s OWN channels only (FR-21); enforced by the channel callback comparing principal to channel name, not by a permission key.',
    'auth.widget.preflight' => 'CORS preflight catch-all (T-06): no credential, no principal, headers-only response.',
    // Doc 10 FR-18 (S10 step 11): the widget Help tab — the exemptions' shape inherited exactly as
    // promised above (visitor-token scoped; PUBLIC + PUBLISHED content only, enforced in the read model).
    'kb.widget.categories' => 'Visitor surface (FR-18): public published browse tree only; no staff principal exists (BR-06).',
    'kb.widget.search' => 'Visitor surface (FR-18): keyword search hard-filtered to visibility=public status=published index-side; no widening parameter exists.',
    'kb.widget.article' => 'Visitor surface (FR-18): HelpContent serves public+published current versions only; internal/draft/unknown all 404 (C-10).',
    'kb.widget.feedback' => 'Visitor surface (FR-11/SEC-05): the visitor principal IS the dedupe hash; rate-limited + length-capped + inert-stored by the step-10 writer.',
    'kb.widget.media' => 'Visitor surface (FR-05): serves only files of public articles with a published variant; signing rotates behind the stable path.',
    // Doc 12 FR-25/SEC-05 (S12 step 12): the CSAT door — the exemptions' shape inherited exactly.
    'csat.widget.submit' => 'Visitor surface (SEC-05): the unguessable survey token IS the credential (hash-compared in the domain door); no staff principal exists; throttled at the route and per-token in the door; single-response enforced by row physics.',
    // Doc 13 T-03 (S13 step 3): the visitor's conversation doors — the exemptions' shape
    // inherited from kb.widget.*: the widget key resolves the tenant, the visitor token+cookie
    // pair is the principal, no staff permission model applies (BR-06).
    'widget.config' => 'Visitor surface (Doc 13 T-03/FR-20): the live config + capability envelope for the resolved widget; visitor-authenticated, no staff principal exists on this stack.',
    'widget.messages.index' => 'Visitor surface (Doc 13 T-03/FR-10): the visitor\'s OWN cursor page by the channel key (AC-04) — visitor-authenticated.',
    'widget.transcript' => 'Visitor surface (Doc 13 SEC-06): the visitor\'s OWN conversation as a text download; visitor-token + cookie authenticated (widget guard), no staff principal exists; rate-limited per visitor.',
    'widget.messages.store' => 'Visitor surface (Doc 13 T-03/FR-12): the ONE inbound door — quota + enqueue + 202; the visitor principal is the author (customer), no staff permission applies.',
    'widget.typing' => 'Visitor surface (Doc 13 FR-10/T-03): the customer typing signal, TTL-bound (EC-12).',
    'widget.receipts' => 'Visitor surface (Doc 13 T-02): the visitor client\'s delivery ack on its OWN outbound rows (AC-04); the guard is the principal.',
    'widget.context' => 'Visitor surface (Doc 13 FR-24): page context for the visitor\'s OWN conversation, allowlist-filtered server-side.',
    'widget.beacon' => 'Loader/panel beacons (Doc 13 T-08): widget-key-authenticated, BEFORE any visitor session exists (a blocked origin has no visitor); answers 204 to everything (NFR-06).',
    'widget.identify' => 'Visitor surface (Doc 13 FR-07/SEC-03): the host page\'s HMAC-signed assertion for THIS visitor; verified constant-time against the per-widget secret; an invalid signature is a 204 + a Health counter, never an error; no staff principal exists.',
    'widget.shim' => 'The per-key loader SHIM (Doc 13 T-01/FR-01): widget-key-authenticated by the path key through the one resolver; fetched by a <script src> on the operator\'s page — no visitor exists yet, no staff principal exists; 60 s public cache; a dead widget answers an empty 404 (C3).',
    'widget.panel' => 'The panel DOCUMENT (Doc 13 T-01): widget-key-authenticated by the path key; a nonce\'d module-script mount point under SecurityHeaders\' CSP; no principal, no data — every string arrives through the config envelope.',
    'widget.media.store' => 'Visitor surface (Doc 13 FR-16/T-03): the upload INTAKE — capped before a byte is stored, never served unscanned; visitor-authenticated.',
    'widget.media.show' => 'Visitor surface (Doc 13 FR-16/SEC-04): the visitor\'s OWN clean media item streamed same-origin; pending/infected/foreign = 404.',
    'widget.forms.show' => 'Visitor surface (Doc 13 FR-06/FR-15): the immutable form version\'s schema for the visitor (Doc 12\'s widget contract) — visitor-authenticated, no staff principal exists.',
    'widget.forms.steps' => 'Visitor surface (Doc 13 T-03/FR-06/FR-15): a form STEP validated against Doc 12\'s immutable version (the visitor holds the state; FR-05 — validation mints nothing); the OFFLINE mode lands the offline-tagged ticket through Doc 06 FR-14\'s door; no staff principal exists.',

    /*
     | Doc 16: what belongs to every page and shows only what everybody sees anyway.
     */
    'branding.picture' => 'A logo, a favicon or the picture of the sign-in page (Doc 16 FR-01): asked for by mail programs, websites and the sign-in page. Published by its nature; the address holds the random id of one unchanging file.',
    'settings.stops.page' => 'Doc 16 AC-10: one of three rights opens it (features.toggle, ai.killswitch, settings.edit), each for its own control. The controller refuses whoever has none (StopControlsTest), and every control has a door with its own right.',
    'settings.notifications.page' => 'Doc 16 FR-09: which notices I get myself. It shows and changes nothing of anybody else, so everybody who can sign in has it.',
    'settings.notifications.choose' => 'My own choice about my own notices (Doc 16 FR-09).',
    'settings.notifications.phone' => 'My own phone number for notices, with my consent (Doc 16 FR-09).',
    'settings.notifications.zone' => 'My own time zone for the quick mute (Doc 16 EC-12).',
    'settings.picture.mine' => 'My own picture beside my name (R-D10-2).',
    'settings.picture.put' => 'I put up my own picture (R-D10-2); nobody can do it for somebody else.',
    'settings.picture.remove' => 'I take my own picture down (R-D10-2).',
    'settings.picture.show' => 'A colleague\'s picture (R-D10-2), shown wherever their name is. Row protection keeps other companies\' people out: they are not found.',
    'settings.notifications.mute' => 'The quick mute of my own bell (Doc 07 FR-26, Doc 16 FR-09).',
    'widget.transcript.email' => 'Visitor surface (Doc 13 SEC-06, Doc 16 T-02): the visitor\'s OWN chat by email; visitor-token + cookie authenticated (widget guard), no staff principal exists; limited per visitor and per address.',
    'branding.now' => 'The colors, logo and name of the page the person already looks at (Doc 16 NFR-01): every staff page asks whether they changed.',
    'settings.branding.preview.exit' => 'Ends the caller\'s own look at a draft (Doc 16 FR-03, B7-S18): always possible, also when the right was taken away in between.',

    // Doc 15 (reports)
    'reports.dashboards.show' => 'Doc 15 EC-05: checks reports.view itself, because the answer for a person it is shared with who lost that right is a page that says so (403, the name and the owner, no number). Everybody else gets a 404.',
    'reports.tv.wall' => 'Doc 15 FR-12/SEC-04: a wall screen has nobody signed in. The token in the address (256 random bits, only its hash is stored, ends by itself) is the credential; the rights of the person who opened it are checked at every load; read-only.',
    'reports.tv.numbers' => 'Doc 15 FR-12/SEC-04: the numbers of that wall — same token, same checks, without any person\'s figures; read-only.',
];
