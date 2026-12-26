# FS-01 · What survives a save

[Baseline and source convention](FS-01-INFRASTRUCTURE-AUDIT.md). The following paths are Implemented in source. End-to-end persistence is Blocked pending the disposable run.

| Evidence | Lifetime and limitation |
|---|---|
| FigmaImportPanel:42, FigmaReading:16, FigmaReview:110 | Editor URL and temporary payload/projection. No durable canonical source is guaranteed. |
| RestController:1633, GenerationReceipt:21–72 | Structured state can include decomposition, gaps and withheld choices. Direct, structured and targeted-edit offers bind user, optional post, canonical blocks, digest, state and handoff. Receipt TTL is one hour. Pending meta retains ten IDs and the separate ledger caps outstanding offers at 200. Neither is a source registry. |
| GenerationReceipt:246–304 | Checks prior enrollment, actor, target and persisted blocks. Handoffs require GuardedSave evidence. Receipt deletion gates consumption. State and handoff completion have their own failure paths. Never infer sync acceptance from generation state. |
| ProjectEditing:11–13,150–164,255–269 | Private revision-enabled object `_taipb_design_links` for pages/posts, manage_options authorization and REST exposure off. Supports reference/plan/design hashes, bounded region IDs and provisioned artifact references. Targeted edits pass links into offers and persist on creation/content changes. No guaranteed retrievable frame URL. |
| ScopedContent:17–44,227 | Nested index contains path, block, subtree hash and optional `metadata.taipbId`. Exactly 32 lowercase hex digits and unique in tree. Generated subtrees get random 16-byte IDs. Missing IDs need explicit adoption. ProjectEditing:174–180 uses this path. Ordinary generation cannot be assumed to stamp all blocks. |

## Proposed binding · Missing

Keep existing links intact. Store a private versioned site/post binding with approved file/root and scopes, actor, connection reference, policy and mapping versions. Capture a validated source against a server generation offer and bind only after matching persisted save. Multiple candidates require selection. Legacy posts require explicit adoption. Disconnect cancels work, preserves content and supports independent purge. Relinking invalidates approvals. Do not retain raw payloads or credentials in post meta.

Map a logical occurrence plus viewport and recipe slot to a container-bound durable target. Retain component key/revision, source node, dependency versions, parent and ordered neighbors. Paths locate candidates only. Test rename, detach, library swap, duplicate, copy/paste, post clone, repeated buttons, responsive peers and multi-block expansion. Quarantine collisions and absent evidence. Compare an authorized fresh reading with the same plugin export before enabling remote checks. Where IDs or dependencies disappear require another export.

Store accepted normalized D0 and persisted W0 separately per path with revision and mapping pointers. Compare D1/W1 even on identical source hashes. Preserve local-only change, propose permitted source-only change, confirm identical convergence, and flag differing concurrent changes. Distinguish absent, null, zero, false and empty text. Keep acknowledges divergence, skip leaves evidence pending, apply advances selected paths after readback only. Require a complete reading before proposing removals. Parent deletion with local descendants, ambiguous anchors and divergent moves require review. Restore both checkpoint halves or suspend for reconciliation after native revision restore.

## Pilot observation · Verified

Natural Rose read-only postmeta grouping by keys containing taipb or figma found only `_taipb_figma_file_key` and `_taipb_figma_image_ref`, each on 24 distinct posts. No design links surfaced. This supports prior asset handling only. The query cannot establish a particular page's source or rule out references held elsewhere.
