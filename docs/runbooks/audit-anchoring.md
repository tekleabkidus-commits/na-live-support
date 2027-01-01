# Runbook: keep the daily seals outside the system

**Off until the owner chooses a place.** Without it, whoever has full power over the database could rewrite the entries, the
chain *and* the seals together. A copy of each day's seal in a place that this system can only add to closes that gap.

What leaves the system, once per company and day: the company's id (a random number), the day, and a 64-character hash. No
name, no entry, no customer.

## Two ways

**A bucket with Object Lock** (recommended). Any S3-compatible storage outside the hosting account.

1. Create a bucket with *Object Lock* switched on. It can only be switched on when the bucket is made.
2. Create a key that may do `s3:PutObject` and `s3:PutObjectRetention` in this bucket, and nothing else (SEC-05).
3. Set in the environment, then restart:

   ```
   AUDIT_ANCHOR_DRIVER=s3
   AUDIT_ANCHOR_BUCKET=…
   AUDIT_ANCHOR_REGION=…
   AUDIT_ANCHOR_ENDPOINT=…      # leave out for AWS
   AUDIT_ANCHOR_KEY=…
   AUDIT_ANCHOR_SECRET=…
   AUDIT_ANCHOR_LOCK_YEARS=7
   ```
4. Add the host to the egress allowlist (ADR 0030).

**A timestamping endpoint.** `AUDIT_ANCHOR_DRIVER=http`, `AUDIT_ANCHOR_URL=https://…`, `AUDIT_ANCHOR_TOKEN=…`. It gets
`{"tenant", "day", "seal_hash"}` as JSON with an `Idempotency-Key`, and may answer `{"reference": "…"}`.

## How to see that it works

- Backoffice → Audit log → Integrity shows the last anchored day and how many seals wait.
- `php artisan audit:anchor` tries now. A place that is away costs only time: a seal is tried again after 5, 10, 20 … minutes,
  at most once a day, for ever. The log line is `audit.anchor_failed`.
- Seals from before it was switched on are not sent. They stay provable inside the system only.

## How to check a day against the copy

`php artisan audit:verify {company} {day}` prints `seal_hash`. It must be the one in the bucket.
