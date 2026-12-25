# Figma Design Sync specification

**Proposal 0.1 · Natural Rose pilot · No runtime feature shipped**

[Implementation plan](FIGMA-DESIGN-SYNC-PLAN.md) · [Figma contract](https://github.com/pdrittenhouse/timberland-figma/blob/main/docs/timberland-design-system.md#8-design-sync-handoff)

A WordPress editor can link a page or post to a specific Figma frame, see what changed since the last accepted implementation and apply selected changes without losing local work. Direction is Figma to WordPress. No edits flow back to Figma.

## Ownership and boundaries

- **Timberland for Figma** supplies stable occurrence IDs, viewport associations, component bindings and a structured export. Designers can work offline after importing the project bundle.
- **Timberland DesignIntegration** supplies the proposed deterministic component, property, nesting and serialization contracts. Its standalone import and diff-only reimport must still work with this plugin absent.
- **AI Page Builder** owns link state, remote checks, policy, comparison, review, approvals, history and recovery. A known component needs no model call. Optional interpretation can suggest mappings for unknown designs. It cannot authorize a save.
- **WordPress** remains authoritative for permissions, human locks, editorial revisions, publishing, attachment identity and live dynamic data. A design URL grants no access.

The existing [scoped editing](CONFIGURATION-EDITING.md) and [design intake](DESIGN-DEVELOPMENT.md) paths are isolated. Preserve those guards. The first write pilot targets disposable drafts only. Release of a normal-site editor adapter requires a separate review of authorization, concurrency, recovery and integration tests. Do not enable disposable routes on a destination.

## Editor experience

Add **Figma Design Sync** to the Gutenberg document sidebar for pages and posts. Default off. Enabling reveals a frame URL field, validated file/frame identity, sync preset, check mode and initial comparison. Suggest the source from a verified generation record for that post when available. If multiple frames contributed, show candidates. Never infer a URL from a hash, a page title or the most recent unrelated generation.

1. **Connect** verifies read access and scope. Require a specific frame or explicit frame selection. Show the resolved name and a View in Figma link. Changing the target suspends old mappings until reviewed.
2. **Establish baseline** shows mapped, unmapped and local-only sections. For legacy pages require explicit adoption of proposed matches. Existing differences require a decision. Merely linking cannot replace content or mark divergence as accepted.
3. **Check for updates** runs a fresh scoped comparison. Show last successful check, last applied time and freshness separately. Default to a nonblocking check on editor open with a configurable freshness window. Manual checks bypass cached design readings. Never replace unsaved editor state. If the editor is dirty, identify results as comparing the saved revision and require save or discard before applying.
4. **Review changes** groups by section and shows old design, new design, saved WordPress value, source layer, proposed target, reason and dependencies. Allow Keep WordPress, Use Figma, Skip for now or Remap. Preview the selected set before confirmation.
5. **Apply selected** revalidates the reviewed inputs, records recovery data and updates the authorized scope. For published sources stage a separate preview draft and leave publication to the standard editorial process. A staged preview never advances the live baseline.
6. **History** shows actor, time, source reading, revision, selected operations, exclusions, results and recoverable checkpoints. Pause stops checks. Disconnect cancels pending work and removes the active binding without removing page content.

Show distinct states for unlinked, establishing baseline, checking, in sync, local changes, updates available, conflict, mapping required, stale, inaccessible, paused and recovery required. A failed request never means in sync. Show excluded or intentionally divergent fields even when tracked fields agree.

## Synchronization policies

Checking and applying are independent. Start with manual and editor-open checks and reviewed application. Scheduled or event-triggered checks are later options. They enqueue a fresh comparison only. Never publish automatically.

| Preset | Managed values |
| --- | --- |
| Monitor only | Read-only comparison, including initial adoption |
| Layout only | Supported structure, spacing, widths and responsive settings, preserving copy and media |
| Content only | Selected text, destinations and media within existing slots |
| Component settings | Supported variants and presentation attributes |
| Full design | All supported page-local categories within the selected scope |
| Custom | Explicit field categories, insertion, reordering and deletion preferences |

Default to monitor only on first connection. Block controls support inherit, sync eligible fields, layout only, preserve content and exclude. Post-level exclusions, human locks and server policy are upper bounds. A block override may narrow them. Excluded or local-only children protect their containing subtree from destructive replacement. Removal always needs explicit review.

A later opt-in automatic mode may update allowlisted, conflict-free scalar properties on unpublished drafts only. Require a fresh identity match, authorized actor, no active edit session or unsaved work, verified rollback support and the same guarded save path as manual approval. Exclude media imports, links, moves, deletions, replacements, inferred choices and shared changes. If eligibility cannot be established, queue a review.

## Binding and evidence

Use a dedicated, versioned, server-owned per-post binding. Keep the existing `_taipb_design_links` evidence schema intact. It contains design references and does not guarantee a retrievable frame URL. Keep large snapshots in bounded private storage with revision pointers. Never expose credentials or raw design payloads in post metadata, REST responses, logs or model prompts.

| Record | Required data |
| --- | --- |
| Link | Site/post identity, canonical file and root node, approved regions, source mode, policy version, mapping release and connection state |
| Observation | Source revision if supplied, fetch time, scope digest, reader version, completeness, dependency fingerprints and errors |
| Mapping | Occurrence ID, source node, component revision, viewport membership, container-bound WordPress target ID, slot paths and override policy |
| Accepted baseline | Per-field normalized design and persisted WordPress values, parent/order, presence, asset identity and saved revision or content digest |
| Proposal | Actor, post, baseline, source and saved-content digests, binding and catalogue versions, operations, dependencies, decisions and expiry |
| Receipt | Idempotency key, before/after fingerprints, revision references, selected paths, persisted outcome and verification evidence |

Use durable target identities such as verified `metadata.taipbId` where available. Gutenberg session client IDs, list positions and layer names are insufficient. One occurrence can map to multiple blocks through explicit recipe slots. Block duplication, copied posts and ambiguous IDs require remapping. Never inherit an active sync relationship on a cloned post.

## Detecting change

The Figma plugin export is a snapshot. It cannot observe future edits by itself. Automatic checks require an authorized server reading that can reconstruct the same normalized scope, or a newly delivered trusted export. Validate parity before advertising automatic sync for a component. If the reader cannot recover instance properties, alias dependencies or identity, show **Updated export required**. Offline mode compares a newly supplied export and shows its age.

Use the bounded Figma reader and coalesce simultaneous requests for the same authorized source. Verify access before using cached data. Distinguish the file revision from the scoped semantic digest. Hash normalized content, structure, bindings, asset references and relevant resolved dependencies. Ignore viewport canvas position, unrelated frames and irrelevant rename noise. Track a separate dependency change when shared styles or mappings change. Incomplete readings, expired credentials, throttling, removed frames or unavailable libraries must preserve the previous baseline. Back off retries and surface the last successful reading.

## Merge semantics

Compare each mapped path using two accepted values, D0 for design and W0 for saved WordPress, against D1 and W1. Compare normalized target semantics after transforming design values. Preserve missing, null, false, zero and empty text distinctly.

| Design changed | WordPress changed | Result |
| --- | --- | --- |
| No | No | No operation |
| No | Yes | Preserve local changes and retain evidence |
| Yes | No | Propose the permitted design value |
| Yes | Yes, same result | Record convergence after confirmation, without rewriting content |
| Yes | Yes, different results | Conflict with both versions visible |

**Keep WordPress** acknowledges the incoming design and current local value as a deliberate divergence for that path. A later design change reopens review of that divergence. **Skip** leaves the old baseline pending. **Use Figma** advances the path only after a verified save. Unselected paths retain their old baselines even if the latest frame hash has already been seen. A check must still compare current WordPress state and unresolved decisions when the source digest is unchanged.

Treat insertion, removal, move and replacement as structural operations. Match by occurrence, parent and neighboring anchors. Preserve local siblings and wrapper data. Conflicting moves, local edits inside removed sections, missing anchors and uncertain identity require review. Require the complete dependency group for a selected operation. A missing node in a partial reading is never deletion evidence.

| Change | Handling |
| --- | --- |
| Text, image or variant | Validate field type, allowed values, accessible name, attachment, crop and alt intent |
| New known section | Expand an explicit recipe and validate child eligibility |
| Replaced or detached instance | Review mapping and compatible content migration |
| Local pattern copy | Compare the actual block subtree |
| Synced pattern reference | Show shared impact and consumers where known. Offer keep, exclude or reviewed page-local copy |
| Global token, theme component, template or shared pattern definition | Separate owner-scoped proposal. No shared write through page sync |
| Product, query or menu | Preserve runtime records and sample data boundaries. Review configuration separately |

## Save and recovery

Validate permissions and scope on every server action. Require authenticated requests and CSRF protection for interactive mutations. Recheck locks, source freshness, applied mapping version, policy, post content and selected dependencies at commit. A changed input invalidates approval. Prevent concurrent writers from passing a stale check. Existing guarded saves cover specific handoffs and need explicit sync coverage.

Capture a restorable revision and matching baseline before mutation. Reject unsupported recovery environments. Apply selected changes as one logical unit, read back persisted blocks, verify untouched siblings and store a receipt before advancing accepted paths. Retried requests must return the same result. If a failure leaves persistence uncertain, block further writes until reconciled. Track staged media separately and never delete referenced attachments on rollback.

Restore content and its matching baseline together, then recheck the current source. Detect native revisions restored outside sync and require reconciliation. Retain only necessary snapshots under a documented retention policy. Support purging sync records independently of page content. No page render should trigger a Figma request.
