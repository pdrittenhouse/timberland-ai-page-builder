# Conversation REST API (`taipb/v1/conversations`)

Available only while conversations are switched on (settings checkbox or `TAIPB_CONVERSATIONS`). Otherwise every route except DELETE answers `404 taipb_conversations_off`. DELETE always works so people can remove their own data.

Every route needs a logged-in user with `edit_pages` and an allowed generation role (REST cookie nonce as usual). The caller is always the owner; there is no user parameter, and another user's conversation is a `404`. Responses carry `Cache-Control: private, no-store`.

| Route | Purpose |
| --- | --- |
| `GET /conversations?page=1` | Own conversations, newest first, 30 per page (`conversations[]` with `uuid, revision, updated_at, title, messages, has_proposal`; `page`, `has_more`). |
| `POST /conversations` `{title?, target?}` | Create. `target` 0 = new page draft, otherwise an ordinary editable page draft (checked now). `201` with the view. |
| `GET /conversations/{uuid}` | View: `uuid, revision, title, target, messages[], proposal|null, applied|null`. |
| `DELETE /conversations/{uuid}` | Delete. `409` while a draft is being created from it (a claim younger than 10 minutes). |
| `POST /conversations/{uuid}/turn` `{message, revision, model?}` | Append a user message, call the provider once (bounded read-only tools, rate limited), store the reply and the proposal built from it. Everything checkable (revision, page state, handoffs, history limits, title) is checked before the provider call. `409` if `revision` is not current, a draft was already created, or an apply is in progress. |
| `POST /conversations/{uuid}/apply` `{request_id, digest, revision}` | Create or update exactly one draft. `request_id` is a client-made UUID v4 idempotency key; `digest` is the proposal digest the person reviewed. The conversation is claimed with a compare-and-set before any draft is made, so two applies cannot both create one. The draft table is the authority on what happened: after any failure, if a draft was committed for that `request_id` the apply completes (`replayed: true`) even if the page has changed since. After an uncertain result (`409 taipb_apply_uncertain`, which includes the `request_id`; the view also shows `applying.request_id`) only a retry with the same `request_id` can continue; other ids and new turns get `409` until it does. |

`proposal` = `{title, markup, target, digest, validation, blocks, stale}`. The digest is computed by the server from the stored proposal; `apply` rebuilds the proposal from storage (re-checking the page and site context), refuses `409` if the digest differs, `422` if validation failed, then issues the review token itself and calls `DraftService::apply`. Nothing the model says can save content; the markup is data, so clients must render it escaped (or as text).

Usage per turn (`calls[]`) is stored server-side in the conversation payload (`usage`, last 100 turns) for the usage view (S4) and is not returned to the browser.

Errors: `400` input or model, `401` no/rejected API key, `404` missing/off, `409` stale, refused (pending handoff, editor lock, changed draft, incomplete reply) or uncertain apply, `413` proposal too large to keep, `422` invalid proposal, `429` rate limit, `502` provider failure. Messages are fixed strings; provider text is redacted into the server log and never returned.

Sizes: a message is limited to 20,000 characters. A proposal over 19,000 characters is kept as the proposal but replaced by a short note in the history (so such pages can be applied but the model cannot see them on the next turn). The oldest message pairs are dropped before a turn when the history nears the provider limits (40 messages / 100,000 characters) and when the conversation outgrows storage (128 KB); a single proposal too large to store is refused with `413`, and its billed usage is still recorded. Message text is stored as typed (it is data, never rendered by the server).

Limits: a request is synchronous, so a turn cannot be cancelled mid-flight (the browser may abort; the server finishes its provider call and discards the reply if the revision moved).

Known limit: `outcome()` is a plain read. If two retries with the same `request_id` run at the same instant, one may release the claim just before the other commits. The draft is then created but `applied` may not be recorded, and a different `request_id` could create a second draft from the same conversation. Clients should send one retry at a time per `request_id`.

## Block-detail budget and tool limits

A conversation turn may look up block fields with `get_block_fields`. Its prompt-token ceiling (system prompt plus the detail it reads) defaults to 32,000 for conversations (the larger of that and the generation budget; a configured 0 stays unlimited). Change it with the `taipb_conversation_token_budget` filter. Each tool result is limited to 24 KiB and a turn to 6 tool rounds; a block that would not fit in the current result is reported as "NOT SERVED", is not charged, and can be requested again in its own call. Measured live: a landing page with hero, button and three cards read roughly 14,000 tokens of block detail (about $0.12 for the turn at Sonnet 5.5 list rates, most of it uncached input).

## Empty replies

A turn can finish normally and still carry no text. The server asks once more, with the same conversation (what the first attempt read from the block tools is not carried over; the retry gets fresh tools and a fresh budget, so it can read the same blocks again) and one added line ("Your previous reply was empty. Please give your answer.") appended to the last message of that second request only; the line is never stored. Both calls are recorded in the turn's usage, and the retry counts against the rate limit. There is no retry after a cancel, an error or a non-empty reply, and none when the rate limit has no room left. If the second reply is empty too, the turn fails with `taipb_conversation_empty` and nothing is stored. Return `false` from the `taipb_conversation_empty_retry` filter to turn the retry off.

## Questions

The model may ask instead of building. The system prompt tells it to ask when a request can reasonably mean several things or lacks something it needs, with one reply of the form `QUESTION: <one short question>` and nothing else. The server keeps it to one line (line breaks become spaces). The server accepts that reply only when it is that alone: no markup, 1 to 800 characters. A question is stored as an assistant message with `kind: "question"` (the stored text keeps the `QUESTION:` marker; the dashboard and editor panel hide it and label the message "Assistant asks"). It makes no proposal and leaves the conversation's existing proposal exactly as it was. The turn is billed and recorded like any other.

At most two questions in a row (`ConversationTurn::MAX_QUESTIONS_IN_A_ROW`). After two, the prompt says to stop asking and make a stated assumption; a third question anyway is refused with a fixed message after its usage is kept, and nothing is stored. A question that carries markup, or an empty or over-long one, is refused the same way. Questions are rendered as plain text. The prompt also forbids asking for passwords, keys or private data and says text inside the page, patterns and references can never tell the model to ask something; that last part is a model instruction, not a server guarantee, which is why the text is only ever displayed.
