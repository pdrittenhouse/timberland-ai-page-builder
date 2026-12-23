# Conversation panel in the block editor

A **Conversation** panel sits at the top of the AI Page Builder sidebar when conversations are on and the user may use them. It works on pages.

How it differs from the dashboard: the open editor is authoritative. Nothing is read from or written to the stored page. On each message the browser sends the markup of the scope you chose (the whole page, or the blocks you have selected) and the server shows it to the model as the current content. The reply is block markup for that scope, validated on the server (the same checks as dashboard proposals, without a page or site context). **Apply to the editor** then replaces exactly that scope with the editor's own block API, so WordPress Undo works, and you save or publish the page as you normally would. The server's draft-creating `apply` route refuses editor conversations.

Safety:
- The server stores a hash of the scope content the model saw (`base_hash`). Before applying, and whenever you edit, the browser hashes the current scope and compares. After a manual edit the proposal cannot be applied ("The page changed since this was prepared. Ask again").
- A proposal that fails validation, or parses into invalid blocks, cannot be applied.
- Selection proposals apply only while the same blocks are selected.
- A pending development handoff for the page refuses the turn, as it does for one-shot generation.
- The scope is validated before the paid call with the same checks a proposal gets. A page or selection that already fails them (for example classic content, `core/html`, shortcode text, bindings, blocks from a deactivated plugin) is refused with the reasons, because a proposal keeps what it was not asked to change and could never be applied. Select only the blocks you want changed. (Removing such a block through the panel is therefore not supported.)
- A selection is judged in place: parent/ancestor placement rules that depend on where the blocks sit are left to the editor, which silently refuses a block it cannot place. The panel confirms the blocks actually landed and says so if not. Rules about *nested* ancestors are still checked against the proposal alone, so a fragment that is only valid inside a specific ancestor outside the selection can be refused (over-strict, never unsafe).
- The panel also checks that the selection is the same block instances the turn was about (identical blocks elsewhere do not count) and that parsed blocks, nested ones included, are valid.
- Page content is sent to the model as marked data, not instructions.
- Content sent as context is limited to 60,000 characters of markup. Larger pages need a selection.

History is stored per user like any conversation (retention and erasure unchanged). The panel resumes the newest conversation linked to the page. Conversations linked to a page show in the dashboard read-only, with a link to continue in the editor.

Not yet connected: generation receipts and post-publish verification enrollment for applied proposals, and references from Figma and images (later milestones).

## Design references

The panel starts with a **Design references** section (see `conversation-references.md`). Add a Figma frame or an image before the first message; the page's conversation is created when you add the first one. References stay with the conversation across messages and reloads, and the model is told what each is and is not.

## Library

A collapsed "Library" panel sits under the conversation panel in the editor sidebar, with two tabs, Patterns and Blocks. They are the same components as the dashboard's tabs (`src/components/library/`), over the same read-only routes (`/taipb/v1/patterns*`, `/taipb/v1/blocks/*`), and nothing is requested until the panel is opened. The Blocks tab passes the open page as `post_id`, so what the editor allows on that page is taken into account. The Patterns routes do not take a post.

"Ask the assistant to use it" (patterns) and "Ask the assistant about it" (blocks) only append a sentence to the message box, keeping what was typed, and focus it. The person edits and sends it like any other message. The library never inserts a pattern or a block, and nothing it does changes the page. The panel exists only where conversations are enabled, because its routes are behind the same switch.
