# 0092 — A gateway is added switched off, and its report address is shown once

## Status
Accepted, 2027-01-01. Adds no dependency, no setting, no permission and no table. Builds on ADR 0021 (the vault) and ADR 0030
(the list of allowed addresses).

## Context
Doc 14 §8 draws one screen on which an admin sets up a gateway: write-only credentials, sender rules, a rate card, "DLR config
with the callback URL + secret rotate", the circuit, and the routing table. The doors existed; the screen could only replace a
credential and move a route. The report address is a secret itself when the vendor does not sign its reports: whoever has it can
report that a message arrived (P-DLR-AUTH). Until now no answer ever carried it, so nobody could give it to a vendor.

## Decision
1. **The screen adds a gateway switched off.** "SMS is off until a gateway exists" (§8), so adding one with a credential would
   switch SMS on by the way. Switching on is a step of its own with its own question, which says that the vendor charges. The door
   takes `active`; without it a new gateway is on, as before.
2. **The report address stands in the one answer that makes it** (SEC-01), with the signing key of a vendor that signs, and the
   address for a customer's STOP where the gateway passes such messages on. No later answer, page or audit entry holds it. Lost
   means: make a new one. The answer is marked `no-store`.
3. **A new address ends the old one at once,** and the question says what that costs: reports about messages on their way are lost.
   Two valid addresses at a time would need a second credential per gateway; a vendor with a field for the address gets the
   new one with the next message, so the gap is short there.
4. **A change of address keeps the way the vendor proves itself.** A vendor that signs goes on signing.
5. **A mapping that could not send is refused when it is saved,** beside its field: no name for the credential's field, a price
   that cannot be read, a carrier's word with an unknown meaning, a sidecar without https (T-03). Each of them only showed at the
   first message, or never: a row of the rate card that could not be read counted its messages as free.
6. **Prices are under `reports.view` when they are read** (SEC-06), also in the answer to a change. Who saves without seeing them
   leaves them as they are.
7. **Where a number without a route goes** is one line under the routing table. It writes the two settings that exist for it, and takes
   their key, `settings.edit`.

## Consequences
- **The platform's own switch and list still decide what leaves** (`EGRESS_OFF`, ADR 0030). Nothing on this screen changes them;
  it says at the gateway when one of them stands in the way.
- A vendor we know is a ready mapping (`GatewayPresets`, R-D14-1.2), not code. What its notes do not settle, the price and the
  sender, stays empty for the admin.

## Alternatives rejected
- **Showing the address whenever the page is open:** SEC-01 names callback secrets, and every viewer of gateways would hold it.
- **Giving the address in the answer that adds the gateway:** most vendors get it with each message and never need it by hand.
