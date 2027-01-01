# 0087 — Without an embeddings service, articles are found by their words

## Status
Accepted — 2027-01-01. Builds on ADR 0015, 0016, 0018 and 0030. Adds no dependency and no table; one scheduled command and two environment variables.

## Context
Doc 09 T-05 finds the articles for an AI answer half by meaning (a vector for each piece of text) and half by words. The
vectors come from the embeddings service of ADR 0018, a container of our own Docker stack. The managed host (ADR 0026) has
no such container, and the default address pointed at it all the same. Doc 10 FS-01 says: "embeddings provider down during
index ⇒ publish succeeds for humans, retrieval stays on the prior version". On that host the service was "down" for
ever: no article ever had a first version in the index, so the AI would have known nothing, and every publish ended as a
failed job. ADR 0018 had already promised the other thing: "The app tolerates the sidecar's absence … the keyword half serves".

## Decision
1. **"There is none" is not "it is down".** An empty `AI_EMBEDDINGS_BASE_URL` means that this installation has no such
   service, and it is empty by default on Laravel Cloud (`ProviderRegistry::configured`). Then nobody is called, no circuit
   breaker opens, nothing is tried again. FS-01 stays word for word for a service that is set and does not answer.
2. **Publishing puts the article into the index without vectors** (`PublishPipeline`): same generations, same one-step swap.
3. **Search by words alone takes any word of the question,** the best match first (`HybridRetriever`). The rule beside a
   vector, all words at once, finds nothing for a real question. The small English words that stand in every article do not
   count. This also helps while a service is down (Doc 09 FS-02). Company, audience, language and "AI may use it" are the same conditions as before.
4. **The AI may be switched on without the service.** Doc 09 BR-02 / FR-08 already say what happens when no article is found: the AI
   does not answer from its own knowledge, it asks or hands over. Fewer articles found means more hand-overs, never an invented answer.
   So it is said, not refused: `ops:doctor`, line `AI: search by meaning` (a warning, only while AI is allowed), and the page
   AI > Providers & status.
5. **What waits is picked up once an hour** (`kb:index-refresh`, `RefreshKbIndex`): articles that an outage left `pending` after
   the tries of their own job, and articles without vectors once a service is set. Twenty for each company, one job at a
   time, and it ends at the first one that fails. This is the "retry drains on recovery" of FS-01; until now nothing did it when the tries were used up.
6. **No vector, no paid summary.** The nightly summaries of solved tickets exist only for "similar tickets", so without the service they are not made.
7. **A hosted service is set by the environment:** `AI_EMBEDDINGS_BASE_URL`, `AI_EMBEDDINGS_KEY` (a secret, C-13),
   `AI_EMBEDDINGS_MODEL`. Its answers must have 1024 numbers, the size of the column (ADR 0015); others are refused, not stored.
   The allowlist lets the app reach exactly this address, over https, and only when it belongs to `.laravel.cloud`: our own `sidecars/embeddings`,
   run as a second application. It asks for the key when `EMBEDDINGS_KEY` is set.

## Consequences
- A question that uses other words than the article, or the other language, does not find it.
- "Similar tickets" stays empty without the service.
- **Another company's embeddings service is not possible by a setting.** Article texts and ticket summaries would go there: that needs the
  owner's decision (ADR 0018 ruled "no second egress vendor"), a contract about the data, and a line in `config/egress.php`.
- `EGRESS_OFF=ai` does not stop our own embeddings service: it is not the AI provider. `EGRESS_OFF` is about companies we send data to.
  To stop it, leave its address empty.

## Alternatives
- **Refuse to switch the AI on without it:** no document asks for this, and the pilot would need a server more for a benefit the owner may not need.
- **`FS-01` for ever, with an alert:** it would report an outage of something that does not exist.
- **Keep all words at once:** measured by the test: a normal question finds nothing.
