# Conversational editor and MCP implementation plan

Status: proposed. This document describes future behavior; it does not imply that any of the proposed conversational, MCP, production editing, or pattern-management capabilities already exist.

## Objective

Build a conversational page builder in WordPress and expose the same underlying capabilities to external assistants through the Model Context Protocol (MCP). Both experiences should support text briefs, Figma frames, image references, and creating, reading, editing, and using synced and unsynced Gutenberg patterns.

Deliver draft creation and revision first. Treat shared pattern changes, publishing, and editing live pages as distinct milestones with explicit scope and review.

An editor should be able to describe a page, review a proposed plan, answer questions, build a draft, and continue asking for targeted revisions. The assistant should explain component choices and gaps, preserve unrelated content, and give useful feedback throughout.

## Existing foundation and boundaries

- The editor sidebar already offers a prompt, Figma and image inputs, plan and structure review, preview, validation feedback, and insertion controls.
- The AI manifest collects site-specific blocks, fields, and patterns from the WordPress environment. The separate project catalogue distinguishes synced and unsynced user-saved patterns; the main manifest's editor-pattern entries do not currently carry that distinction.
- Existing REST operations cover Figma inspection, image decomposition, generation, assembly, and validation. Assembly returns markup and can also write history or offer a generation receipt; adapters must account for those effects.
- Image interpretation currently communicates reduced fidelity relative to a Figma frame. Keep that information visible.
- Existing insertion supports append, insert at cursor, and replace all, and connects generated content to verification.
- `ProjectEditing` is limited to provisioned disposable projects and `ProjectPromotion` to synthetic destinations. They offer useful patterns but are not production write APIs. Do not bypass their isolation or handoff controls.

## Architecture

Create shared page-building services in the plugin for site and content discovery, reference interpretation, session state, layout planning, validation, scoped proposals, preview, version checks, and audit information. Reuse existing implementation where appropriate and preserve current permissions, handoff gates, generation receipts, and verification enrollment.

Expose those services through two interfaces:

1. **WordPress editor:** a conversational panel that works with the open editor's current state, including unsaved changes.
2. **MCP:** initially a local bridge connecting an external assistant to authenticated WordPress services. WordPress remains responsible for permissions and content semantics.

MCP provides tools to external clients; it does not itself add a conversation interface to WordPress. Define bounded, versioned service contracts and identify every side effect, including model calls and possible history or media writes.

## Milestone 1: Shared foundation

1. Inventory existing generation, Figma, image, manifest, pattern, validation, handoff, and verification paths, including authorization and side effects.
2. Extract or wrap shared logic without maintaining a second source of catalog or validation rules.
3. Define structured contracts for site and page context, reference provenance, plans, pattern identities, proposed changes, validation, fidelity, verification, warnings, and failures.
4. Use the actual WordPress registry and active tier relationships as runtime authorities. Distinguish the AI manifest, registered block patterns, and other framework manifests.
5. Preserve the current one-shot workflows and their enforcement points. Add explicit authorization for any new production workflow rather than reusing isolated editing as a live-site API.

**Acceptance:** existing text, Figma, and image workflows continue to function; shared services can inspect and validate a proposal in a real WordPress fixture.

## Milestone 2: Conversational editor

Add a conversation panel alongside the current controls. Support a message composer, history, page and selected-section context, clarifying questions, readable proposals, validation feedback, and a way to resume or start a session.

The existing description, model and generation settings, Figma and image controls, pattern and layout review, preview, and insertion remain available initially. Their results feed the same session context. Existing structured questions can be presented as conversational prompts while retaining useful choices and fields.

Associate session state with the site, user, and page or pattern. Track the brief, conversation, decisions, unresolved questions, active references and their scope, confirmed plan, proposed changes, validation, and content version. Define access, retention, and deletion behavior for history and reference metadata. The editor or WordPress state remains authoritative; conversation history is context.

For edits to the open page:

- Prepare a scoped change against current editor state and present its intended effects.
- Apply approved changes through editor block APIs, preserving unrelated blocks, ACF data, attributes, manual edits, and WordPress undo where supported.
- Detect a target changed since proposal preparation; request review or regeneration rather than overwriting newer content.
- Continue the applicable handoff, generation-receipt, and verification flows.
- Leave save and publish under normal WordPress controls in this milestone.

**Acceptance:** an editor can create a page from text, review and apply a change, manually edit it, then request a targeted follow-up without losing unrelated work.

## Milestone 3: Figma and image reference continuity

### Figma

Preserve the link input, inspection, frame selection, and existing plan review. Retain the selected frame and available provenance across conversation turns. Explain how sections map to available components, report uncertain matches or missing components, and let the user direct revisions against a specific part of the design. Reuse existing asset-import permissions and make imports visible. Refresh a changed design deliberately, rather than re-inspecting on every message.

### Images

Preserve media-library selection, upload behavior, supported formats, and the reduced-fidelity notice. Let users identify an image as a whole-page design reference, a section reference, or an asset to place. Keep provenance and limitations visible throughout review and subsequent turns. Make replacing or removing a reference explicit.

### Combined references

Support text, Figma, and image inputs together. Show active references and their scope. Ask when instructions conflict, such as a Figma layout and an image reference that imply incompatible treatments.

**Acceptance:** existing standalone Figma and image workflows still work, and their selected references remain usable across multiple conversational revisions.

## Milestone 4: Pattern discovery and use

Treat these sources separately:

- **Synced patterns:** shared WordPress pattern definitions.
- **Unsynced patterns:** saved patterns whose inserted content can be edited independently.
- **Code-registered patterns:** patterns supplied by a theme, plugin, or framework tier.

Reconcile the AI manifest and project catalogue so identity, provenance, and sync status are represented consistently. List, search, and read patterns by source, status, and category; return permitted content, fields, usage notes, and provenance. Identify shared references and independent content on a page. Report known synced-pattern usage and make incomplete scans explicit.

When inserting, preserve WordPress's intended synced-reference or independent-copy behavior. Validate block availability and placement in the actual editor context and preserve ACF and block data. Explain the consequences of the chosen pattern and ask if the user's intent is ambiguous.

**Acceptance:** an editor and an external tool consumer can discover both saved pattern types, understand their behavior, and use them on a draft without changing a shared definition unintentionally.

## Milestone 5: MCP draft workflow

Implement a local MCP bridge with a dedicated authenticated WordPress connection. Design focused, bounded schemas for these capabilities; final tool names may differ:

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

**Acceptance:** a real MCP client can inspect the site, create a draft from a brief or reference, make a targeted follow-up edit, and return a preview; stale writes are refused.

## Milestone 6: Pattern creation and editing

Allow authorized users to create named synced or unsynced patterns from a selected section, a proposed layout, or a deliberately duplicated pattern. Support categories and optional AI usage notes. Validate content and clearly state whether the result is shared.

Support explicit editing targets:

1. **Page content:** revise an independent page instance without changing the shared definition.
2. **Saved pattern definition:** prepare and apply a change to the pattern itself.

For a synced definition, show the known impact and require an explicit apply action. If the intent is unclear, ask whether to change the shared pattern or make an independent copy for the current page. Support deliberate duplication or detachment where appropriate, stale-version checks, permissions, and revisions or another tested recovery mechanism. Add the corresponding MCP operations once the shared workflow is ready.

Code-registered pattern source changes require identifying the owning tier and using an appropriate development workflow; never silently rewrite shared theme, plugin, or framework source as a page edit.

**Acceptance:** users can create, read, edit, duplicate, detach, and use supported saved pattern types; a shared change cannot be mistaken for a page-only change.

## Milestone 7: Publishing and live editing

Add explicit MCP publishing only after draft workflows are reliable. Check publish permissions separately. Stage and preview changes to already-published pages, then recheck permissions, validation, and the content version at apply time. Provide an audit trail and tested revision or recovery path. Evaluate a site-hosted MCP endpoint separately after use of the local bridge.

## Verification

Use a real WordPress fixture with active framework, plugin, parent-theme, and child-theme contributions. Cover:

- Existing text, Figma, and image workflows as regression tests; reference selection, replacement, provenance, and image fidelity notices across turns.
- Conversation continuity, saves and reloads, editor undo, manual edits, selected-section changes, and unrelated content preservation.
- Synced patterns used by multiple pages, unsynced independent copies, creation, definition edits, duplication, detachment, permissions, overrides where supported, and recovery.
- Gutenberg blocks, nested content, ACF fields, active registries, code-registered patterns, and tier ownership.
- Unsaved editor work, concurrent edits, stale proposals, safe retries, interrupted operations, and conflict feedback.
- User capabilities for pages, patterns, media, and publishing; private content boundaries.
- Handoff gates, generation receipts, verification enrollment, and the existing isolation requirements.
- At least one real MCP client: authentication, schemas, read operations, draft creation, edit, and preview.
- Model, Figma, image, network, and authentication failures with understandable recovery.

## Delivery and planning budget

Deliver milestones 1–5 incrementally, beginning with text conversation and safe draft edits. Add shared-pattern creation and editing after page edits and pattern identity are reliable. Treat publishing and live edits as a separate release decision.

The conversation's provisional estimate for milestones 1–6 is **$85–$355 in API-equivalent model usage**, with publishing and live editing an additional **$30–$150+**. These are speculative model-token budgets, not contractor costs, guaranteed prices, or a statement of subscription billing. Check actual usage after milestone 1 and revise the budget for the remaining work. Calendar time and cost depend on model choice, context and cache behavior, implementation discoveries, fixture issues, and review cycles.
