# 0091 — A webhook destination has its own secret, and only an admin changes the list

## Status
Accepted, 2027-01-01. Adds four columns to `automation_webhook_destinations`, no dependency, no setting and no permission.
Builds on ADR 0021 (the vault) and ADR 0030 (the list of allowed addresses). Completes the interpretation A-60.

## Context
Doc 12 SEC-02 asks for "destination allowlist per tenant (admin-managed), signed payloads". The engine signed every message of
a company with one shared setting, `tenant.outbound_webhook_secret`. No screen set it, so in practice nothing could be sent.
The door for a new destination took the key of the people who write rules, which the Manager role holds too.

## Decision
1. **Each destination signs with a secret of its own.** With one shared secret, whoever receives our messages at one address can
   write messages in our name to all the others, and a change of the secret breaks all of them at the same moment.
2. **The value is made by the platform** (`whs_` and 256 bits), lies in the vault, and stands in the one answer that makes it.
   The row holds the reference; the audit entry holds neither (C-13).
3. **After a change both secrets sign for 24 hours** (Doc 18 FR-14, "dual-validity windows"): `X-Webhook-Signature` with the new
   one, `X-Webhook-Signature-Previous` with the old one. A receiver compares both with the secret it holds. A second change
   within the 24 hours ends the oldest secret at once. The 24 hours are a platform limit in the code, like the retry schedule.
4. **A change of the list takes `settings.edit`.** Of the role templates only Admin and Super Admin hold it, and the shared
   secret was behind it already. Reading, and choosing a destination in a rule, stay with the keys of the rules.
5. **Removed is a mark** (`deleted_at`). The deliveries are a record and keep what they name. The secrets are retired, what
   still waits is given up, and the address may be added again as a new row.
6. **A test is one message without a second try.** It works while a destination is paused, so that an admin can try the repaired
   address before switching it on, and it never counts toward the eight failures of EC-13.
7. **A redirect is not followed:** the list names this address, not the one it points to.
8. **The log keeps one word for a failure,** not the text of the HTTP library: that repeats the whole address, and the path of a
   webhook address often holds a key of the receiver.

## Consequences
- A destination from before has no secret of its own and goes on with the shared setting until someone presses "New secret".
- **The platform's own list still decides what leaves** (ADR 0030). A host that is not in `config/egress.php` and
  `docker/egress-proxy/filter` is refused, and the screen says so at the destination. To open one is a reviewed line in both files.
  Opening every host that an admin types would undo ADR 0030: a name that others control can point anywhere, also inward.

## Alternatives rejected
- **The shared secret with a field on the screen:** point 1.
- **A list of several signatures in one header:** the three headers are the mirror of our own inbound check (Doc 02 FR-24); one
  more header leaves them as they are.
- **Deleting the row:** the application's role holds no DELETE here, on purpose, and the log would lose its names.
