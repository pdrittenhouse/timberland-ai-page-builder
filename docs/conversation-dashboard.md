# Conversations dashboard (AI Page Builder > Conversations)

Shown only while conversations are switched on, to users who can edit pages and hold an allowed generation role. It is a React app (`src/dashboard`, built to `build/dashboard.js` with `npm run build`; `webpack.config.js` builds it next to the editor bundle) over the REST API in `conversation-rest-api.md`.

What it does: list your conversations (paged), start one, send messages, show the proposal (title, target, validation errors and warnings, blocks, markup as text), and create a draft after you tick "I reviewed this proposal". Delete removes a conversation. Resuming works from the list after a reload. If an earlier apply did not finish, the screen offers to retry it with the same request id.

Safety properties: model output and your own messages are rendered as React text (never as HTML); Create draft is disabled until the box is ticked and while validation fails; the server, not the browser, decides validity, claims the conversation and checks the digest.

Build: `npm install` then `npm run build`. `build/` is committed, like the editor bundle.

While conversations are switched off the menu item is hidden, so there is no screen for deleting history. People remove their own history with WordPress's Tools > Erase Personal Data, which includes conversations, and the REST delete route still works.
Delete is refused (409) while a draft is being created from a conversation (a claim younger than 10 minutes); an abandoned claim older than that can be deleted.
A retry keeps the claim's original start time, so ten minutes after the first attempt a delete is allowed even while a retry is running; the delete is a compare-and-delete on the revision, so it fails if anything changed in between.

## Patterns tab

The **Patterns** tab browses the site's patterns (see [pattern-library.md](pattern-library.md)): filter by kind (synced, unsynced, registered in code), search, and open one to see what inserting it does, the blocks it uses (and any that are not available on this site), and for a synced pattern where it is used, with what that count does and does not cover. **Ask the assistant to use it** opens a new conversation with an editable starting message that names the pattern and whether to use it as a reference or a copy. Nothing in this tab changes a pattern.

## Blocks tab

The **Blocks** tab browses the site's blocks (see [block-library.md](block-library.md)): search, category, which tier supplies each block, placement rules, curated guidance, fields, and a plain statement that no preview exists. **Ask the assistant about it** opens a new conversation with an editable starting message.
