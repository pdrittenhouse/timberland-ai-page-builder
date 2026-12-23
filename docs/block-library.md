# Block library (read-only)

`GET /wp-json/taipb/v1/blocks/library` and `/blocks/library/item` (same gate as the pattern routes: signed in, may edit pages and generate, conversations on; `private, no-store`) browse the blocks this site can use. The data is the runtime manifest the generator already reads (registered blocks, curated guidance, nesting rules); there is no second registry. Nothing here changes a block. The dashboard's **Blocks** tab is its screen.

**List** (`search`, `category`, `page`, `per_page` max 50; optional `parent`, `ancestors`, `post_id`): name, title, description, category, keywords, container or leaf, field count, curated "best for", and provenance. The reply carries the real `total`, `has_more` and the category list.

**Provenance** is the tier that supplies the block's template now (`framework`, `parent`, `child`, `plugin`, `mu-plugin`), found by resolving the template path the way rendering does (the same owner list the project catalogue uses), and whether that overrides the tier that registered the block. A template that cannot be resolved is reported as the registering tier, not as an override. Only tier and id are shown, never a filesystem path.

**Placement**: with `parent` (the immediate container) and `ancestors` (the open stack above the position, outermost first, as `/blocks/placeable` takes them; a stack alone makes its last entry the parent) each row says whether the block may sit there, using the same rules the validator uses (`BlockPlacement`). With `post_id` (a post the user can edit) each row says whether the editor allows it for that post (`get_allowed_block_types`: all, none, or a list). For a post the user cannot edit nothing is evaluated. With neither, the fields are `null`: nothing is claimed.

**Item** adds avoid-when guidance, usage and configuration notes (cut at 4,000 characters), the parent/ancestor/allowed-block rules, `supports`, and the placement violations at the given position. Fields come from the existing `/blocks/fields` route, paginated.

**Previews** are not available: this site has no safe, isolated renderer for live block output, so the item says so (`preview.available: false`) and nothing is rendered or executed.

Not covered: an editor-sidebar entry point (the library is a dashboard screen), and usage counts for blocks across the site.
