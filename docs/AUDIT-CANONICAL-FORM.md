# How the audit log is hashed

For somebody who wants to check the log without this system's code (Doc 17 FR-12, FR-13, T-04). All hashes are SHA-256,
written as 64 lower-case hex digits. `+` puts strings together; `\n` is one line feed.

## 1. An entry

The entry is one JSON object with these fields in this order. Empty ones are `null`.

`id`, `tenant_id`, `occurred`, `action_key`, `module`, `visibility`, `entity`, `entity_id`, `object_label`, `secondary_objects`,
`actor_type`, `actor_id`, `actor_label`, `on_behalf_of_type`, `on_behalf_of_id`, `on_behalf_of_label`, `payload`, `old`, `new`,
`reason`, `ip`, `user_agent`, `correlation_id`, `corrects`, `schema_violation`

- `occurred` is the time in UTC with six decimals: `2027-01-01T08:30:00.000000Z`.
- `ip` is the address without a mask. `schema_violation` is `true` or `false`.
- Inside `secondary_objects`, `payload`, `old` and `new` the keys of every object are sorted by their bytes; lists keep their order.
- No spaces. Letters outside ASCII stay as they are (UTF-8), and `/` is not escaped. Numbers are written as the database gives
  them; a whole number that is stored as `1.0` stays `1.0`.

`entry_hash = sha256(that text)`

## 2. A day

The chain of a company's day begins with

`start = sha256("audit-day\n" + version + "\n" + tenant_id + "\n" + day)`

and goes on, in the order of `position` (1, 2, 3 …):

`chain_hash = sha256(chain_hash before + entry_hash)` (the hex texts, put together)

An entry whose transaction ended after its day was sealed stands in the first open day; `chain_day` says which.

## 3. A seal

When a UTC day is over, it is sealed, also when nothing happened on it:

`seal_hash = sha256("audit-seal\n" + tenant_id + "\n" + day + "\n" + entry_count + "\n" + version + "\n" + final_hash + "\n" + next_version + "\n" + next_final_hash + "\n" + seal_hash of the day before)`

`final_hash` is the last `chain_hash` of the day, or `start` when it is empty. What does not exist is `-`.

## 4. Versions

A form is never changed, because every stored hash depends on it. A change is a new version. For a time, entries are hashed in both
(`next_version`), and the seal names both, so there is no day that only the new or only the old form can prove.

| Version | Text of an entry |
|---|---|
| 1 | As above. In use. |
| 2 | `v2\n` + the same object without its empty fields, so that a new column does not change the hash of an old entry. Ready, not in use. |

## 5. An example to test a program with

```
{"id":"01900000-0000-7000-8000-0000000000aa","tenant_id":"01900000-0000-7000-8000-000000000001","occurred":"2027-01-01T08:30:00.000000Z","action_key":"customer.blocked","module":"customer","visibility":"standard","entity":"customer","entity_id":"01900000-0000-7000-8000-0000000000bb","object_label":null,"secondary_objects":null,"actor_type":"staff","actor_id":"01900000-0000-7000-8000-0000000000cc","actor_label":"Hana Fixture","on_behalf_of_type":null,"on_behalf_of_id":null,"on_behalf_of_label":null,"payload":{"new":{"blocked":true},"reason":"ሰላም"},"old":null,"new":null,"reason":"ሰላም","ip":null,"user_agent":null,"correlation_id":null,"corrects":null,"schema_violation":false}
```

As the only entry of 2027-01-01, with no day before it:

| | |
|---|---|
| start of the day | `be25bed223062c61f863c5c6122196997b7cdcd56d4dd05726788d25cfd20381` |
| `entry_hash` | `867310039c682150c46af95c1e410a1916090a033d9406edc9044922188ce988` |
| `chain_hash` | `3ea30ef1d6b4f1fc2ba50901138c0401e87013b32234ad034e248d3e0e71b98a` |
| `seal_hash` | `2fea8105c2abab5d7784600a8c5844a8f540f1d4be9c0f6c53f722b553c2a60e` |

A test holds the code to this example (`ChainTest`).

## 6. The signed report

`php artisan audit:verify` prints `{"report": …, "signature": …}`. The signature is Ed25519 over the JSON of `report` without spaces,
with `/` and non-ASCII letters unescaped. The public key is in the report and from `php artisan audit:verify --public-key`; note it down once and compare. It
depends on `APP_KEY`, so a new `APP_KEY` means a new public key.
