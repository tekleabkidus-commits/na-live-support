# Queue jobs wait for a database that is away (ADR 0054)

Runs with the whole Docker stack (2026-12-31): the real webhook, Redis, Horizon with its production numbers of processes, and Postgres.
Synthetic chats only. `dbaway.py` holds what the programs share.

**Messages of customers:** `storm.py` is the program, `runs.txt` what it printed.
- `refuse`: the machine of the database answers every packet with "refused"; `silent`: it answers nothing.
- `restart`: `docker restart`; `crash`: `docker kill -s KILL`, 20 seconds, start (Postgres then recovers).
- "HORIZON STOPPED": it gets the stop signal in the middle of the wait, and new workers start before the database is back.
- "workers cache database 20" / "cache redis 20": where the maintenance mark stands; 20 worker processes.
- "out of order" names two neighbours of one chat that changed places: the known limit in the ADR.
- The entries under `failed_jobs` are AI jobs: this stack has no AI provider for them.

**Replies of staff:** `replies.py` and `replies.php`, `replies.txt` what they printed. Only the queue workers lose the database. What was sent, and in
which order, is what the stand-in for Telegram received.

**Speed:** `speed.txt`, new and old code in turns, 600 messages that wait. The speed and all runs of `storm.py` but the last came before the
commits about the order of the replies, which change nothing in the queue workers.
