# Conversational editor and MCP implementation plan

Status: [Milestone 1 foundation](conversation-foundation.md) is implemented for review behind an opt-in switch. The editor, dashboard, MCP, pattern management and publishing milestones remain proposed.

## Objective

Build a conversational page builder in WordPress and expose the same underlying capabilities to external assistants through the Model Context Protocol (MCP). Provide both a site-wide plugin dashboard and an editor panel, so a conversation can start without an existing page or continue while editing one. All experiences should support text briefs, Figma frames, image references, and creating, reading, editing, and using synced and unsynced Gutenberg patterns.

Deliver draft creation and revision first. Treat shared pattern changes, publishing, and editing live pages as distinct milestones with explicit scope and review.

Enable configurable governance and the human review pipeline by default so covered content cannot be published by the plugin or its MCP tools without the required review. An authorized administrator may explicitly disable it. Site-wide enforcement is a separate, explicitly defined capability: do not claim a WordPress-wide publishing gate until every supported publishing path and its limitations have been tested.

An editor should be able to describe a page, review a proposed plan, answer questions, build a draft, and continue asking for targeted revisions. The assistant should explain component choices and gaps, preserve unrelated content, and give useful feedback throughout.

## Existing foundation and boundaries

- The editor sidebar already offers a prompt, Figma and image inputs, plan and structure review, preview, validation feedback, and insertion controls.
- The AI manifest collects site-specific blocks, fields, and patterns from the WordPress environment. The separate project catalogue distinguishes synced and unsynced user-saved patterns; the main manifest's editor-pattern entries do not currently carry that distinction.
- Existing REST operations cover Figma inspection, image decomposition, generation, assembly, and validation. Assembly returns markup and can also write history or offer a generation receipt; adapters must account for those effects.
- Image interpretation currently communicates reduced fidelity relative to a Figma frame. Keep that information visible.
- The current editor can carry a separately typed prompt into generation alongside a reviewed Figma- or image-derived plan: selecting a Figma candidate or finishing image decomposition preserves an existing nonempty prompt, and plan confirmation sends the prompt with the resulting decomposition. However, the initial image-decomposition request sends only the attachment ID, so the user's prompt does not guide that image reading; the Figma inspection request similarly does not include the prompt. The main `Generate Layout` action calls `checkMatches`, which clears an existing decomposition and starts a prompt-only flow, so pressing it after importing a reference can discard the reference-derived plan. The UI and current docs do not make the combined workflow clear. These are source observations; do not claim live/provider verification without a runtime test.
- Existing insertion supports append, insert at cursor, and replace all, and connects generated content to verification.
- Generation history already records some token counts and the plugin has output-token, component-context, and per-user request limits. Existing coverage must be inventoried before extending it; the plugin does not currently impose a provider spending cap. See `privacy-and-costs.md`.
- `LLMClientInterface` currently exposes generation, image, retry, and bounded tool-call methods rather than a general multi-turn conversation contract. Its usage fields differ by method. The OpenAI image path is documented as not yet verified against a live service; preserve that status until an actual provider test passes.
- The current admin menu is an administrator-only settings page and curation submenu; the dashboard needs its own capability-aware entry point and asset loading. Activation currently creates the history table, so existing installations also need a versioned upgrade path for new storage.
- `ProjectEditing` is limited to provisioned disposable projects and `ProjectPromotion` to synthetic destinations. They offer useful patterns but are not production write APIs. Do not bypass their isolation or handoff controls.

## Architecture

Create shared page-building services in the plugin for site and content discovery, reference interpretation, session state, layout planning, validation, scoped proposals, preview, version checks, and audit information. Reuse existing implementation where appropriate and preserve current permissions, handoff gates, generation receipts, and verification enrollment.

Expose those services through three interfaces:

1. **WordPress dashboard:** a site-wide conversation and management interface that does not require an existing page.
2. **WordPress editor:** a conversational panel that works with the open editor's current state, including unsaved changes.
3. **MCP:** an optional integration, disabled by default, initially using a local bridge to connect an external assistant to authenticated WordPress services. WordPress remains responsible for permissions and content semantics.

MCP provides tools to external clients; it does not itself add a conversation interface to WordPress. Define bounded, versioned service contracts and identify every side effect, including model calls and possible history or media writes.

### Decisions and prerequisites before implementation

- **Supported runtime:** determine and document minimum supported WordPress, PHP, ACF, Timberland and browser versions; verify pattern APIs, editor state APIs, application-password availability and preview behavior against that matrix. Provide actionable capability checks and a graceful disabled state for missing dependencies. Keep existing installs working through feature gates where needed.
- **Conversation orchestration:** extend or replace the provider-neutral client contract to represent multi-turn messages, image inputs, tool calls and per-call usage across supported providers. Define turn and token limits, context compaction that retains decisions and reference provenance, model capability negotiation, cancellation, timeouts and recovery after interruptions. No model may execute a write directly: services validate proposals and enforce the user's permissions and confirmation at apply time.
- **Trust boundaries:** treat page content, pattern text, images, Figma content, MCP results and provider output as untrusted data, not authority. Validate tool arguments and output, enforce server-side authorization and scope, and prevent retrieved content from expanding privileges or issuing actions. Escape rendered chat and proposal content, and avoid logging credentials or hidden content.
- **Persistence and upgrade:** choose versioned, multisite-aware storage for sessions, references, proposals, usage and audit events, with indexes, upgrade migrations for already-active installs, rollback/recovery behavior, retention, deletion/export and explicit uninstall policy. Document which records are per site, per user or shared; do not equate deleting a conversation with deleting its pages or media.
- **Draft service:** build and verify a production-authorized draft service as a prerequisite for dashboard and MCP page creation. It must retain native WordPress and ACF data, post status and relevant metadata; enforce capabilities, validation and the existing handoff/receipt rules; support durable idempotency and revision or recovery; and handle partial failures without duplicate drafts. It must never repurpose or weaken the disposable-project editing service.
- **Published-page revisions:** Timberland Extended owns the shared revision-draft service for remote changes to existing published pages. Revision drafts are optional and disabled by default, controlled by an Extended administrator setting. Dashboard and MCP operations that would change an existing published page must use its versioned interface to create or resume a linked revision draft, edit and preview that candidate, submit it for applicable human review, and apply it to the original only through the authorized Extended workflow. If Extended or a compatible service is unavailable or disabled, dashboard and MCP remain read-only/planning for published-page changes and explain the dependency; they never fall back to a direct write. The conversational editor is different: when the user is editing that page directly, its prompt may prepare and apply an explicitly approved proposal to the open Gutenberg editor state without Extended. This changes only the editor's unsaved in-memory state; the normal WordPress save/publish controls commit it. Preserve unsaved manual work and WordPress undo, and apply any AI governance/review policy that covers the target. This direct-editor path is not a remote revision service and must not be represented as one. New pages use ordinary drafts and existing unpublished drafts use the permitted draft workflow.
- **Editor and server coordination:** define a state/version handshake for handoff between dashboard, MCP and editor. A server cannot generally inspect another browser's unsaved blocks: use WordPress locks and any explicit editor heartbeat/session signal only where available; report uncertainty and refuse or defer potentially conflicting remote writes rather than claiming unsaved work was detected. Confirm behavior for autosave, revisions, post locks, selected blocks and editor disconnects.
- **Transport:** choose and pin an MCP SDK, protocol version, stdio runtime and supported clients during implementation. Document installation, compatible Node versions, upgrades and credential storage/revocation; keep protocol stdout clean. Use TLS for remote WordPress connections, authenticate as an identifiable user, and enforce capabilities on the server. Application passwords provide user-level access rather than fine-grained token scopes; avoid claiming otherwise. Establish behavior if application passwords are disabled or the site is local-only. Re-evaluate rather than silently expose a public endpoint.

## Milestone 1: Shared foundation

1. Inventory existing generation, Figma, image, manifest, pattern, validation, handoff, and verification paths, including authorization and side effects.
2. Extract or wrap shared logic without maintaining a second source of catalog or validation rules.
3. Define structured contracts for site and page context, reference provenance, plans, pattern identities, proposed changes, validation, fidelity, verification, warnings, and failures.
4. Use the actual WordPress registry and active tier relationships as runtime authorities. Distinguish the AI manifest, registered block patterns, and other framework manifests.
5. Preserve the current one-shot workflows and their enforcement points. Add explicit authorization for any new production workflow rather than reusing isolated editing as a live-site API.
6. Implement and test the shared production draft service, storage upgrades and multi-turn provider contract before dashboard draft creation or MCP write adapters depend on them. Decide supported runtimes and feature gates before choosing an MCP SDK.

**Acceptance:** existing text, Figma, and image workflows continue to function; shared services can inspect and validate a proposal in a real WordPress fixture.

## Milestone 2: Conversational editor

Add a conversation panel alongside the current controls. Support a message composer, history, page and selected-section context, clarifying questions, readable proposals, validation feedback, and a way to resume or start a session.

The existing description, model and generation settings, Figma and image controls, pattern and layout review, preview, and insertion remain available initially. Their results feed the same session context. Existing structured questions can be presented as conversational prompts while retaining useful choices and fields.

Associate session state with the site and user, optionally linking it to a page or pattern when a target exists. Track the brief, conversation, decisions, unresolved questions, active references and their scope, confirmed plan, proposed changes, validation, and content version. A dashboard conversation can begin without a target and later link to a newly created draft. Define access, retention, and deletion behavior for history and reference metadata. The editor or WordPress state remains authoritative; conversation history is context.

For edits to the open page, including an existing published page:

- Prepare a scoped change against current editor state and present its intended effects.
- Apply approved changes through editor block APIs, preserving unrelated blocks, ACF data, attributes, manual edits, and WordPress undo where supported.
- Treat the open editor's current state as authoritative. Applying a proposal updates only that client-side state; do not call a server write or require an Extended revision candidate for this direct, user-present workflow. The user's ordinary WordPress save/publish action commits the resulting content, subject to the AI governance policy and review requirements for that target.
- Detect a target changed since proposal preparation; request review or regeneration rather than overwriting newer content.
- Continue the applicable handoff, generation-receipt, and verification flows.
- Leave save and publish under normal WordPress controls in this milestone; once governance is enabled for content, those controls must honor the configured review gate.

**Acceptance:** an editor can create a page from text, review and apply a change, manually edit it, then request a targeted follow-up without losing unrelated work.

## Milestone 2a: Site-wide conversation dashboard

Add a plugin admin dashboard for conversations that begin without an existing page or pattern. Use the same conversation, reference, planning, validation, and draft services as the editor panel and MCP integration.

- Start, name, find, resume, and delete conversations; show recent work, linked drafts, current status, and pending decisions. Scope visibility and actions to the user's permissions, with any administrative overview controlled separately.
- Let a user ask site-wide questions, inspect available blocks and patterns, search permitted content and media, attach a Figma frame or image, and plan new work without selecting a page first.
- Support a page-creation flow: agree on the brief and plan, create an authorized WordPress draft with native content, report the result, and link to its editor and preview. Recheck create and edit capabilities at the point of each action. Detect retries to avoid duplicate drafts.
- Link the session and relevant reference provenance to the draft once created; allow the conversation to continue in the page editor or dashboard. Show which page and content version a request targets. Use the coordination contract above for unsaved editor work and refuse or defer a remote write if its safety cannot be established.
- Provide access to recent proposals, validation outcomes, unresolved questions, reference status, and relevant activity. Display actionable errors and recovery status without exposing secrets or another user's private material.
- Offer entry points to manage conversation retention, allowed models and connection settings according to role. Preserve existing Figma and image inputs and fidelity notices in the dashboard.

**Acceptance:** an authorized user starts with no page, discusses a text, Figma, or image brief, creates exactly one draft, opens it in the editor, and resumes the linked conversation; another user cannot access it without appropriate permission.

### Plugin options and settings organization

Provide an AI Page Builder options area when the plugin is active, with role-appropriate entry points for conversation/dashboard, model and provider configuration, governance, usage, and MCP access. An administrator manages site-wide options; an eligible user can see only their own connection status and request access without receiving settings-management authority. The current settings and AI Block Curation screens live under WordPress Settings; assess moving or linking them into a centralized Timberland settings/navigation area without moving the underlying options unnecessarily. Keep curation usable at its existing scale rather than burying dozens of fields in one page.

Coordinate navigation with Timberland Extended's own settings page: both plugins must provide their own working settings and capabilities when installed alone or together. If a common parent menu is selected, make registration deterministic in either activation/load order, avoid duplicate or missing menus, and fall back to each plugin's standalone entry when the other is inactive. Preserve existing settings, encryption/key handling, capability checks, existing admin URLs or safe redirects, saved choices and multisite behavior. Do not expose settings through a generic MCP tool. Test upgrades and all activation/deactivation combinations before claiming a shared settings location.

## Milestone 2b: Usage, cost, and administrative controls

Build a usage view into the dashboard and reusable accounting beneath all plugin-owned model calls, including editor and dashboard conversations and plugin-side generation, analysis, Figma-related model calls, image interpretation, and MCP-triggered calls where applicable. Inventory existing history and provider response coverage first; migrate or retain historical entries without fabricating missing data or double-counting. External MCP client model usage occurs outside the plugin and must be shown as unavailable unless a trustworthy source explicitly reports it.

- Record a bounded per-call ledger with timestamp, site, permitted user and session attribution, operation, provider and model, request outcome, and provider-reported input, output, cached-input, cache-write, and other usage categories when supplied. Include retries and failed requests when usage is known; mark missing usage unknown rather than zero. Use stable request identities to prevent duplicates.
- Show totals and breakdowns by date range, operation, model, user where authorized, conversation, and linked page or pattern. Show request counts, failures, and latency where available. Allow users to inspect their own usage; restrict site-wide and user-level reporting to authorized administrators.
- Calculate **estimated** costs using an explicit currency, source, effective date, and versioned rate schedule; account for distinct cache and other provider-reported categories when rates are available. Label unknown or incomplete costs and avoid presenting estimates as provider invoices. Preserve the original rate basis for historical reports. Allow an administrator to update rates and clearly distinguish provider billing, subscription usage, discounts, taxes, and charges the plugin cannot observe.
- Show available request and token limits, recent errors, provider/model configuration, and reference or integration status without exposing credentials. Provide links to existing settings and history; avoid claiming that all provider calls are measured until coverage is verified.
- Provide role-gated controls for allowed models, per-user request limits, output and context budgets, data retention, and optional warning thresholds. If a plugin-side budget guard is implemented, define its scope, aggregation window, concurrency and reservation behavior, failure handling, and approximate nature; test it before calling it an enforced limit. Provider-console spending caps remain separately managed.
- Treat usage records as potentially sensitive: minimize stored content, separate audit metadata from prompts and images, enforce access and retention, and support deletion or export according to site policy. Do not record API keys, tokens, or full model payloads in usage logs.
- Define normalization per provider and method so cached input is not counted twice when a provider includes it in total input. Extend the existing interface or instrument below it to capture every actual provider call, including retry and tool-turn calls. Record unknown image or other billing units as unknown; do not infer cost from token counts alone. Specify how historical entries and partial failures are reported and reconciled.

**Acceptance:** provider-reported usage is attributed once across a multi-call conversation; the dashboard displays token categories, estimated cost and missing data honestly; role restrictions, rate changes, retries, and any enabled limit behave as documented. Reconcile a representative set of calls against provider-reported usage where available.

## Milestone 3: Figma and image reference continuity

### Figma

Preserve the link input, inspection, frame selection, and existing plan review. Retain the selected frame and available provenance across conversation turns. Explain how sections map to available components, report uncertain matches or missing components, and let the user direct revisions against a specific part of the design. Reuse existing asset-import permissions and make imports visible. Refresh a changed design deliberately, rather than re-inspecting on every message.

Verify the parent-theme/framework dependency and Figma credentials before inspection. Store reference identity and bounded derived context, not credentials; handle expired access, deleted frames, large files, API limits and stale cached references. Design import and media cleanup so failures do not leave unnoticed duplicates or remove pre-existing user assets.

### Images

Preserve media-library selection, upload behavior, supported formats, and the reduced-fidelity notice. Let users identify an image as a whole-page design reference, a section reference, or an asset to place. Keep provenance and limitations visible throughout review and subsequent turns. Make replacing or removing a reference explicit.

Use the existing stored-attachment and server-validated media path and upload capability checks. Do not promise a verified OpenAI image workflow until tested; clearly surface provider capability and verification status. Record when image bytes or Figma-derived content will be sent to a model provider.

### Visual reference comparison

Add an editor and review experience for comparing an actual rendered draft with its independently supplied Figma export or image reference: side-by-side, opacity overlay, and pixel-difference views where the reference and capture are compatible. Support the intended viewport and selected region, preserve reference and capture identity, and identify missing or uncertain coverage. Let users point to a discrepancy and discuss a targeted correction in the conversation.

Build on the framework's existing `review:rendered` and `docs/guides/rendered-design-review.md` contracts instead of creating a competing comparison authority. Existing rendered-review transport is restricted to disposable previews; a production-capable authenticated draft-preview adapter and reference access model must be designed and tested before exposing comparison on real sites. Never claim a browser comparison is available on real content merely because the isolated runner passes. Keep plan-to-tree fidelity, rendered-reference differences, behavioral/accessibility checks, and human approval as distinct results. Differences in viewport, font loading, browser and image dimensions are reported rather than normalized away; a pixel match is diagnostic, not proof of visual or functional acceptance.

### Combined references

Support text, Figma, and image inputs together. Show active references and their scope. Ask when instructions conflict, such as a Figma layout and an image reference that imply incompatible treatments.

For both the current editor workflow and the conversational editor/dashboard, make it explicit and reliable to supply a written brief together with a Figma frame **or** reference image in a single task. Accept the brief before or after choosing the reference, preserve it unchanged unless the user edits it, and show the active brief and reference together at review and generation. Carry the brief into image interpretation when the user supplies it, and into Figma interpretation/planning where applicable, as well as every downstream plan, structure and generation step. Distinguish a measured Figma extraction from model interpretation; do not claim that the model received raw Figma data or image pixels unless it actually did.

Make the primary action operate on the active combined task: clicking Generate after attaching or selecting a reference must not silently clear its plan or start prompt-only generation. If restarting, changing or removing a reference would discard a plan or conflict with another active reference, tell the user and require an explicit choice; do not silently replace their written instructions or design. Keep reference images distinct from images to place on the page, preserve existing upload permissions and provenance, and surface analysis errors and fidelity limits. When both a Figma frame and image are supplied, make each reference's intended scope clear and handle conflicts through a user decision. Preserve handoff/receipt checks and existing single-input workflows.

**Acceptance:** existing standalone Figma and image workflows still work, and their selected references remain usable across multiple conversational revisions.

## Milestone 4: Pattern discovery and use

Treat these sources separately:

- **Synced patterns:** shared WordPress pattern definitions.
- **Unsynced patterns:** saved patterns whose inserted content can be edited independently.
- **Code-registered patterns:** patterns supplied by a theme, plugin, or framework tier.

Reconcile the AI manifest and project catalogue so identity, provenance, and sync status are represented consistently. List, search, and read patterns by source, status, and category; return permitted content, fields, usage notes, and provenance. Identify shared references and independent content on a page. Report known synced-pattern usage and make incomplete scans explicit.

Inspect the existing collection and selection paths before changing them: the saved-pattern manifest is optional and content-bearing, while the project catalogue has a current 500-item bound and a permission-aware snapshot. Add pagination or a narrower query for large sites rather than treating a partial listing as complete. Respect the separate semantics of registered patterns and saved `wp_block` posts.

When inserting, preserve WordPress's intended synced-reference or independent-copy behavior. Validate block availability and placement in the actual editor context and preserve ACF and block data. Explain the consequences of the chosen pattern and ask if the user's intent is ambiguous.

### Visual block and pattern library

Add a searchable dashboard and editor library backed by the existing runtime catalog, not a second maintained registry. Show categories, keywords, descriptions, usage guidance, fields and constraints, and rendered examples when safely available. Include actual active-tier provenance, pattern sync status, valid placement, and known permitted usage; label unavailable previews, stale entries and incomplete usage scans. Let users select a component for a plan or ask the assistant why it fits. Respect post-specific placement rules and access to private content. Render examples in a contained preview without executing arbitrary untrusted code.

**Acceptance:** an editor and an external tool consumer can discover both saved pattern types, understand their behavior, and use them on a draft without changing a shared definition unintentionally.

## Milestone 5: MCP draft workflow

Implement a local MCP bridge with a dedicated authenticated WordPress connection. Design focused, bounded schemas for these capabilities; final tool names may differ:

MCP is optional and disabled by default on new installations and upgrades with no saved setting. An authorized site administrator can enable or disable it using an explicit plugin-settings switch; preserve that choice across upgrades. The MCP setting is separate from default-enabled editorial governance and does not alter the dashboard or in-editor conversation. Show connection status and setup/revocation instructions without displaying stored credentials. Enabling MCP does not itself create credentials or authorize a user.

Use a separate connection for each person, authenticated as that person's own WordPress user, not a shared administrator or service account. Use individually revocable application passwords or another supported per-user authentication method; bind each allowed MCP connection to its user and credential identity. Administrators manage site enablement and which users may connect, see non-secret connection status/last use, and revoke connection access; users can manage their own connection where permitted. Require an authenticated connection allowlist in addition to WordPress authentication, and check the current user's effective capabilities, object access, governance policy and MCP connection authorization on every operation. A permitted Author connection cannot gain site settings or edit other users' content outside their WordPress permissions through tool calls; tool availability in the client is not authorization. Apply per-user access changes immediately, including before committing an in-flight write. Do not expose generic unrestricted settings tools. Agent calls cannot provide human review approval.

### MCP access requests and notifications

When the AI plugin is active, provide an MCP options/access screen. The administrator-only controls include the default-off site switch, notification settings, pending requests, individual access decisions, connections, and audit history. Let an authenticated eligible user view only their own connection status and submit or withdraw a request even though they cannot manage site settings; clearly indicate when MCP is disabled. Enabling MCP alone does not grant access. A human administrator explicitly approves or denies the request, with an optional reason; record request, decision, actor and timestamps. Approval authorizes a connection but never grants new WordPress roles or capabilities. Prevent duplicate pending requests and stale, cross-site, forged, or unauthorized decisions; allow a user to request access again under a documented policy after denial or revocation.

An approved user creates and configures their own individually identified connection. Show its status and relevant expiry or last-use information if implemented, without retaining or redisplaying secrets. Users can revoke their own connection; authorized administrators can revoke individual connections or remove a person's MCP access. Removal immediately denies the plugin's MCP routes and preserves other authorized WordPress uses unless the administrator explicitly revokes the underlying credential. Audit decisions and connection lifecycle events without recording credentials or raw prompt/content payloads.

Show authorized administrators an in-dashboard notice/badge and pending queue for new access requests. Add administrator-configurable email notifications, including explicit recipient selection and enablement, for new requests; optionally notify requesters about decisions if configured. Do not send credentials, sensitive content or approval links that bypass authentication. Queue or record notification outcomes without changing the request/approval result; show failures for authorized administrators and allow a safe retry without duplicate approvals. Document email delivery dependencies and avoid claiming delivery solely because WordPress accepted a mail request. Do not send notifications until configured/enabled; no external messaging integration is required.

### Investigate MCP-only credential restrictions

Evaluate Frontdoor's scoped-connection pattern for credentials created by the Timberland MCP setup: identify such credentials reliably and restrict them to the necessary MCP route family at WordPress authentication time, while leaving ordinary application passwords and other plugins unaffected. Compare supported authentication methods and the behavior of REST routes, alternative REST URL forms, XML-RPC, multisite, disabled MCP, expiry, revocation and plugin deactivation. This is a feasibility/security investigation, not an assumption that normal application passwords provide per-route scope. If a reliable fail-closed restriction cannot be enforced across supported paths, state that limitation in setup and maintain the general-credential warning; do not represent the connection as MCP-only. Choose rotation/expiry rules only after the compatibility and operational review.

This restriction is specific to supported MCP endpoints. A WordPress application password acts with the WordPress user's existing permissions on other independently accessible APIs; an MCP allowlist or switch does not scope or revoke that credential elsewhere. Document credential creation, storage and revocation, user deactivation and multisite behavior, and use an explicit separate policy if an organization later requests service accounts.

Enforce the switch server-side for every MCP-specific discovery, read, proposal and write request, including calls from previously configured bridges; stop disabled requests before their MCP side effects, and recheck before committing an in-flight write. The supported bridge must use an MCP-specific authenticated route/adapter boundary which enforces the switch while preserving authorization and availability of the existing dashboard/editor APIs. Application passwords are general WordPress credentials, not MCP-scoped tokens: a credential holder could still use independently authorized WordPress or plugin APIs outside the supported MCP adapter. Disabling MCP must not claim to revoke credentials or prevent unrelated uses. Give administrators explicit instructions to revoke the associated credential if desired. Do not add an externally reachable MCP server by default.

| Group | Capabilities |
| --- | --- |
| Pages | Find and read accessible pages; create drafts; prepare and apply scoped draft edits; obtain previews. |
| Blocks | List and describe blocks; identify valid placements. |
| Patterns | List, search, and read patterns; inspect usage; use patterns on pages. |
| References | Inspect supported Figma frames and images. |
| Planning | Suggest and validate layouts; explain choices, fidelity, and gaps. |
| Content and media | Search accessible content; find and describe existing media. |
| Diagnostics | Run supported checks and state exactly which checks ran. |

Create normal editable WordPress drafts with native Gutenberg and ACF structures. Check the connected user's capabilities for each resource and action, use a page fingerprint for proposed changes, make retries safe, and report whether a change was prepared, applied, rejected, or already completed. Avoid sending credentials or unrelated content into model context. Detect conflicts, including concurrent editor activity where it can be observed, instead of silently overwriting newer content.

### Shared change review

Use shared prepare and validate contracts across conversational editor, dashboard, and MCP, with separate apply adapters for the open editor's unsaved state and server-held drafts. The direct editor adapter applies only to the open Gutenberg state and does not require Extended; remote edits to existing published pages use the Extended revision service. Present a plain-language summary and structured diff identifying the target, additions, removals, reordered sections, field and media changes, affected shared patterns, preserved content, uncertainty, and refusal reasons. Summaries must be derived from the validated proposal and current version rather than model claims. Require an explicit user action to apply a proposed change; check permissions and freshness again at application. This proposal review is separate from any required human publication approval.

Require explicit session-to-site and target binding, a defined expiration/revocation path for proposals and credentials, and a reviewable change summary before writes. Handle local HTTP connections and remote TLS deliberately; never expose the bridge beyond its intended local transport by default. Distinguish externally incurred model usage from plugin-side usage in responses and dashboard reporting.

**Acceptance:** a real MCP client can inspect the site, create a draft from a brief or reference, make a targeted follow-up edit, and return a preview; stale writes are refused.

## Milestone 6: Pattern creation and editing

Allow authorized users to create named synced or unsynced patterns from a selected section, a proposed layout, or a deliberately duplicated pattern. Support categories and optional AI usage notes. Validate content and clearly state whether the result is shared.

Support explicit editing targets:

1. **Page content:** revise an independent page instance without changing the shared definition.
2. **Saved pattern definition:** prepare and apply a change to the pattern itself.

For a synced definition, show the known impact and require an explicit apply action. If the intent is unclear, ask whether to change the shared pattern or make an independent copy for the current page. Support deliberate duplication or detachment where appropriate, stale-version checks, permissions, and revisions or another tested recovery mechanism. Add the corresponding MCP operations once the shared workflow is ready.

Test changes to synced pattern overrides and bindings against supported WordPress versions before enabling them; if their safe behavior is not implemented, report that limitation and leave them unchanged. Usage scans must include supported reference locations and state their coverage; never claim an exhaustive impact count without proving it. Account for users who can edit a page but cannot edit the shared pattern itself.

Code-registered pattern source changes require identifying the owning tier and using an appropriate development workflow; never silently rewrite shared theme, plugin, or framework source as a page edit.

**Acceptance:** users can create, read, edit, duplicate, detach, and use supported saved pattern types; a shared change cannot be mistaken for a page-only change.

## Milestone 6a: Governance and human review

Build a review pipeline for AI-assisted drafts, proposed changes to published pages, and—when enabled—shared pattern changes. Provide a review queue in the plugin dashboard and a status summary in the editor. The pipeline is a distinct human editorial approval; existing developer-handoff approvals, generation receipts, automated validation, and model responses do not substitute for it.

### Policy and roles

- Governance and the human-review pipeline are enabled by default for new installations and existing installations without an explicit setting. Preserve any explicit administrator choice to disable governance. Show the default, covered scope and enforcement limits prominently during setup and upgrade, and provide an administrator-managed settings switch. Until a valid review policy is configured, block governed plugin/MCP publication rather than bypassing review; draft creation and review setup remain available. When explicitly disabled, preserve the existing WordPress workflow. Disabling is an authorized human action that explains its effect, is audited, and retains prior review records under the retention policy. Neither a model nor an MCP client may change the setting or approve a review.
- Provide a site-level policy managed by an authorized administrator: covered content types and actions, whether review is required, eligible reviewer and publisher capabilities, the number or stages of approvals, optional separation of author and reviewer, and how rejected or expired reviews are handled. Define a usable conservative default policy and test upgrade and activation behavior before rollout; communicate changes to existing-site administrators. The default-enabled state must not imply that unsupported WordPress-wide paths are protected.
- Default review permissions follow the user's requested WordPress-aligned policy: administrators and editors may approve their own or another user's work, while Authors may approve their own eligible posts but cannot approve others' work. WordPress core grants Authors capabilities to publish their own posts; it does not provide this custom approval workflow by default. Implement with explicitly assigned review and self-approval capabilities, check candidate authorship and effective WordPress post-type/object permissions at action time, and do not grant Authors permission to edit or publish pages or others' posts. Additional roles and stricter separation of duties may be configured by an administrator. A user with multiple roles is governed by their effective granted capabilities, and approval never grants WordPress publish or edit rights.
- Model authors, reviewers, publishers, and administrators as capabilities mapped to WordPress users and roles, not model-provided claims. Recheck permissions at submit, approval, and publication. An external assistant or its MCP application-password connection cannot approve on behalf of a human merely because it invokes a tool; require a separately authenticated human action in the WordPress review interface. Approval does not itself grant publishing rights.
- Let administrators assign or identify reviewers, view the review queue, and change policy with appropriate authorization. Show policy scope and effect before saving. Record policy changes; define how existing pending approvals are re-evaluated when policy or a reviewer's access changes.
- Allow configurable exceptions only through a separately authorized, explicitly reasoned human override, if the site chooses to enable them. Record the actor, reason, content version, policy, and time. Overrides must not be silently available to agents or imply bypass of unrelated WordPress controls.

### Review workflow and evidence

Use an explicit lifecycle such as draft → submitted → in review → changes requested or approved → published, with withdrawal, resubmission, and expiration where configured. WordPress post status and review state are distinct; define their mapping and behavior for draft, pending, scheduled, published, trashed, and restored content.

The review screen should show the exact proposed revision and rendered preview where available, a diff against the relevant prior version, author and AI-assistance provenance, selected Figma/image references, validation and verification results, unresolved issues, and known shared-pattern impacts. Restrict access to private content and references. Distinguish checks that passed, failed, were skipped, or are unavailable; automated checks inform the human decision but do not approve for them. Reviewers can approve, request changes with comments, or reject; authors can inspect the feedback and resubmit. Notify users in the dashboard; any email or other delivery integration requires separate configuration and user authorization.

Bind every approval to a server-measured immutable candidate identity and policy version, including post content, relevant settings and metadata, selected template, and dependencies that influence the published result. Determine how referenced media and synced patterns are versioned or measured; where dependency changes cannot be detected reliably, mark review stale or require renewed review rather than implying they are covered. Changes after submission invalidate or require re-review according to a documented policy; keep historical decisions for audit. Recheck the candidate, permissions, approvals, dependencies, policy and required checks immediately at publish or scheduled execution, with concurrency protection so a change cannot slip between verification and publication.

### Enforcement and operations

- Enforce the gate on all plugin-owned publishing and apply operations, including MCP and scheduled actions. WordPress editor publishing must also be gated for the configured scope before advertising the workflow as effective in the editor. Inventory and test relevant WordPress REST, editor, quick/bulk edit, WP-CLI, scheduled transition and third-party integration paths; explicitly document unsupported or privileged bypass paths. Do not promise protection against direct database access, disabled plugin enforcement, or incompatible third-party code.
- Decide and test fail-closed behavior for covered actions when policy, approval or audit state cannot be verified. Define migration, plugin deactivation, failure recovery and break-glass behavior with clear administrative visibility; no implicit bypass. Ensure edits to already-published content and shared patterns cannot evade review through a separate update path. Do not block ordinary ungoverned content outside the chosen policy scope.
- Record append-only or tamper-evident, access-controlled events for submission, review decisions, changes, invalidation, policy updates, overrides and publish outcomes. Include actor, time, target, candidate and policy identity, decision and reason; never record secrets. Define retention, export, deletion, multisite boundaries, and the limits of audit integrity.
- Expose review status and queues in the dashboard and editor; MCP may read status and prepare or submit a review request if authorized, but human approval occurs in the WordPress review UI. Show actionable reasons when publishing is blocked, without leaking private reviewer comments.

**Acceptance:** an author creates or revises covered content and submits it; an eligible human reviews the exact candidate and approves or requests changes; publishing succeeds only while required approvals and policy are valid. An intervening content, relevant dependency or policy change invalidates approval, and unsupported enforcement paths are disclosed rather than presented as protected.

## Milestone 7: Publishing and live editing

Add explicit MCP publishing only after draft workflows and the configured human-review gate are reliable. Check publish permissions separately. Stage and preview MCP changes to already-published pages through Timberland Extended's revision-draft service, then recheck permissions, approval, policy, validation, and the content version when that service applies the candidate to the original. Direct conversational-editor proposals continue to operate on the open editor state and follow normal WordPress save/publish controls plus any applicable AI governance; they do not require Extended. Provide an audit trail and tested revision or recovery path for server-side applies. Evaluate a site-hosted MCP endpoint separately after use of the local bridge.

### Cache and live-version diagnostics

Expose an administrator-capability-aware dashboard view and optional read-only assistant tools showing the saved/published target, identifiable origin build or content version, detected cache layers, relevant cache headers, last known purge and any unknowns. Use the framework's existing cache APIs and invalidation hooks; do not introduce a parallel purge mechanism. An origin/edge probe must report its actual evidence and whether a response is authenticated, cached, redirected or missing an identity header; lack of a header is unknown, not proof of freshness. Probe only approved site URLs with bounded timeouts. Permit a scoped cache clear only through an explicit authorized action, report which layers were actually cleared, and avoid promising third-party cache invalidation. Keep plugin-facing explanations separate from implementation details.

**Acceptance:** an editor can understand a prepared change, compare a compatible reference against the exact draft, and see a measured cache/live-status report without confusing unknown status with a successful publish or verified design.

## Verification

Use a real WordPress fixture with active framework, plugin, parent-theme, and child-theme contributions. Cover:

- Existing text, Figma, and image workflows as regression tests; reference selection, replacement, provenance, and image fidelity notices across turns.
- Prompt + Figma and prompt + image, entered in either order, in direct and multi-step generation: verify the written brief reaches reference interpretation where supported and the confirmed reference plan reaches downstream requests. Clicking the main generation action after reference selection must retain the intended reference or explicitly request a restart; test reference replacement, failure, handoff capture, single-input behavior and conflicts. Use intercepted requests and a real WordPress/browser fixture with synthetic references; do not infer success merely from visible UI state.
- Site-wide conversation without a page, authorized draft creation and idempotent retry, linking and resuming in the editor, and cross-user access boundaries.
- Usage attribution across multiple calls, cached and unknown usage, failures and retries, historical rates, estimate labeling, administrator permissions, retention, and tested budget controls if enabled. Verify external MCP model usage is not misrepresented as measured.
- Conversation continuity, saves and reloads, editor undo, manual edits, selected-section changes, and unrelated content preservation.
- Synced patterns used by multiple pages, unsynced independent copies, creation, definition edits, duplication, detachment, permissions, overrides where supported, and recovery.
- Gutenberg blocks, nested content, ACF fields, active registries, code-registered patterns, and tier ownership.
- Unsaved editor work, concurrent edits, stale proposals, safe retries, interrupted operations, and conflict feedback.
- User capabilities for pages, patterns, media, and publishing; private content boundaries.
- Handoff gates, generation receipts, verification enrollment, and the existing isolation requirements.
- At least one real MCP client: authentication, schemas, read operations, draft creation, edit, and preview.
- MCP default-off on new install and upgrade, authorized administrator toggle, preservation across upgrades, denial of every MCP route while off (including previously configured clients and an in-flight write), and successful editor/dashboard operation regardless of the switch. Verify per-person identities, allowlisting, authorization on every operation, administrator/user connection revocation, per-object role restrictions, immediate disablement and role changes; an Author cannot access another user's restricted content, change settings, or invoke human approval. Verify disabling MCP does not claim to revoke WordPress credentials or block unrelated uses of them.
- MCP request/withdraw/approve/deny/re-request flows, dashboard notice visibility, role and multisite isolation, configurable mail recipients, mail failure/retry without changing approvals, connection setup/revocation and audit privacy. Exercise the credential-scope investigation's supported authentication paths, including plugin deactivation and unrelated application passwords; if not proven, UI must state the limitation.
- AI and Extended settings with either or both plugins active, both activation/load orders and separate capability boundaries; old AI settings URLs, stored settings and secrets remain functional after navigation changes.
- Model, Figma, image, network, and authentication failures with understandable recovery.
- Reference comparison binds the intended draft, reference, region, viewport and capture conditions; missing resources, differing dimensions, lack of production-preview support and incomplete states remain visible. Confirm diagnostic differences cannot be mistaken for acceptance.
- Visual component library reflects active tiers, editor placement and permissions, including synced/unsynced patterns; rendered example failure and incomplete usage are surfaced. Verify all three clients use the shared validated change service while preserving editor-unsaved-state behavior.
- Cache diagnostics distinguish origin, edge, stale, missing-header, unauthorized and failed probes; check authorized scoped clears, third-party cache uncertainty and no unintended purges.
- Multi-turn provider adapters, bounded context, untrusted reference content, invalid tool calls, cancellation and interrupted sessions; image-provider capability and verification status.
- New installation, upgrade of an already-active installation, multisite boundaries, storage migration, retention/export/uninstall, and disabled or missing dependencies.
- WordPress autosave, locks and an independently opened editor with unsaved changes; explicitly test the uncertain-state refusal path. Test duplicate requests and partial-failure recovery for draft and shared-pattern writes.
- Accessible keyboard and screen-reader operation of the dashboard, editor conversation, review, and approval flows; supported responsive admin layouts.
- Human-review transitions, reviewer and publisher capabilities, optional separation of duties, exact-version binding, rejected and expired reviews, policy changes, changed media or shared-pattern dependencies, concurrent edits, and scheduled publish rechecks.
- Administrator and editor self-approval and approval of others, Author approval of their own eligible posts but refusal for others' work, multiple roles/custom capabilities, role changes and per-object permission checks; confirm human approval never confers publishing rights.
- New-install and upgrade governance defaults, preservation of an explicit administrator opt-out, absent or malformed policy, audited authorized disablement, and no agent or MCP approval/configuration bypass. Verify draft work remains available while governed publication waits for policy or approval.
- With Extended active, dashboard and MCP use its shared linked revision draft for an existing published target; without it, those remote edits are refused. The direct editor prompt can still propose and apply changes to the open published page's unsaved Gutenberg state without Extended. Test both editor states, normal save/publish behavior, applicable governance, conflict, human review, and Extended apply/recovery. New and unpublished pages retain the appropriate ordinary draft workflow.
- Governed publishing through the editor, REST, MCP, quick/bulk edit, WP-CLI and scheduler as supported; intentionally test disabled-plugin, unavailable storage, third-party integration and documented bypass behavior. Verify model or MCP calls cannot impersonate a reviewer and audit records do not leak private data.

## Milestone dependencies and release gates

1. Complete the runtime matrix, provider conversation contract, storage/upgrade strategy, authorization model, and shared draft service before enabling site-wide or MCP draft creation.
2. Release a text-only editor conversation and dashboard against that foundation; preserve the existing one-shot workflow and make the new features opt-in while compatibility is validated.
3. Add reference continuity, the visual component library and pattern discovery/use after their source, permission, and fidelity contracts are covered. Add rendered comparison for real drafts only after a production-capable preview adapter is verified; preserve the existing isolated review boundary. The dashboard can expose these as each capability is ready.
4. Enable MCP draft writes only after the same draft service, conflict handling, connection setup, and real-client acceptance tests pass. Provide read-only tools earlier if useful.
5. Enable shared-pattern definition writes only after impact disclosure, permissions, overrides/bindings and recovery tests pass; retain a read-only fallback for unsupported cases.
6. Deliver the default-enabled governance policy, human review queue, and verified enforcement for each claimed publishing path before enabling governed publishing through the AI editor. The open-editor path must work without Extended and apply only to the user's editor state before normal save/publish controls; enforce applicable review policy there. Deliver the Extended-owned revision service before enabling dashboard or MCP writes to existing published pages. An administrator may disable governance explicitly. Demonstrate staging, conflict handling, recovery and audit for each path. Add cache/live-version diagnostics as publish support matures. Release each milestone with operator documentation, migration notes, feature disablement and a rollback path.

Campaign and experiment functionality is out of scope for the shared Timberland framework and AI page builder. Consider it separately in an organization-specific project such as `updater-starter` when requested.

## Future: controlled content transfer between sites

Timberland pages use native WordPress blocks, so ordinary copy and paste remains a supported and often sufficient way to move content. Improve that workflow incrementally; do not assume Frontdoor's composition migration or copy a database. The existing framework `docs/guides/controlled-promotion.md` describes a synthetic-only, provisioned protocol and is a source of dependency and recovery lessons, not authorization or a production migration service.

### First delivery: compatibility inspection and guided copy

- Let an authorized user select a page or section and produce a bounded, shareable description or export of its native block content and declared dependencies. Make exactly what will be included visible before export, and exclude secrets, unrelated private content, credentials and site configuration. Continue to permit normal Gutenberg copy and paste without requiring the plugin.
- Inspect against the destination's actual registered blocks, ACF field/schema availability, pattern and theme/template context, and permitted post type. Report missing or incompatible dependencies and source/destination differences; do not equate a shared name or matching numeric ID with compatible identity. Show skipped and unknown resources explicitly.
- Identify media, links, terms, and saved synced/unsynced or code-registered pattern references where supported. Offer a guided destination mapping or user selection: use an existing destination pattern, create an independent destination pattern when supported, or insert an independent copy. Respect the semantics of synced references and never mutate a shared pattern silently.
- Show source and destination context, a reviewable summary, and applicable permission or validation failures. Make no destination write during inspection. Avoid promising that arbitrary third-party block data, opaque IDs, custom tables, or remote resources have been resolved.

### Later delivery: reviewed portable package and draft import

If guided copy proves insufficient, add a versioned, bounded package and authenticated destination import to a **new draft**, with explicitly mapped logical identities for referenced attachments, media bytes when authorized, links, terms, and pattern dependencies. Check actual source bytes, MIME and permissions, generate destination-native attachment metadata, and define licensing/ownership and cleanup behavior. Require a user-reviewed mapping and plan, use durable idempotency and a receipt that distinguishes created, reused, skipped, and conflicting items, and refuse unresolved dependencies rather than overwriting existing content. Restrict package contents and size, avoid arbitrary file paths, URLs or executable code, and recheck the destination state before writes. Recovery must remove only unchanged resources owned by the import and must refuse when later edits or references make cleanup unsafe.

Use the same content, validation, session, review and audit services as the editor where appropriate. Keep ordinary WordPress capabilities and optional human review in force; a package or MCP request cannot grant itself destination authority. Code, templates and dependencies are installed separately through their normal release process. Test real multi-tier sites with native ACF fields, media, synced patterns, failed and interrupted imports, repeated import, stale mappings, permissions and partial rollback. Begin with read-only inspection; introduce production import only after a dedicated trust boundary and real-host acceptance are defined.

**Acceptance:** an editor can determine whether selected content will work on a destination and understand missing dependencies before making any changes. If later import is enabled, it creates a reviewable draft with a truthful receipt and no silent shared-resource changes.

## Delivery and planning budget

Deliver milestones 1–5 incrementally, beginning with text conversation, the site-wide dashboard and basic usage accounting, and safe draft edits. Dashboard draft creation requires the production draft service planned in milestone 5; deliver the service earlier as a dependency rather than substituting the isolated-only editing API. Add richer cost and administrative controls as accounting coverage is verified. Add shared-pattern creation and editing after page edits and pattern identity are reliable. Deliver governance and human review before governed publishing and live edits; treat publication as a separate release decision.

See [implementation preparation](IMPLEMENTATION-PREPARATION.md) for the current source inventory, proposed starting contracts, real-fixture preparation, and decisions that still need prototype evidence or a product choice.

The earlier provisional estimate for milestones 1–6 was **$85–$355 in API-equivalent model usage**, with publishing and live editing an additional **$30–$150+**. That estimate predates the site-wide dashboard and usage accounting; a further **$25–$100+** was provisionally allowed for those additions. These figures also predate the dependency review, human-review governance, visual comparison, component library, shared change review and cache diagnostics and are not a reliable current project quote. Re-estimate after the runtime matrix, storage, provider adapters, test fixture, draft service, preview transport, and governance policy and enforcement scope are specified. These are speculative model-token budgets, not contractor costs, guaranteed prices, or a statement of subscription billing. Calendar time and cost depend on model choice, context and cache behavior, implementation discoveries, fixture issues, and review cycles.
