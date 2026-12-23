# Pattern discovery (read-only)

`GET /wp-json/taipb/v1/patterns` and `GET /wp-json/taipb/v1/patterns/item` let a signed-in user who may edit pages and generate content (and only while conversations are switched on) find patterns. Nothing here creates, changes or deletes a pattern.

## Three kinds, kept apart

| Source | What it is | Inserting it |
|---|---|---|
| `synced` | Saved pattern (`wp_block`) that pages reference | Adds a reference. Changing the definition changes every page that uses it. |
| `unsynced` | Saved pattern copied into the page | Copies the blocks. Edits to the copy do not change the pattern. |
| `registered` | Pattern shipped by a theme, plugin or the framework (`WP_Block_Patterns_Registry`) | Copies the blocks. Defined in code; cannot be changed here. |

WordPress stores a sync status only for unsynced patterns; a saved pattern without one is synced. Registered rows carry the framework's provenance (`theme`, `plugin`, `core`, `pattern-directory`, `registered`) from `BlockPatternIndex` when it is loaded.

## List

`source` (`all`, `synced`, `unsynced`, `registered`), `search`, `category` (slug), `page`, `per_page` (max 50). Saved patterns (by title) come first, then registered ones, so a page window is stable. The reply carries `total` and `has_more`; a listing is never silently cut at a fixed size. Only published saved patterns the user may read are listed.

Each row: `source`, `id` (post id, or the registered name such as `core/query/card`), `title`, `description`, `categories`, `provenance`, `sync_status`, `behaviour`, `blocks_used`, `unavailable_blocks` (blocks not registered on this site), `usage_notes`, `inserter`, `modified`.

## Read one

`source` and `id`. Adds `content` (markup, at most 60,000 characters; `content_truncated` says if it was cut). For a synced pattern it also adds `usage`.

## Usage of a synced pattern

A bounded scan: post content of public post types, patterns, templates, template parts and navigation menus, in published, draft, pending, private and scheduled states, for a real `core/block` reference to the pattern (a longer id with the same prefix, or text that only looks like a reference, is not counted). It reads at most 200 candidate items. The reply says what was scanned (`scanned`), what was not (`not_scanned`: widgets, fields holding block markup, theme template files, revisions and trash, anything past the limit) and whether it finished (`complete`). Uses the reader may not see are not described; `other_uses_hidden` says only that some exist. Treat `count` as "known uses", not an exhaustive impact count.

## In a conversation

Each conversation turn also offers the model a read-only `find_patterns` tool over the same service, and the system prompt says how to use what it finds: a synced pattern is used by reference, written exactly as `<!-- wp:block {"ref":ID} /-->` and never copied (its markup is not handed over); an unsynced or registered pattern is copied and adapted (its markup is handed over with field keys blanked, charged to the turn's token budget); a pattern that uses a block not available on the site is reported as not usable; and the pattern titles and markup it returns are marked as data, not instructions. The kind decides the behaviour (a synced pattern cannot be copied through a conversation, and a copy cannot be turned into a reference), so the model has nothing to ask; there is no clarification channel yet. The server still validates whatever comes back: a `core/block` reference must point at a published synced pattern the user can read, and an unsynced pattern cannot be referenced.
