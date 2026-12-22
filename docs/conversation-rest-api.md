# Conversation REST API (`taipb/v1/conversations`)

Available only while conversations are switched on (settings checkbox or `TAIPB_CONVERSATIONS`). Otherwise every route except DELETE answers `404 taipb_conversations_off`. DELETE always works so people can remove their own data.

Every route needs a logged-in user with `edit_pages` and an allowed generation role (REST cookie nonce as usual). The caller is always the owner; there is no user parameter, and another user's conversation is a `404`. Responses carry `Cache-Control: private, no-store`.

| Route | Purpose |
| --- | --- |
| `GET /conversations` | Own conversations, newest first (`uuid, revision, updated_at, title, messages, has_proposal`). |
| `POST /conversations` `{title?, target?}` | Create. `target` 0 = new page draft, otherwise an ordinary editable page draft (checked now). `201` with the view. |
| `GET /conversations/{uuid}` | View: `uuid, revision, title, target, messages[], proposal|null, applied|null`. |
| `DELETE /conversations/{uuid}` | Delete. |
| `POST /conversations/{uuid}/turn` `{message, revision, model?}` | Append a user message, call the provider once (bounded read-only tools, rate limited), store the reply and the proposal built from it. `409` if `revision` is not current (checked before any provider call), or the conversation already created a draft. |
| `POST /conversations/{uuid}/apply` `{request_id, digest, revision}` | Create or update exactly one draft. `request_id` is a client-made UUID v4 idempotency key; `digest` is the proposal digest the person reviewed. |

`proposal` = `{title, markup, target, digest, validation, blocks, stale}`. The digest is computed by the server from the stored proposal; `apply` rebuilds the proposal from storage (re-checking the page and site context), refuses `409` if the digest differs, `422` if validation failed, then issues the review token itself and calls `DraftService::apply`. Nothing the model says can save content; the markup is data, so clients must render it escaped (or as text).

Usage per turn (`calls[]`) is stored server-side in the conversation payload (`usage`, last 100 turns) for the usage view (S4) and is not returned to the browser.

Errors: `400` input, `401` no API key, `404` missing/off, `409` stale or refused (pending handoff, editor lock, changed draft, incomplete reply), `422` invalid proposal, `429` rate limit, `502` provider failure (message is generic; provider text is redacted and not returned).

Limits: a request is synchronous, so a turn cannot be cancelled mid-flight (the browser may abort; the server finishes its provider call and discards the reply if the revision moved).
