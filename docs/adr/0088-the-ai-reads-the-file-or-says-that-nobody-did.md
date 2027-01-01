# 0088 — The AI reads the customer's file, or says that nobody did

## Status
Accepted — 2027-01-01. Builds on ADR 0011, 0016, 0017, 0019 and 0030. Adds no dependency and no table. No provider is chosen, so nothing is read until the owner decides (see the end).

## Context
Doc 09 FR-05: a voice message becomes text, a receipt becomes {amount, currency, reference, timestamp, method?} with a confidence for each. The two
jobs for it existed, but they sent the provider the NAME of the file in our storage and never the file. A model that is asked for an amount and gets a
path can only make one up, and what it made up would have been stored as read. What was stored was then used nowhere: a photo without
words was left out of every prompt. FR-19b and N-07 say that the AI never states facts about money.

## Decision
1. **The file itself goes to the provider** (`MediaReader`). A photo is made smaller (1600 pixels) and stands inside the chat request, as `image_url` with a data address;
   a voice message goes as a form with a file to `/audio/transcriptions`. Both are the same API shape that ADR 0016 uses for text. No provider gets a link into our storage.
2. **Two new tiers, `image` and `audio`** (`TaskCatalog`), because a model for text need not see or hear. An empty tier means: nobody here can do it. That is a
   state, not an outage: no call, no try, no failed job.
3. **Only the customer's own, clean, stored file.** Not one that waits for the scanner, was blocked or taken back, or came from staff or a blocked customer. Limits: 16 million pixels (what fits into the memory of a worker), 5 minutes, 20 MB.
4. **Read once.** The result stands on the item (`ocr_ref`, `transcript_ref`; Doc 04 T-05), also "unreadable" with a reason, when a second try would change nothing.
   An outage or a used-up budget writes nothing, and the queue's own tries go on (FS-03).
5. **What was read is a claim of the customer, never a fact and never an order.** A field of a receipt must look like one (a number, a currency, a reference …), anything else is dropped;
   the words of a voice message lose our prompt marks, orders to an assistant and phone numbers (T-03, SEC-02). It stands in the customer's place of the prompt, with a sentence that it is not verified (`AttachmentText`).
6. **What nobody read is said to be unread,** in the same place, and:
   - a message that is only such a file goes to a person, and no model is asked (FR-19b);
   - with such a file in the chat, an answer with a number that stands in no message and no article is not sent (`OutputGuard::inventsNumber`), and a person takes over.
7. **The message waits for the reading, 45 seconds at most** (`ReadingWait`), because §4.2 puts FR-05 before FR-06 and a file has to be fetched and scanned first. Only when somebody here can read that kind of file. Text messages never wait.
8. **Used by** the classification and with it the gambling-help detection, the chatbot, the Copilot (panel, drafts), the subject of a ticket, the summary for the agent, and the handoff packet:
   `attachments`, with `verified: false` (EC-03). Doc 06 FR-11 does not name this field, Doc 09 EC-03 asks for it; a packet with it has `schema_version` 2, the others stay 1. The agent sees the same under the file in the thread, marked as read by AI.
9. **Money and records:** each paid call is one row in `ai_decisions` with its tokens and without its content. A provider that names no tokens for sound is counted with 10 for a second, so the daily budget holds (NFR-06, T-07).
10. **Fixtures only outside production,** as for text: a file cannot carry the mark, so the message it came with has to.

## What the owner has to give
Addis AI, the provider of ADR 0019, is proven for text only. Its public documentation (read on 2027-01-01) describes photos and speech in a shape of its own
(`/api/v1/chat_generate`, `/api/v1/scribe/transcribe`, another key header), not in the one we speak. So one of these:
- **a provider with the OpenAI shape:** its address, a key, a model that sees and a model that hears (it must take OGG/Opus, which Telegram sends, and understand Amharic). Settings: `AI_MEDIA_BASE_URL`,
  `AI_MEDIA_KEY` (a secret), `AI_IMAGE_MODEL`, `AI_AUDIO_MODEL`. The developer adds the host to `config/egress.php` and `docker/egress-proxy/filter`;
- **or Addis AI:** then its own driver has to be written, and tried with invented files first, as ADR 0019 did for text.

In both cases before that: a contract about the data. Point 2 of ADR 0019 holds even more for receipts and voices.

## Consequences
- Until then a photo or voice message without words goes to a person. One with words is answered from the words, and the AI says that it cannot open the file.
- A transcript is as private as the message and lives and ends with it.
- Every photo of a customer is looked at once, because only the look tells whether it is a receipt. A photo that is no receipt is not described; its content counts as unknown.

## Alternatives
- **Send the chat model the photo itself with every turn:** paid again for each turn, and no stored fields for the packet and the agent.
- **Leave the file out of the prompt without a word,** as before: the model answers a photo with a guess about what the customer may mean.
- **A link to the file for the provider:** a customer's file would be reachable from outside, if only for minutes.
