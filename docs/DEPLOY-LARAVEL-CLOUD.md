# Putting Na Live Support online with Laravel Cloud

For the owner and for the session that does the setup. Decisions: ADR 0026 to 0032.

**The pilot is Telegram only.** AI, SMS and website chat stay off.

**Never put a password, a token or a key in a chat, an email or a screenshot.** Type it only into
the Laravel Cloud page or into the program that needs it, and keep a copy in a password manager.

**What is proven and what is not.** The code, the four database logins, row security and all 118
table updates were tested on Postgres 17. The live services (search, scanner, email, WebSockets,
storage) were tested only against local copies or test answers, because nobody has the accounts yet.
`php artisan ops:doctor` (step 6) is the first real test of each one.

---

## 1. What to buy or create

| What | Why | Choose |
|---|---|---|
| **Laravel Cloud, Growth plan** | Runs everything. The Starter plan has no size large enough for our worker. | Region **Frankfurt** |
| **A domain name** | The address of the platform | Use a sub-name: `support.yourcompany.com` |
| **Meilisearch Cloud** | Search | Smallest plan, **Frankfurt** |
| **attachmentAV** | Virus scanner | The API plan, **EU** region. It has a 14-day trial. |
| **Resend** | Email: invitations and password resets | EU region. Verify your domain there. |
| **A Telegram bot** | The pilot's channel | Made in Telegram with **@BotFather** |

**Before the first real customer**, ask attachmentAV, Meilisearch and Resend for a *data-processing
agreement* (DPA) and keep it. Payment screenshots pass through the scanner, and names and messages
are copied into search. Also check with a lawyer that customer data may be kept in Germany.

Use a sub-name, not `yourcompany.com` itself: the platform tells browsers to use only secure
connections for its address and everything under it.

## 2. Monthly cost

In US dollars, Frankfurt, read on 2026-12-27, before tax. Laravel Cloud charges by use, so the
real bill moves a little.

| Laravel Cloud | Size | About |
|---|---|---|
| Growth plan | with $5 of credit | $20 − $5 |
| App (web) | Flex 2 GiB, 1 copy | $28 |
| Worker | Pro 1 vCPU, 4 GiB, 1 copy | $34 |
| Postgres 17 | 0.25 to 1 unit, never asleep | $19 when quiet, up to $77 when always busy |
| Postgres storage and 7 days of history | first few GB | $2 to $5 |
| Two Valkey caches | 250 MB each | $12 |
| WebSockets | 100 open browser tabs | $5 |
| File storage | $0.02 for each GB | $1 |
| **Laravel Cloud together** | | **about $115 to $120, up to $180** |

| Other companies | About |
|---|---|
| Meilisearch Cloud, smallest | $20 |
| attachmentAV, 50,000 scans | €49 |
| Resend | free up to 3,000 emails a month and 100 a day, then $20 |
| Domain | $1 to $2 |
| **Other companies together** | **about $75 to $100** |

**Total: about $190 to $280 a month.**

Sources: [Laravel Cloud](https://laravel.com/cloud/docs/pricing),
[Meilisearch](https://www.meilisearch.com/pricing),
[attachmentAV](https://attachmentav.com/pricing/virus-malware-scan-api/),
[Resend](https://resend.com/docs/knowledge-base/what-is-resend-pricing).
Set a spending limit in Laravel Cloud: **Organization > Settings > Billing > Spending limit**.
Use alerts only: the other choice switches the platform off when the limit is reached.

Why 4 GiB for the worker: with no work at all, its 17 worker groups already used 1.6 GiB in our
test, and the relay, the lanes and the scheduler about 0.15 GiB more. An 18th group (search, ADR 0034)
adds about 0.1 GiB; it was added after that test. When it is busy, Horizon may
grow to 35 workers (search always stays at one), so we expect up to about 3.6 GiB; that was not measured. Each further company
adds one small lane process (about 50 MB). The web size was not measured either;
start with 2 GiB and look at the graph after a week.

### Why attachmentAV

| | attachmentAV | Scanii | Verisys (Ionx) |
|---|---|---|---|
| Price a month | €49 for 50,000 scans | $49 for 1,000; $99 for 5,000; $199 for 10,000 | $39 for 1,000; $79 for 5,000; $199 for 15,000 |
| Privacy | EU; says it deletes the file right after the scan; says ISO 27001 and GDPR | EU possible; deletes the file; keeps the result up to 400 days | EU; says it deletes the file immediately |

Links and details: [ADR 0031](adr/0031-hosted-virus-scanner.md). We send only the file itself: no
name, no phone number, no company.

---

## 3. Create the resources

In Laravel Cloud, make the application from the GitHub repository, branch `main`, region
**Frankfurt**. Then turn off **push to deploy** (Settings > Deployments), so nothing goes live
without you.

| Resource | Exactly |
|---|---|
| **Runtime** | PHP **8.4**, Node **22** |
| **App cluster** | Flex 2 GiB · 1 replica · **Use Octane as runtime: on** · scale to zero: **off** · scheduler: **off** |
| **Worker cluster** | Pro 1 vCPU 4 GiB · **exactly 1 replica, no autoscaling** · stays awake · scheduler: **on** |
| **Database** | Laravel Serverless Postgres, version **17** (not the default 19) · Frankfurt · 0.25 to 1 unit · scale to zero: **off** · history **7 days** |
| **Cache 1** `na-volatile` | Laravel Valkey 250 MB · rule **allkeys-lru** · scale to zero: **off** |
| **Cache 2** `na-durable` | Laravel Valkey 250 MB · rule **noeviction** · scale to zero: **off** |
| **WebSockets** | 100 connections, attached |
| **Bucket** | Laravel Object Storage · **private** · jurisdiction **European Union** · disk name **`media`** · default disk |
| **Domain** | `support.yourcompany.com` |

Do **not** make a "managed queue". Horizon does that work.

**Files that agents send (Doc 07 FR-18).** PHP takes uploads of 2 MB unless it is told otherwise, and Laravel Cloud runs its own PHP, not
our `docker/app/uploads.ini`. After the deploy, open a chat and press the paper clip: the menu names the largest file. It should say
10 MB (the virus scanner's limit). If it says 2 MB, larger photos are refused in words; `upload_max_filesize` and `post_max_size` have
to be raised to 20 MB for this environment.

Laravel Cloud attaches only one cache to an environment. Attach neither or one, it does not matter:
we name both caches in full below. Their addresses are at **Organization > Resources > Caches >
(the cache) > View credentials**.

### The background processes

On the **worker cluster**, add three **custom** background processes, **1 process each**:

```
php artisan horizon
```
```
php artisan outbox:relay
```
```
php artisan lanes:supervise
```

| Process | What it does | If it stops |
|---|---|---|
| `horizon` | all the work in the queues | nothing happens after a message arrives |
| `outbox:relay` | passes events on | no ticket, no live update |
| `lanes:supervise` | sends replies, one lane process for each company | customers get no answer |
| scheduler (the switch) | timers, clean-up, checks | deadlines and reminders do not run |

Never run the scheduler on two clusters. The App cluster runs no background process.

### Build and deploy commands

**Build commands** (Settings > Deployments):

```
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
npm ci
npm run build
npm --prefix widget ci
npm --prefix widget run build
php artisan optimize
```

**Deploy commands — for the first deploy:**

```
php artisan db:provision-roles
php artisan migrate --force --database=pgsql_migrator
```

After the first deploy works, take the first line out again (step 5).

**Health checks:** startup and readiness ask `/up`. Leave liveness on its default.

---

## 4. Settings

Laravel Cloud fills in by itself: `APP_KEY`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`,
`DB_PASSWORD`, all `REVERB_…` and the storage settings. Do not type those.

**Save a copy of `APP_KEY` in your password manager today.** Without it, a restored database cannot
read the Telegram tokens and the two-factor codes.

Password and invitation mails wait encrypted with this key. Mails that were already waiting when a version is put
online, or taken back, are still sent. If you change `APP_KEY`, waiting mails cannot be sent: send them again.

### Normal settings (Settings > General > environment variables)

```
APP_NAME="Na Live Support"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://support.yourcompany.com
APP_MAINTENANCE_DRIVER=cache

LOG_CHANNEL=stack
LOG_STACK=laravel-cloud-socket
LOG_LEVEL=info

DB_CONNECTION=pgsql
DB_SSLMODE=require
DB_APP_USERNAME=app
DB_MIGRATOR_USERNAME=migrator
DB_PLATFORM_USERNAME=platform_admin

CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=tenant-redis
SESSION_CONNECTION=volatile
SESSION_SECURE_COOKIE=true
BROADCAST_CONNECTION=reverb
OCTANE_SERVER=frankenphp

REDIS_CLIENT=phpredis
REDIS_VOLATILE_SCHEME=tls
REDIS_VOLATILE_HOST=            the host of na-volatile
REDIS_VOLATILE_PORT=            its port
REDIS_VOLATILE_USERNAME=        its user name, if the page shows one
REDIS_DURABLE_SCHEME=tls
REDIS_DURABLE_HOST=             the host of na-durable
REDIS_DURABLE_PORT=             its port
REDIS_DURABLE_USERNAME=         its user name, if the page shows one

MEILISEARCH_HOST=               like https://ms-xxxx.fra.meilisearch.io
MEDIA_DISK=media
MEDIA_SCANNER=hosted

MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=smtp.resend.com
MAIL_PORT=465
MAIL_USERNAME=resend
MAIL_FROM_ADDRESS=              an address of your verified domain
MAIL_FROM_NAME="Na Live Support"
OPS_ALERT_EMAIL=                your own address: you get an email when something stops, and when it works again;
                                set it BEFORE the deployment, or deploy again after it

TELEGRAM_WEBHOOK_BASE=https://support.yourcompany.com
EGRESS_OFF=ai,sms
```

Laravel Cloud uses another log channel (`stderr`) while it builds. That is normal: the running app reads
`LOG_CHANNEL`, `LOG_STACK` and `LOG_LEVEL` from its `.env` file, so it uses `laravel-cloud-socket`, as
written here. In `ops:doctor`, the line `log cleaner` shows which one is in use.

**Search by meaning for the AI: not set up, and nothing to do for the start.** The AI finds a knowledge base article by
the words of the question. Our Docker stack also has a small service that compares the meaning (`sidecars/embeddings`);
this host has none. When AI is allowed without it, `ops:doctor` shows a `WARNING` at `AI: search by meaning`: the AI then hands
over to a person more often, it does not invent. To add it later, the folder must run as an application of its own on Laravel Cloud
(**not tried yet**, so how much memory it needs there is not measured), with the secret `EMBEDDINGS_KEY` there. Then set here `AI_EMBEDDINGS_BASE_URL`
(`https://….laravel.cloud/v1`) and the secret `AI_EMBEDDINGS_KEY` with the same value, and deploy. Within an hour the published articles get
their vectors, twenty for each company an hour. An address of another company is refused (ADR 0087).

Leave out every line you do not need. The words on the right are explanations; do not type them.

**Only when SMS is switched on later:** links in SMS use a name that leads to this platform. The platform's own address works without a
setting. For a shorter name (for example `s.yourcompany.com`): connect it first at **Domains**, like the main one, then add
`SMS_LINK_HOSTS=s.yourcompany.com` and deploy. After that it can be chosen in the SMS settings. A name that is not in this list is refused,
so that no customer gets a link that opens nothing. Delivery reports of the SMS gateway come to `APP_URL` by themselves.

**Do not set:** `DB_URL`, `EGRESS_MODE`, `TRUSTED_PROXIES`, `MEDIA_SSE`, `AWS_TEMPORARY_URL`. Laravel
Cloud needs none of them, and some would break a protection.

**Webhook destinations** (Backoffice > Workflow > Automation rules > Webhook destinations). An admin adds the address there, but
the platform sends only to hosts on its own list. For a new host, add one line to `config/egress.php` (`'crm.example.com' =>
'webhook'`) and the same host to `docker/egress-proxy/filter`, and deploy. Until then the screen says that the platform does not
send to this address yet.

**Never add `-pooler` to `DB_HOST`.** The platform refuses to start with it, because it keeps the
companies apart with a setting that belongs to one direct connection.

### Secret settings (Organization > Settings > Secrets, then link them to the environment)

Laravel Cloud never shows a secret again after you save it.

| Name | Where it comes from |
|---|---|
| `DB_APP_PASSWORD` | make one: 40 random letters and digits |
| `DB_MIGRATOR_PASSWORD` | make another one |
| `DB_PLATFORM_PASSWORD` | make another one |
| `REDIS_VOLATILE_PASSWORD` | credentials page of `na-volatile` |
| `REDIS_DURABLE_PASSWORD` | credentials page of `na-durable` |
| `MEILISEARCH_KEY` | Meilisearch: the **Default Admin API Key**, not the master key |
| `MEDIA_SCANNER_KEY` | attachmentAV: the API key for the EU region |
| `MAIL_PASSWORD` | Resend: an API key that may only send |

Make the three database passwords in your password manager. Only letters and digits, at least 32
of them, all three different. The command in step 5 refuses anything weaker.

**Time limits of the two caches — nothing to set.** Every ATTEMPT to open a connection to a cache waits
at most 10 seconds; one call can make several attempts, so while a cache cannot be reached at all one
call can take about 40 seconds before it fails. An answer may take up to 60 seconds, in a web request 14: a cache that is slow for some
seconds is not dead. A connection that broke without a word is found after a quiet time by a short
question with its own limit of 1 second, and replaced. These are built-in defaults. Only if a cache
host needs other values, add `REDIS_CONNECT_TIMEOUT` and `REDIS_READ_TIMEOUT` (seconds) to the plain
settings; for both, an empty value or zero is ignored and the default counts. Do not set the first one
to a few seconds: it includes the TLS handshake, and a cache that is slow for a moment would then make calls fail.

**Time limits of the connection to the database — nothing to set.** Opening a connection waits at most 5 seconds. A
connection that died without a word is noticed after about 20 seconds, and the next question gets a new one. A slow
query is not cut, also when the line is disturbed for some seconds. Only if a host needs other values, add
`DB_CONNECT_TIMEOUT`, `DB_TCP_USER_TIMEOUT`, `DB_KEEPALIVES_IDLE`, `DB_KEEPALIVES_INTERVAL` and `DB_KEEPALIVES_COUNT`
(seconds, the last one a number) to the plain settings. A value that cannot be used is ignored, and the log names it (ADR 0052).
These are the limits of OUR side. The database host needs its own ones: keep-alive questions, and an end for a session that
sits idle inside a transaction (`idle_in_transaction_session_timeout`); otherwise a session that nobody owns any more keeps its locks.
So a reply that is sent again right after such an error waits until the server has given the old session up.

---

## 5. The first deploy

1. Check that both deploy commands from step 3 are there. Press **Deploy**.
2. Open the log of the deployment. **You should see** lines that start with `OK`, no `PROBLEM`, and
   then the table updates. The passwords are never shown.
3. Remove `php artisan db:provision-roles` from the deploy commands. Leave the `migrate` line.
4. Optional, but safer: add two custom settings, `DB_USERNAME=app` and `DB_PASSWORD` with the same
   value as `DB_APP_PASSWORD`. Then the owner login of the database is no longer inside the app.
   Take them out again whenever you need `db:provision-roles`.
5. Press **Deploy** again.

`db:provision-roles` may be run again at any time. It repairs the logins and sets the passwords from
the settings. It is how you change a database password: change the secret, put the line back for one
deploy, then remove it.

## 6. Check everything

Open **Commands > Open console** and run:

```
php artisan ops:doctor
```

It tests every service by using it, and leaves nothing behind. Each line begins with:

- `OK` — works.
- `WARNING` — works, but read the sentence.
- `PROBLEM` — does not work or is not safe. The sentence says what to do. Start with the first one.

The first time, run it with your own address to get one real test email:

```
php artisan ops:doctor --mail-to=you@yourcompany.com
```

Expected in the beginning: `WARNING Telegram: No bot is connected yet`. If the queue cache gives a
`WARNING` about saving every change to disk, read ADR 0028; the pilot can run with it.

### See that an alert email really arrives

Do this on the first day. It stops nothing, so you can do it at any time, and as often as you like.

1. **Commands**: `php artisan ops:doctor --test-alert`. **You should see** `Asked for one test email.`
2. **You should see** an email that says "this is only a test", usually within 2 minutes, right after a deployment within 6. Look in spam too.
3. If no email comes: run the same command once more after 10 minutes. It says what happened to the last one. Then tell the developer.

### Switch on the repair for messages without a ticket

A customer message whose background jobs were lost gets its ticket from a repair that runs every minute.
A customer who comes back after an earlier ticket ended is included: the old ticket is opened again, or a new
one is made, as it would have been without the loss.
It also finishes the hand-over of a customer with a gambling problem that the AI saw, when that hand-over
stopped half-way. That is one more reason to switch it on.
It is **off** after a deploy, so that it cannot open tickets for old chats before you have looked.

1. In the console run `php artisan conversations:ticketless-sweep --dry-run`. It changes nothing and
   prints, for each company, how many customer messages of the last 24 hours were not handed over: they have
   no answer and no ticket that was open after the message, or the AI saw a gambling problem and that hand-over is not finished. Not counted:
   a chat that already has the flag and still has another open ticket. It is taken when that ticket ends.
2. If the number is what you expect (on a new system: 0), add the setting `TICKETLESS_SWEEP_SCHEDULED=true`
   and deploy again. If it is large, ask before you switch it on: each of those chats gets a ticket, or its old one is opened
   again. A chat of the
   second kind gets what is still missing of the flag, the fixed help text and the ticket. Nothing is sent twice,
   and beside an open ticket no second one is made.

## 7. Start the first company

```
php artisan tenant:create --name="Company name" --admin-name="Your Name" --admin-email=you@yourcompany.com
```

You get an email with a link. Choose a password and turn on two-factor sign-in. Then connect the
Telegram bot in the admin screens; that is the only place where its token is typed.

**Three checks before real customers:**

1. **Your own address.** Sign in and open the page with your signed-in devices (Security > Devices). The
   address there must be the one you see at a "what is my IP" page. If not, stop and report it.
2. **A message both ways.** Write to the bot from a phone, answer in the inbox, see the answer.
3. **A photo.** Send one from the phone. It must appear in the inbox after some seconds.

Run `ops:doctor` once more. The bot must show `OK`.

### Customers with a gambling problem: your agents must flag them by hand

**While AI is off, the platform does NOT notice these messages by itself.** A customer who writes
"I cannot stop, I lost my rent" gets the normal first answer and waits in the normal queue. A person
must see it and act. Tell every agent this before the first day.

**Before the first day, give the right to your agents.** At the start only the **Super Admin** role may
see or set this flag; other people do not even see the button.

1. Open `https://support.yourcompany.com/admin/roles`. Press **Edit** beside the role (for example *Agent*).
2. Turn on **See RG flags** and **Set RG flags**. Save. If it says *Waiting for approval*, a second
   admin must approve it.
3. Do this for each role that answers customers. Check it with a normal agent's login.

**What the agent does when a customer shows a gambling problem:**

1. Open `https://support.yourcompany.com/customers`, search for the customer and open the profile.
   (The inbox has no link to this page yet, so save it as a bookmark.)
2. Go to **Responsible gambling**, write the reason, and press **Set RG flag**.
3. Go back to the ticket and press **Escalate…**, so that a supervisor looks at it now.

**The flag does not move the ticket that is already open.** It works from the customer's next ticket:
that one goes to the **Responsible Gaming** queue. So step 3 is needed. Make sure that somebody is a
member of that queue: `https://support.yourcompany.com/admin/organization`.

---

## 8. Every day

- **You get an email when something stops,** and one when it works again. The scheduler runs `ops:doctor` every minute
  and writes to `OPS_ALERT_EMAIL` for each `PROBLEM`, not for a `WARNING`. When the setting is empty, nobody is told.
  Set it **before** a deployment, or deploy again after it: the platform reads its settings only then.
  A message, a chat or a disconnected phone that nobody repairs within 24 hours becomes a `WARNING`, without a second email. When the
  same parts go on and off all the time, you get four emails and then one an hour about all of it.
  Each of these emails leaves one line in **Logs**: `ops:doctor handed an alert email to the mail server`, with the names of
  the lines that started or ended and the number of addresses, never the address.
- **Ask from outside too.** When the scheduler or the fast cache stops, no email can come. So give this address to an
  outside uptime checker (every minute, alarm on any answer that is not 200):
  `https://support.yourcompany.com/health/platform`. It answers only `ok`, or `bad` with code 503, when the workers, the
  event relay, the send lines, the scheduler, the database or a cache stopped, or when no event moves. Then run
  `ops:doctor`. It answers one address 60 times a minute at most (then code 429).
  Do **not** use this address as the health check of Laravel Cloud (step 3): it would restart a web server that is fine.
- **Once, the day after the first deployment with the alarm in the background:** open the numbers of the **Worker cluster** and look at the
  memory. Good: the line stays flat. Not good: it goes up hour after hour; then ended runs of the alarm stay behind. Tell the developer. Where a
  command can be run on that machine, `grep -l "^State:.Z" /proc/[0-9]*/status | wc -l` must say 0, or a small number that does not grow.
- Run `php artisan ops:doctor` by hand always after a deploy, and when you want to read the warnings.
- After a deploy, compare the versions with the image the tests ran on: `php -r 'echo PHP_VERSION, " ", phpversion("redis");'`
  should say PHP 8.4 and phpredis 6.4.0 (`docker/app/Dockerfile`). If the host has moved to another version, tell the
  developers before the next change to the cache code.
- **A new version:** press **Deploy**. Customers do not notice it. The deploy runs the table updates.
- **One time only, after the first deploy with the command `inbox:search-refresh`:** open **Commands > Open console** and run
  `php artisan inbox:search-refresh`. It answers with one line for each company, `... ticket(s) queued`, and ends with
  `inbox:search-refresh complete`. The work itself is done in the background, about five tickets a second in our test. Then run
  `php artisan queue:monitor redis:search` again and again until it shows `[0]`, and `php artisan queue:failed`: it must show
  no new line with `IndexSearchDocuments`. Then it is done. **Choose a quiet hour:** search answers all the time, but while
  this runs every new message and ticket waits behind it before search finds it. How long: the number of tickets divided by
  five, in seconds (3,000 tickets: about 10 minutes). **Never start it a second time before the queue shows `[0]`**; after that
  it may be run again.
- **One time only, after the first deploy with `--messages`:** run `php artisan inbox:search-refresh --messages` in the same
  console. Search and the ticket lists then show messages that were edited or deleted earlier as the conversation shows
  them. It answers with one line for each company, `... edited or deleted message(s) queued, ... ticket line(s) read again`. It is
  short, because it leaves the tickets out, and it may be run again. Then look at `php artisan queue:failed`: no new line with
  `FollowSearchMessages`.
- **One time only, after the first deploy with the command `tickets:places-refresh`:** run `php artisan tickets:places-refresh` in the
  same console. Tickets that already wait in a queue get the department of that queue, so that the people of that department see them.
  It answers with one line for each company and ends with `tickets:places-refresh complete`. Choose a quiet hour and wait for the
  `search` queue as above. It may be run again at any time.
- **Logs** are kept for 7 days on the Growth plan.

### Stop or start a company

Open **Commands > Open console**. A company is named by its short id, the one in small letters with dashes (`best-bets`).
`--reason` is written in the audit trail of that company; add `--by="Your Name"` and your name is written there too.

| You want | Command |
|---|---|
| Stop a company, for example because it did not pay | `php artisan tenant:suspend best-bets --confirm-name="Best Bets" --reason="Invoice 7 unpaid"` |
| Let it work again | `php artisan tenant:reactivate best-bets --reason="Paid"` |
| End a company for good | `php artisan tenant:archive best-bets --confirm-name="Best Bets" --reason="Contract ended"` |

- **Suspended:** everybody is signed out and nobody can sign in. Nothing leaves: no reply, no SMS, no webhook, no AI answer.
  What customers write still arrives and is kept in full for 30 days; after that only the number of messages is kept. When the
  company works again, what waited goes out by itself: replies within a minute, SMS within three minutes, webhooks within 15 minutes.
  A reply that waited so long that Telegram does not take it any more is shown to the staff as not sent.
- **Archived** cannot be taken back. All keys of the company stop working, so its bot and its chat window no longer answer.

### Read-only mode, for an emergency

For the day when something looks wrong with the data and nobody may change anything until it is understood:

```
php artisan tenant:read-only on --all --reason="Looking into a fault"
php artisan tenant:read-only off --all --reason="Solved"
```

For one company write its short id in place of `--all`. While it is on, staff can sign in, read and sign out. Every button
that changes or sends something answers that read-only mode is on, and a yellow line at the top of each page says so.
Messages from customers still arrive and are saved. It does **not** stop the work in the background: replies written before,
automation and AI go on. The company itself can still switch the AI off and cancel a group SMS. To stop everything, suspend the company.

| What you see | What to do |
|---|---|
| Photos stay "scanning" | `ops:doctor`, line `virus scanner`. Usual cause: the monthly number of scans is used up. Such a photo is never let through; after 15 minutes staff see a mark, and the customer must send it again. |
| A customer cannot send a file | Files over 10 MB are refused, because the scanner cannot take them. The customer is told. |
| `ops:doctor`, line `AI: search by meaning` | A `WARNING`, never a `PROBLEM`: the AI finds articles by words only. See step 4. |
| `ops:doctor`, line `AI: photos and voice messages` | A `WARNING`, never a `PROBLEM`: AI is allowed, but nobody is set who can read these files. The AI says that it cannot open them, or hands over. ADR 0088 says what is needed. |
| Replies do not leave | `ops:doctor`, lines `message lanes` and `waiting replies` |
| `ops:doctor`, line `gambling-help decisions` | AI decided that a customer needs gambling help, and the customer was not marked. The line names companies and numbers, never the customer. The repair of section 6, "Switch on the repair for messages without a ticket", does the rest for the last 24 hours in an active company. For older ones, for a paused company, and when the customer or the chat is blocked, ask the developer. "Marked now or earlier, but without a ticket" is only a `WARNING`: the chat may have another open ticket. |
| `ops:doctor`, line `people for gambling help` | In these companies no active person has the permission `customers.rg_flag.view`, so the marks and alerts of these customers are on nobody's page. Give it to one person whose role reaches the customers. |
| Nothing changes on the screen by itself | line `live updates` |
| Page says 426 | The site was opened without https |

## 9. Backup and restore

| Data | Backup |
|---|---|
| **Database** (companies, customers, messages, tickets, audit) | Laravel Cloud keeps every change for **7 days**. You can go back to any minute. |
| **Photos and files** | **No backup.** Laravel Cloud describes none for buckets. A deleted file is gone. |
| **Search** | not needed; it can be made again from the database |
| **Caches** | not needed; but the queue cache holds waiting work, so never empty it by hand |
| **`APP_KEY` and secrets** | your password manager. Do this today. |

All of this is inside one Laravel Cloud account. If the account is lost, the backup is lost too. For
a second copy at another place, somebody with the rights must run this from their own computer once a
week, with the *owner* login from the database page, and keep the file encrypted:

```
pg_dump --format=custom --no-owner --file=na-live-support.dump "host=… dbname=… user=… sslmode=require"
```

This weekly copy is not automatic. It is not built.

### A planned restart of the database

Before you restart or resize the database: open **Commands > Open console** and choose the **Worker cluster**. Run
`php artisan horizon:pause`; it answers `Sending USR2 signal to processes`. (`No processes to pause` means: this is not
the Worker cluster.) Wait 5 minutes, the longest job may run that long. Restart, and run `php artisan horizon:continue` in the
same place when the database answers again. The jobs wait in their queues
meanwhile. A message that comes in during the restart is refused, and Telegram sends it again. Without the pause the
queue workers wait by themselves (ADR 0054); the pause only spares the jobs that run at that moment.

### Restore the database

1. **Write down the minute** you want to go back to. Everything written after it will be lost.
2. Press **...** beside Deploy, then **Stop**. The whole platform stops, so nothing writes. Telegram
   keeps new messages for a while and sends them again later.
3. **Organization > Resources > Databases > (cluster) > Backups > Restore point-in-time.** Choose the
   time and a new name. This makes a **new** cluster; the old one stays as it was.
4. Attach the database of the new cluster to the environment.
5. Remove `DB_USERNAME`/`DB_PASSWORD` if you added them in step 5.4. Put
   `php artisan db:provision-roles` back as the first deploy command. Start the environment again from
   the same **...** menu; that is a full deploy.
6. Run `php artisan ops:doctor`. The line `stored secrets` proves that `APP_KEY` fits this database.
7. In the console run `php artisan kb:index-rebuild` only if search shows wrong articles. Remove the
   `db:provision-roles` line again. Delete the old cluster only after a few days.

**Practise this once before the first real customer.** It has not been practised on Laravel Cloud.

## 10. Go back to the version before

**First let the search queue become empty.** Versions from before 28 December 2026 do not know this
queue (ADR 0034). Work that still waits in it then stays there, and those messages, customers and
articles cannot be found with the search. Open **Commands > Open console** and run:

```
php artisan queue:monitor redis:search
```

Repeat it until the line `[redis] search` shows `[0]`, then go on at once: new messages add new work. After a
busy moment this can take some minutes. If you must go back immediately, do it: customers still get their
answers, nothing in the queue is deleted, and the work is done when a newer version runs again.

1. **Deployments > the previous deployment > the arrow beside Redeploy > Roll back.** This takes back
   the code *and the settings* of that day. It works only for the one deployment before the current.
2. For an older version: open it and press **Redeploy**.
3. Run `ops:doctor`.

**Going back does not undo table updates**, and it does not need to: our updates only add, and remove
nothing in the same version (CLAUDE.md C-12). Never run `migrate:rollback` or `migrate:fresh` here;
the second one deletes everything.

If the data itself was damaged, use step 9 instead.

## 11. What is different from our own Docker stack

- The list of allowed addresses is checked **inside the app**, not by a separate machine. That is
  weaker: it stops mistakes and bad links, not a program an attacker has taken over (ADR 0030).
- Files up to 10 MB instead of 25 MB.
- Knowledge base articles are found by their words, not by their meaning, until an embeddings service is set (ADR 0087).
- The AI cannot read receipt photos or hear voice messages until a provider for them is chosen (ADR 0088). A person sees and hears them as always.
- When AI is off, the first automatic answer still says "I'm an AI assistant" and then hands over to
  a person. CLAUDE.md N-08 forbids removing that sentence.
