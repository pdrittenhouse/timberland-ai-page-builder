# Implementation preparation: conversational editor and revisions

Historical planning notes. See the [Phase 1 guide](conversation-foundation.md) for the implemented scope and tested environment. Use this alongside [the implementation plan](CONVERSATIONAL-EDITOR-MCP-PLAN.md) and Timberland Extended's `docs/EDITORIAL-REVISIONS-AND-BLOCK-ATTRIBUTES-PLAN.md`. Recheck versions and source before implementation; an installed file or a test fixture does not prove a plugin is active on a particular site.

## Established decisions

- Timberland Extended owns revision drafts for edits to published pages. Revision drafts are optional and default off in Extended. Remote dashboard and MCP changes require that service. Direct approved changes to the unsaved Gutenberg editor state can proceed without it in the planned editor milestone. New pages and existing unpublished pages use their ordinary draft workflows.
- Governance and human review default on for the AI plugin, subject to administrator configuration and explicit opt-out. Enforce the documented policy before governed plugin/MCP publication; do not imply untested site-wide coverage.
- MCP is optional and defaults off. An administrator enables it independently of governance. Each person uses their own authenticated and allowlisted WordPress connection; administrators control site enablement and connection access, and every operation checks the user's effective permissions and target. The supported local bridge uses its gated site-side adapter; its user's application password still authenticates that user to other independently available APIs.
- Plan a per-user MCP access-request/administrator-approval flow, dashboard notifications and configurable email. Investigate Frontdoor-style MCP-only credential restrictions, but treat ordinary application passwords as general user credentials until the restriction is proven on every supported path.
- Each plugin needs an administrator options page usable independently. Assess a shared Timberland navigation area while preserving existing AI settings, capability boundaries, URLs, and either plugin's operation without the other.
- Extended defaults to one active revision draft per published original. An administrator may enable multiple concurrent drafts and set a positive per-original maximum; lowering the limit preserves existing work and prevents new drafts until within the limit. Retention is a separate setting.
- Administrators and editors may approve their own or others' work; Authors may approve their own eligible posts but not others' work. WordPress's default Author capability to publish own posts informs this policy; the human approval workflow itself is new. Implement through effective capabilities with object-level and authorship checks; an administrator may configure custom roles or stricter policies, and approval alone never grants publishing permission.
- First revision release covers page title, block content, excerpt, featured image, template, supported ACF block/page fields and applicable categories/tags. Build separately verified Yoast SEO and Rank Math adapters for supported per-post fields; preserve and report unsupported metadata and do not claim compatibility without actual plugin/version testing.
- Custom data attributes are scoped to standalone-capable block types, including eligible types used in nested positions. Child-only types are excluded. Existing root elements are preferred; fallback wrappers require per-context proof.
- Figma, image, and one-shot editor workflows remain available during the initial transition. Image-reference fidelity and provider verification status must be reported honestly.

## Source inventory from the local checkout

These are observations from files in this checkout, not a support matrix or a declaration about production sites:

| Item | Observed starting point | Consequence |
| --- | --- | --- |
| WordPress core files | `wp-includes/version.php` reports 7.2 | Use as one candidate fixture version; decide and test the actual minimum and upgrade matrix separately. |
| ACF | Framework-bundled `lib/acf/acf.php` reports 6.8.10 | Verify block fields, companion metadata, patterns and preview on this and other supported versions. |
| PHP | AI plugin declares PHP `>=8.1` | Do not assume another version minimum without checking all dependencies. |
| Extended build | Its `.nvmrc` declares Node 22 | Treat as an Extended build input, not an MCP runtime commitment. |
| AI provider interface | [`LLMClientInterface`](../includes/LLMClientInterface.php) offers generation, image and bounded tool calls, with different usage shapes | A multi-turn contract and accounting normalization are implementation work. |
| Existing save enforcement | [`GuardedSave`](../includes/GuardedSave.php) uses a transaction and WordPress save hooks; `GenerationReceipt` is also connected to saves | Prototype the interaction with Extended revision apply before declaring a shared apply path complete. Do not reuse isolated-only `ProjectEditing` as a production write API. |
| Existing revision cleanup | Framework `src/Revisions.php` limits and cleans up revisions | Review and recovery records need a retention model that survives cleanup. |
| Editor/admin assets | AI plugin enqueues editor assets and currently registers admin settings/curation screens | A dashboard needs its own screen, capability checks and asset loading; Extended needs its own supported editor build/enqueue path. |
| Existing integration tests | `tests/isolated/run.py` and [operator testing](OPERATOR-TESTING.md) use private fixtures, pinned images and synthetic data | Reuse the test harness where applicable, but add an Extended + AI integration fixture; current isolated editing is not live authorization. |

## Proposed first cross-plugin contract

Before choosing storage or writing production code, define a small versioned server-side interface owned by Extended. Suggested operations are `capabilities`, `inspect_original`, `create_or_resume_candidate`, `inspect_candidate`, `prepare_change`, `apply_candidate`, `status`, and `recover`. Names are illustrative, not existing APIs. The AI plugin should discover a compatible interface, pass an authenticated user and explicit target, and translate results for its editor/dashboard/MCP clients.

Each operation should specify:

- Inputs and output schema; site, user, original post and candidate identity; base/candidate fingerprints; policy and approval identity where relevant.
- Which calls are read-only, which mutate a candidate or published original, required WordPress capabilities, human review requirements, and lifecycle state transitions.
- Stable errors for unavailable service, permission denied, conflict, unsupported metadata/dependency, review required, uncertain previous outcome, and recovery refusal.
- Idempotency for create/apply/recover, expiration or retention of proposals, concurrency behavior, and what happens if a user or plugin loses access.
- Audit and usage attribution boundaries. An MCP tool cannot impersonate a human reviewer or override an admin policy.

Test this contract with an Extended-only fixture and a separate integration fixture with AI installed. When AI governance is enabled and covers the target, Extended apply consults it; when AI is absent, Extended remains usable with ordinary WordPress permissions. If a governance adapter should be present but cannot be evaluated for a governed action, fail closed and report why. Keep admin opt-out explicit and audited.

## Prototype the risky choices before committing to architecture

1. **Revision representation:** compare a linked same-type draft with a dedicated post type using a synthetic published page. Measure editing UI, original-context preview, URLs, ACF blocks/meta, post locks, revisions, SEO, capabilities, save hooks and cleanup. Recommend a representation only after the comparison; do not assume restoring a core revision copies all plugin metadata. WordPress provides revision support for registered post meta only where enabled: [register_meta](https://developer.wordpress.org/reference/functions/register_meta/).
2. **Candidate limit and default review policy:** implement the administrator-configured concurrent-candidate limit and role-based approval rules above; define active states, atomic creation, configured maximum bounds, number of reviewers, and initial coverage for new installs and upgrades. Governance must default on, but exact coverage is a product choice. Document how missing policy blocks governed publication while keeping draft work available.
3. **Editor state handoff:** prototype a linked draft edited in one browser while dashboard/MCP acts in another. Test native locks, autosaves and disconnects. A server cannot reliably know every unsaved browser state; an explicit safe refusal or deferred action is required where state is uncertain.
4. **Block targeting:** generate a runtime inventory from registered types and actual rendered examples, respecting `parent` and `ancestor` restrictions. Compare static core, dynamic, ACF and tier-overridden blocks; test eligibility for a nested instance of a standalone-capable type. Use existing elements first; approve a wrapper only after DOM, layout, interaction, editor serialization and accessibility tests. WordPress describes [parent and ancestor metadata](https://developer.wordpress.org/block-editor/reference-guides/block-api/block-metadata/).
5. **MCP adapter:** start with local stdio and a dedicated site-side route family under the administrator switch; select and pin the maintained SDK only after the supported Node/WordPress matrix is established. Test disabled routes and in-flight writes while the editor/dashboard continue to work. A WordPress [application password](https://developer.wordpress.org/advanced-administration/security/application-passwords/) authenticates a user; turning off the MCP adapter does not revoke that credential or restrict its independently authorized use.
6. **Reference comparison:** prove an authenticated preview for an exact real draft and independent Figma/image export before adapting isolated `review:rendered` into an admin UI. Preserve different assessments for plan fidelity, visual differences and human acceptance.
7. **Usage accounting:** trace each provider call and retry before choosing ledger schema or prices. Inventory cached-input reporting and image billing fields per provider; mark unknown fields unknown and reconcile sample calls against provider usage. Define rate-schedule effective dates, user access and retention.

## Suggested first implementation slice

1. Provision private disposable checkouts and synthetic WordPress fixtures with active framework, Extended, parent and child tiers. Record actual versions, registered block origins and ACF availability; do not copy live database, uploads, credentials or configuration.
2. Prototype the Extended revision representation and versioned contract with a human-created published page and candidate, including preview, change-conflict refusal and safe apply/recovery. Record unsupported metadata and integration assumptions.
3. Add a thin AI adapter that discovers that contract and can inspect/create a revision candidate, while retaining governance and permission checks. Verify a missing service is read-only for published targets.
4. Add one text-only conversation path that proposes a scoped change to the candidate, presents a deterministic diff, and applies it only after the appropriate user action. Exercise the existing one-shot flow and handoff/receipt gates as regressions.
5. Measure actual agent tokens, elapsed time and test/fixture effort, then re-estimate the dashboard, Figma/image continuity, MCP and production review milestones. Leave publishing, cross-site import and general shared-pattern writes gated until their acceptance tests pass.

## Decisions to resolve with the product owner

- Which content types and actions fall under the default-on review policy, and how many human approvals are required?
- How long should conversation, usage and review/audit records be retained, and which roles may view them?
- Which WordPress, ACF and browser versions and which MCP clients are release targets?
- Which plugin versions and exact supported field mappings should the Yoast and Rank Math adapters target first, and how should unsupported third-party custom fields be surfaced?

Do not silently decide these from implementation convenience; use the prototypes to present concrete tradeoffs. Routine API names, internal file layout and other reversible engineering choices can be settled during implementation.
