# Conversation foundation

Phase 1 provides internal PHP services. There is no new public write route. [Configuration and data lifecycle](configuration.md#conversation-history) covers the opt-in switch, cleanup and privacy.

## Runtime and upgrade boundary

The plugin requires PHP 8.1+. Conversation discovery requires WordPress 6.5+, ACF 6+, and the theme-loaded Timberland BlockPatternIndex. These are capability gates. The tested combination was PHP 8.3.7, WordPress 7.2, ACF 6.8.10, Starter with Timberland Child and MySQL 8.4. Other combinations need acceptance before release. Use the existing editor browser matrix for one-shot operations. No browser feature or MCP SDK is introduced here.

At late init, opt-in reconciles schema version 1 through dbDelta, including already active installs. Each site's prefix owns its tables. A newer schema must never be downgraded. Disable the switch before reverting code. Keep a database backup before migration. Re-enable with the matching schema and recheck retention, the scheduler and existing conversations. A failed or incomplete migration must not be treated as ready.

Draft writes require a dedicated mysqli transaction and InnoDB. A persistent external object cache is supported only when a runtime probe proves the drop-in routes wp_cache_* calls through the global cache object; otherwise writes are refused ([object-cache-compatibility.md](object-cache-compatibility.md), including what has and has not been verified). Nested transactions, database routers, and hooks that commit implicitly are unsupported. Database rollback cannot undo third-party mail, indexing or remote side effects. Evaluate extensions before enabling on any host.

## Existing paths and authority

| Entry | Authority and effects |
| --- | --- |
| RestController generate / decompose / match | edit_posts at the route. Direct generation checks pending handoffs, MarkupGenerator checks generation roles, target capabilities and rate limits. PromptDecomposer and generation can call providers. Matching scores catalogue entries locally. Generation can record history, usage, offers and gaps. |
| Figma inspection and asset import | FigmaSupport checks theme availability. FigmaCredentials and FigmaReview support remote reads and caching. Import additionally requires upload_files and can create media through FigmaAssets. |
| Image decomposition | ScreenshotDecomposer uses the one-shot vision path. Pixel-derived structure has no Figma provenance. No live provider certification follows from fixture tests. |
| Manifests and patterns | ManifestStore can regenerate cached AI context via ManifestBuilder. Saved wp_block posts, framework pattern index entries and the live WordPress block/pattern registries have distinct identities. Treat cache and filesystem results as context only. Never resolve an arbitrary numeric ID as a registered pattern. |
| Validation and assembly | The original validate route and DraftProposal share MarkupValidator and the schema oracle. StructureContract bounds depth, size and count. Assembly uses HandoffWorkflow and GenerationReceipt. Applying generated content still invokes GuardedSave and the normal save hooks. |
| Developer handoff and verification | Project operations require their existing management and isolation checks. GenerationReceipt records the applied change and CheckQueue marks it for review. VerificationRun still requires isolated evidence. A pending check is not a passing report. |

## Contracts and decisions

1. Capture DraftProposal::context before generation. Zero targets a new page. Positive targets require editable ordinary drafts. Context binds the current user, site, active parent and child, Extended presence and a fingerprint of the stored page and metadata. Active editor locks are refused. A server cannot see unsaved browser changes reliably.
2. ConversationTurn::propose checks access, workflow state and rate limits and offers only server-defined read-only block lookup. Both SDK clients accept alternating text histories. Input bounds, tool dispatch limits and cooperative cancellation apply. No implicit history trimming. Callers must obtain a shorter history when limits are reached. Vision remains on the existing separate image path. Usage entries represent returned calls. Unknown counts are null. Cancellation and transport failure do not prove zero provider usage.
3. DraftProposal::inspect accepts a page title, native block markup and up to twelve opaque brief, image or Figma identities. Version 1 returns a full-page create/update plan, validated registered block names, synced pattern identities, warnings and errors. Independent copies are literal blocks. Indirect template, navigation, pattern slug and binding changes are unsupported. Fidelity starts unassessed and verification unrun. Keep unsafe or invalid results out of writes. Conservative HTML checks can reject legitimate markup.
4. Retain the exact proposal server-side. Show title, complete content change, warnings and scope before requesting explicit confirmation. Generate a fresh UUID v4 per logical operation. Bind the review nonce to the proposal digest, user session and UUID. A nonce protects a request and does not prove human consent. The future UI must own that confirmation. Never deserialize proposals from model output.
5. DraftService::apply rechecks authorization, locks the operation and target, revalidates, saves through WordPress, checks stored content and enrollment, and commits. The result includes post_id, receipt and replayed. A replay describes a previous operation, not the page's current verification or publication state. Published originals and Extended candidates are never edited by this service. Extended owns any future remote revision operations.
6. On conflict, inspect the current state and seek fresh review. For a lost response retry the exact proposal and UUID with valid session confirmation. Never generate a new key just to bypass uncertainty. On an incomplete key, inspect the operation row, draft, generation receipt and backups before resolving manually. No automatic deletion or blind retry of uncertain writes.
7. ConversationStore saves bounded JSON with a per-author UUID and expected revision. Zero creates. A zero result refuses the write. Reload before retrying a stale revision. Use a fresh UUID for a new conversation. Store only approved messages, reference IDs and decisions. Do not include credentials or raw media.

## Reproducing the acceptance run

Use a fresh synthetic WordPress install with local environment type, database named `phase1`, table prefix `proof_`, synthetic administrator, outbound HTTP blocked, and no production credentials, uploads or database. Use a private database socket with networking disabled. Copy the plugin, parent, child and dependencies into that fixture. In the fixture only, if the bundled ACF package lacks vendor/autoload.php, run `composer --no-plugins --no-scripts dump-autoload` in its lib/acf directory. This builds the declared local PSR-4 map without changing shared framework files.

From a CLI-only harness define TAIPB_SYNTHETIC_TEST as true, bootstrap the disposable wp-load.php, select the synthetic administrator with wp_set_current_user and include tests/integration/conversation.php. Run with TAIPB_CONVERSATIONS set to false and true before bootstrap, repeating with Extended absent, present with revisions disabled and present with revisions enabled. The suite writes synthetic data including a published test page. Never run against an existing site.

For a contention check, run two processes of the same enabled harness including tests/integration/concurrent-draft.php with the same fresh UUID as argument 1. Require one replay and one initial result with identical page and receipt IDs.

Use TAIPB_TEST_FRAMEWORK_ROOT pointing to the actual framework checkout for composer test and composer analyse. Run npm run test:handoff in a disposable layout with a sibling framework checkout and installed JS dependencies. Provider transport tests use synthetic PSR-18 responses. Keep live provider and visual acceptance separate.
