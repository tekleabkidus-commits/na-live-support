# 0054 — Queue jobs wait for a database that is away

## Status
Accepted — decided through the advisor session, 2026-12-31. Adds no dependency, no setting and no table. Builds on ADR 0052.

## Context
A queue worker counts a try in the moment it takes a job. Every job of a company needs the database in its first step, so
while the database is away a job uses its tries without having done anything. Doc 04 wants a message the channel was told
"accepted" for to be stored once (FR-10, FS-05), in the order of receipt (FR-07), also in a burst (SS-01).

## Decision
1. **No job is taken while the database is away** (`DatabaseGate`). The worker's loop asks before it takes a job. A good
   answer counts for 5 seconds; after a job that met a database that is away the worker asks before the next one. The
   question always goes over the one session of the process, the one its jobs use too: it makes no new connection while
   that session lives. A process opens this session at its start now, not with its first job. "Away" is every failed connection, whatever the server says
   (refused, no answer, starting up, shutting down, no free connection), and a line that was cut (`DatabaseAway`).
   A missing table or a wrong query is the job's own fault.
2. **A job in hand goes back to its place, with its old number of tries, in one step** (`PatientRedisQueue`,
   `WaitsForDatabase`). Each job gets a number from a counter of its queue when it is taken for the first time; jobs that
   go back stand in the order of these numbers at the front. No clock decides (C-11). Before that step the job is
   reserved for its worker; a worker that dies leaves it so, and it comes back after `retry_after` as today. If another
   worker has it already, nothing is put back. When Redis does not answer in that moment, the step is asked once more, and
   the worker then leaves the job alone: it is back already or still reserved, never in the queue twice.
3. **What goes back:**
   - every job that uses `TenantAware` and whose own work had not begun (not `ProvisionTenant`, which binds its company itself);
   - never a job whose work was finished, when only the company of the session could not be cleared: it is done;
   - when its work was cut in the middle, only a class on `SafeToRunAgain::WHY`: a second run from the start, at any
     later moment, ends like one run. The list gives the reason for each (reading a photo or a voice message asks the AI provider again, and pays again). The other consumers of `ConsumerRegistry` stand in
     `ORDINARY_TRIES`; a new consumer must be put into one of the two, or a test is red.
     They use one try, as after any error, and the next one comes only when the database answers.
4. **A job that breaks the connection by itself does not go round for ever.** After 5 cuts of its own work it uses its
   tries like any other job and ends where it always ended (a message of a customer: parked with its content). The bound is a number and not a
   time, because a time would also run out in a long outage; and it is counted only while the database answers in between.
5. **The question "closed for maintenance?"** comes before the gate, and its answer can stand in the database. For the two
   commands of a queue worker, "cannot be asked, the database is away" is "take no job now"
   (`PatientMaintenanceMode`), also in the first line of a worker that starts meanwhile. Everywhere else the
   answer is as before. The mark can stay where it is, in the database.
6. **No company stays behind (N-01).** A job that could not clear up leaves its company bound, so that the record of its
   failure can name it (C-14). Before the waiting worker opens its next session, that company is taken away.
7. **`NormalizeInbound`** also makes up for what follows the save (the media of the message) when it was given back.

8. **The replies of one chat leave in the order they were written** (FR-15). The job that puts a reply into its lane
   (`EnqueueOutboundLane`) touches only Redis, so it goes back like every job whose work had not begun. But four processes can finish the jobs of
   one chat in any order, so the order does not come from the jobs: before the one lane worker of a company sends a
   reply, it asks the database for an older one of the same chat that is `queued` (not tried yet), and sends that first. This is safer than the
   place of the job, because it also holds when a job is late or lost. Not brought in front: a reply older than a day, a later part of a long text
   whose first part is not sent, and a reply without job and entry that a newer one has passed; `LaneRepair` marks that one as failed, for a
   person to decide. A reply that a person has sent again is not marked so, however long its job waits.
   - *Why in the lane worker:* it is the one place of a company where replies leave one after the other. The order of the
     rows is fixed when they are saved; the order in which jobs end is not, with or without an outage: with four processes and no
     outage, 5 of 40 replies written one a second changed places, and 8 of 40 at one every 0.4 seconds. With the question it was none.
   - *What it costs:* one read for each reply the worker looks at, through the index `messages_outbound_pending_index` (company, state, time),
     which holds the few replies that wait: 0.02 ms for each month's table in the plan below. When there is an older one, one or two reads more.
   - *It holds no chat for ever.* The older reply becomes the head of the lane, and the rules for a head are the same as before: when its
     send fails, the lane waits for its next try, for ten minutes at most, and then the newer ones go (FR-15, AC-03). A test plays these ten minutes.

   ```
   Index Scan using messages_2026_12_tenant_id_delivery_state_created_at_idx on messages_2026_12 (actual time=0.018..0.018 rows=0 loops=1)
     Index Cond: ((tenant_id = …) AND (delivery_state = 'queued') AND (created_at >= (now() - '24:00:00'::interval)))
   ```

## Horizon
- **A waiting worker is not killed.** The time limit of Horizon belongs to a job, and a waiting worker has none. It asks
  every 3 seconds.
- **Horizon is stopped during the wait (a deployment):** the jobs are in the queue and nobody holds one. A database that refuses:
  the workers end at once (2 seconds). A silent one: a worker that is asking ends when the line gives up (about 20 seconds, ADR
  0052) or when the platform's time to end is over; it holds no job. New workers start, ask, and wait.
- A job in hand when the stop comes is finished or given back first; if the time to end is too short, it comes back after `retry_after`.
- `queue.database_away` and `queue.database_back` are written once per process and outage, `queue.job_given_back` at each return; one job can return more than once.

## What was measured
The whole stack, 4 processes for `telegram-in`, six chats that go on writing, and an update that is refused is sent again
as Telegram does. Afterwards: every accepted message stored once, one ticket for each chat with its queue and its row in
the list, one welcome for each chat. The runs stand in `docs/evidence/jobs-wait-for-database/runs.txt`.

| The database | accepted | missing / twice | queue empty after | neighbours that changed places |
|---|---|---|---|---|
| refuses for 90 s | 236 | 0 / 0 | 6 s | 1 |
| the same once more, on the last state | 250 | 0 / 0 | 6 s | 2 |
| refuses for 150 s | 232 | 0 / 0 | 4 s | 0 |
| refuses for 10 minutes | 241 | 0 / 0 | 6 s | 1 |
| is silent for 90 s | 234 | 0 / 0 | 6 s | 1 |
| is restarted | 210 | 0 / 0 | 6 s | 3 |
| is killed, and recovers | 213 | 0 / 0 | 1 s | 0 |
| refuses for 60 s, Horizon stopped and started in the middle | 237 | 0 / 0 | 4 s | 2 |
| refuses for 60 s, the maintenance mark in Redis | 236 | 0 / 0 | 43 s | 2 |
| healthy, 90 messages waiting at once (three runs) | 270 | 0 / 0 | | 2 |

"Queue empty after" is counted from the end of the traffic, 8 seconds after the database was back. In the 10 minutes the
worker processes stayed alive (21 of the 27 counted before were still there, and Horizon ends some by itself when less is to do). Horizon stopped in 2 seconds.

**The replies of staff.** One person writes to one chat, and only the queue workers lose the database (`replies.txt`):

| The database of the workers | replies | sent | twice | out of order |
|---|---|---|---|---|
| refuses three times for 3 s | 40, one a second | 40 | 0 | 0 |
| refuses twice for 5 s | 40, one a second | 40 | 0 | 0 |
| refuses for 12 s | 40, one a second | 40 | 0 | 0 |
| is silent twice for 5 s | 40, one a second | 40 | 0 | 0 |
| is silent for 12 s | 40, one a second | 40 | 0 | 0 |
| is silent for 30 s | 40, one a second | 40 | 0 | 0 |
| refuses for 12 s | 80, three a second | 80 | 0 | 0 |
| refuses for 60 s | 80, one a second | 80 | 0 | 0 |

**When all is well.** New and old code in turns, 600 messages that wait: 71 and 78 messages a second with this change, 82 and 75
without; 67 and 61 new connections against 59 and 80 (`speed.txt`). A process opens one connection more when it starts, none per job.

## Consequences and limits
- **Known limit: the order of a customer's messages with several processes.** The queue keeps its order. Two messages of one chat that wait next to
  each other can be handled at the same moment by two processes, with or without an outage (last line of the first table). When only ONE process
  loses its line without a word, the message in its hand comes after those that the others took in these 20 seconds. That needs a rule of its own for each chat.
- **A cut line and the server.** The server notices a cut line later than we do. Until then a transaction that was cut keeps its locks, and the next
  jobs of that chat wait for them; nothing is lost. The 43 seconds in the table fit this. The session also counts among the free connections until then.
- **The download of a photo or voice message** waits like every other job. It has a single try: one that is cut in the middle of its
  work ends, and `conversations:media-sweep` sends the file in again. Another job with one try that is not in
  `SafeToRunAgain::WHY` ends as after every error, `WebhookDeliveryJob` for example.
- **Not covered:** what does not use `TenantAware` keeps its tries as they are when it is in hand at the moment of the cut: mails,
  pushes to the browser, the jobs of the platform, and `IndexSearchDocuments`, `PersistAiDecisions`, `CustomerExportJob` and `RestructureJob`. Like all others they
  are not taken afterwards.
- The queue `broadcasts` gives a job 15 seconds, less than a silent line needs to give up. A job taken there in the last
  seconds before the silence can come back after `retry_after` instead, with one of its tries used.
- A database that confirms every packet and answers nothing is not noticed (ADR 0052): a worker that asks it waits until that line ends.
- A failed job that is started again by hand keeps the number of its cuts.
- The queue `redis` no longer supports `block_for` (it was not used): the way a job is taken is our own script now. It is
  the framework's, and the number.
- A message that comes in while the database is away is refused, not accepted; Telegram sends it again.

## Alternatives rejected
- **To wait inside the job:** the time limit of a job (60 s) and `retry_after` (90 s) end before an outage does, and then two workers have it.
- **More tries, longer pauses:** a number for the longest outage would have to be guessed, and later messages overtake.
- **The framework's `release()`:** it counts the try and puts the job behind everything that waits.
- **To pause Horizon from outside:** right for a planned restart (deploy guide), too late for one nobody planned.
