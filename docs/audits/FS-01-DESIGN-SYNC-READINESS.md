# FS-01 · Capability gate

[Implementation trace](FS-01-INFRASTRUCTURE-AUDIT.md) · [Identity](FS-01-PROVENANCE-AND-IDENTITY.md) · [Tests](FS-01-REGRESSION-BASELINE.md)

|Capability|Current implementation|Repository|Evidence|Verification status|Reuse strategy|Missing work|Risk|Milestone|
|---|---|---|---|---|---|---|---|---|
|Site inventory|Builder 1.1.0, 51 list results|Builder|MCP site_info and list_blocks|Verified|Reuse read surface|Reconcile runtime registration separately|Medium|FS-01|
|Link and retain|Editor URL, private design evidence|Builder|ProjectEditing:13,150|Partial|Separate binding|Post-bound capture, permissions, lifecycle and migration|High|FS-02|
|Identity|Explicit adoption and generated IDs|Builder|ScopedContent:17–44|Partial|Adapt|Occurrence/slot map, duplicate detection across clones|High|FS-03|
|Snapshots|Measured checks and transient readings|Builder|VerificationRun:32, FigmaReading:16|Partial|Extend|Immutable accepted pairs and history|High|FS-03|
|Manual freshness|Inspection refresh|Builder + framework|FigmaReview:168–181, FigmaClient|Partial|Adapt|Fresh normalized scoped reading and parity proof|High|FS-04|
|Editor-open checks|No sync hook identified|Builder|src/index.js, plan FS-04|Documented only|New|Async deduplication, stale response cancellation|Medium|FS-04|
|Semantic merge and selective policy|Scoped edits only|Builder|ScopedContent:44, specification Merge semantics|Missing|New pure comparator|Per-path conflict and dependency groups|High|FS-05|
|Shared patterns|Search, usage and separate approvals|Builder|PatternLibrary:20–24,106 and PatternWriter:115–288|Implemented|Reuse lookup|Bounded usage cannot guarantee all consumers. Exclude shared writes|High|FS-05|
|Media and dynamic data|Import and attachment checks|Builder|FigmaAssets:92, MediaIdentity|Partial|Separate mutation|Preserve live products, menus and queries. Stage assets independently|High|FS-06|
|Preview|Isolated plan and preview draft|Builder|ProjectEditing:189–191,257|Partial|Adapt|Private selected-operation preview and dirty-buffer checks|High|FS-06|
|Save and recovery|Handoff guards, scoped revisions and recovery|Builder|GuardedSave:101, ProjectEditing:263–295|Partial|Dedicated adapter|Atomic stale check, history, paired restore and retry|Critical|FS-07|
|AI interpretation|Existing model generation|Builder|MarkupGenerator, LLMClientFactory|Partial|Optional suggestions|Consent, redaction, never authorize writes|Medium|FS-08|
|Scheduled checks and webhooks|No sync worker identified|Builder|Plan FS-09, Plugin.php|Documented only|New|Authenticated queue, replay protection and backoff|High|FS-09|
|Disposable acceptance|Harness present|Builder|tests/isolated/run.py|Blocked|Reuse|Provision offline runner|Critical|FS-01 and FS-10|

## Proposed pilot scope

Only provisioned unpublished draft pages and posts. Start with a page. Require all [existing isolation checks](FS-01-INFRASTRUCTURE-AUDIT.md), authenticated requests, nonce for interactive mutations, per-post capability, approved source access and explicit scoped administrator approval. Deny custom types, shared definitions, global configuration and publication. Restrict ACF to a registered button label after confirming effective key, type, companion and lock behavior. Restrict core to plain paragraph text with valid serialized HTML and round-trip validation. Preserve wrapper attributes, URLs, style, media, unknown fields, local siblings, locked descendants and synced references. Exclude unsupported adapters until runtime evidence passes.

**Read-only MVP.** Independently disable link, compare, write and automation. Use a separate explicit link/adoption confirmation. A check reads current saved state and a complete authorized export or parity-proven fresh frame, emits typed proposals and never edits blocks, imports media or calls a model. Default monitor only. Narrow eligible paths by inherited exclusion, layout/content/settings policy and locks before planning. Show dirty-editor warning, partial source, throttling, expired access and unresolved mappings explicitly. Never poll on frontend views.

**Draft gate.** Require DS-02 contract and DS-04/05 specimen and serializer. Bind an expiring plan to actor, post, content, policy, source, catalogue and approved dependency groups. Accept IDs only. Rebuild under a writer lock and reject changed inputs or active editing. Record recoverable revision and accepted pair before mutation. Verify untouched siblings and saved tree before committing history and advancing baselines. Reject unavailable revisions. On uncertain persistence freeze writes, reconcile staged attachments and restore both checkpoints. No normal-site deployment until independent review. The [plan](../FIGMA-DESIGN-SYNC-PLAN.md) sequencing fits if FS-02 remains offline design work until disposable acceptance.
