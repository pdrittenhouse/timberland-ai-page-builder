# Figma Design Sync implementation plan

**Proposed backlog · No milestones completed**

[Specification](FIGMA-DESIGN-SYNC.md) · [Figma pilot dependencies](https://github.com/pdrittenhouse/timberland-figma/blob/main/docs/timberland-design-system-plan.md#design-sync-coordination)

Deliver a read-only comparison first. Prove reviewed draft updates and recovery together before enabling any writes. Test the entire recognized-component path without model credentials.

## Delivery and ownership

| Track | Owner | Dependency | Outcome |
| --- | --- | --- | --- |
| FS-01–02 | Plugin maintainer and editor engineer | Current plugin checkout | Reversible link and adoption UI |
| FS-03–05 | Integration engineers in both repos | Figma DS-02, DS-04 and DS-05 fixtures | Repeatable scoped comparison |
| FS-06–07 | Editor and WordPress engineers | Validated deterministic mapping and serializer | Reviewed, recoverable draft edits |
| FS-08–09 | AI and background job maintainers | Safe comparison and save gates | Optional suggestions and automation |
| FS-10 | Designer, editor and QA | Figma DS-07 specimen and FS-01–07 | Natural Rose acceptance report |

FS-08 and FS-09 do not block manual sync. Run FS-10 again for each optional mode. Keep runtime switches for linking, comparison, draft writes and background automation independently disableable. Ship disabled until each gate passes.

## FS-01 · Establish the baseline

**Partial.** [Capability matrix](audits/FS-01-DESIGN-SYNC-READINESS.md) and [regression baseline](audits/FS-01-REGRESSION-BASELINE.md) recorded. The [closeout](audits/FS-01-REGRESSION-BASELINE.md) passed 79 Docker-free controls and 229 focused PHP tests. Disposable generation, targeted editing and rollback remain blocked by missing Docker tooling.

- [x] Inventory `FigmaReading`, `FigmaReview`, `FigmaAssets`, `ProjectEditing`, `ScopedContent`, `GenerationReceipt`, `GuardedSave` and the Gutenberg panel. Trace URL retention, durable IDs, receipt consumption, revision support and exact isolation checks.
- [ ] Test current generation, targeted editing and rollback in a provisioned disposable copy. Record versions, existing failures and missing capabilities. Keep production source and credentials disconnected.
- [x] Define supported post types, ACF/core field adapters, editor permissions and draft-only pilot scope. Prepare synthetic fixtures with local siblings, repeated buttons, locked blocks and a synced pattern reference.

**Gate** — Publish an internal capability matrix identifying what works today, what needs an adapter and what is blocked. No existing route gains broader permission.

## FS-02 · Link and adopt

- [ ] Add a document sidebar toggle, URL picker, status, preset, timestamps, pause, disconnect and history. Prepopulate only a post-bound source from verified generation evidence. Add source capture for future successful generations where missing.
- [ ] Implement private binding storage with schema migrations, access checks and cleanup. Keep secrets out of URLs and records. Validate canonical file/frame through the existing reader. Treat a relink as new adoption.
- [ ] Propose read-only operations for status, resolve and adoption preview. Separate confirm-link, policy and disconnect mutations. Verify post capability, source authorization and request nonce. Reject cross-post IDs.
- [ ] Test a generated page, a legacy post, multiple candidate frames, an inaccessible file, a duplicated page and disconnect during a check.

**Gate** — Linking never edits post content. An editor can explain which sections are managed and which are local before confirming.

## FS-03 · Identity and baseline

- [ ] Pin the shared sync extension and synthetic fixture release. Validate file/root, logical occurrence, viewport, source node, recipe slot and saved target identities. Resolve only exact approved mappings.
- [ ] Read back the saved block tree. Store per-path D0 and W0 values and parent/order evidence. Keep a versioned index of adoption and revision checkpoints independent of transient caches.
- [ ] Exercise nested and repeated instances, rename, duplicate, detach, copy/paste, post clone and one-to-many recipe expansion. Require review for ambiguous or absent target IDs. Use existing explicit adoption controls for legacy blocks.

**Gate** — A renamed or moved occurrence remains identifiable. A duplicate cannot accidentally target the original. An expired cache does not destroy the accepted baseline.

## FS-04 · Detect updates

- [ ] Add a versioned normalized projection alongside the current review projection. Compare a real plugin export and an authenticated fresh reading of the same frame. Gate automatic mode per verified capability. Preserve the existing reader's bounds.
- [ ] Implement manual refresh and a throttled asynchronous editor-open check. Deduplicate in-flight checks, skip autosaves and frontend views, cancel stale responses after relinking and expose freshness.
- [ ] Test an unrelated frame edit, dependency-only change, offline export, partial response, throttling, credential expiry and dirty Gutenberg buffer. Preserve prior evidence on failure.

**Gate** — No false update for another page. A relevant change is visible on manual refresh even during the existing cache lifetime. Missing semantic evidence requests a new export.

## FS-05 · Compare without writing

- [ ] Build a pure comparison engine over accepted pairs and current inputs. Emit typed operations with IDs, target paths, before/after values, reasons, dependency groups, conflicts and required permissions.
- [ ] Implement field and block policies ahead of planning. Test all merge cases, including null versus absent, intentional divergence, identical concurrent changes and withheld decisions.
- [ ] Diff ordered trees by occurrence. Test local inserts between anchors, divergent moves, parent deletion with protected children and shared-pattern impact. Validate the proposed tree against the current catalogue.

**Gate** — Identical inputs produce identical plans. Repeated checks preserve pending paths. No check saves content, imports assets or calls a model.

## FS-06 · Review and stage

- [ ] Build a section-level change list with filter, field comparison, source links, dependencies, remapping and conflict decisions. Mark excluded and shared operations explicitly.
- [ ] Create a server-owned, expiring plan bound to actor, post, source, policy, catalogue and content. Accept operation IDs and decisions only. Rebuild the selected result server-side.
- [ ] Render a private preview in isolation. Compare the current implementation, proposed result and approved design reference. Keep the live post untouched. Disable Apply until FS-07 passes.

**Gate** — Selecting one heading cannot update its siblings. A partial dependency group is refused. A published-source preview never changes the live baseline.

## FS-07 · Guarded draft application and recovery

- [ ] Implement a dedicated commit adapter for authorized disposable drafts. Revalidate current capabilities, locks, clean editor state, source digest and baseline under concurrency protection. Bind repeat submissions to one receipt.
- [ ] Capture revision, baseline and staged attachment inventory. Serialize through supported adapters. Read back and compare selected values and untouched blocks before recording success. Keep a resumable recovery journal for interrupted writes.
- [ ] Test a second editor saving after review, expired approval, changed Figma source, interrupted media import, failed database write, failed receipt persistence and replay. Fail closed on uncertain state.
- [ ] Restore the matching revision and baseline. Test an independent native revision restore. Verify editor reopening, accessible interaction and rendering using [generation verification](GENERATION-VERIFICATION.md) and [rendered review](RENDERED-REVIEW.md).

**Gate** — No lost concurrent edits, duplicate applications or baseline advances on failed writes. A restored draft can be compared again. Only then enable reviewed draft writes in the pilot.

## FS-08 · Optional AI assistance

- [ ] Send only explicitly selected unresolved regions and allowed catalogue candidates through existing metering and privacy controls. Show usage and require opt-in.
- [ ] Return suggestions with supporting evidence. Validate every accepted suggestion through the deterministic planner. Route missing implementations to [development handoff](DESIGN-DEVELOPMENT.md).
- [ ] Test unavailable credentials, invalid suggestions, prompt-like layer text, budget exhaustion and refusal.

**Gate** — Known mappings work without AI. An inferred match never authorizes a write.

## FS-09 · Optional automation and destination readiness

- [ ] Implement scheduled checks with deduplication, bounded retries, authorization rechecks and cancellation. Evaluate event delivery separately. Verify event authenticity, reject replays and refetch before comparison.
- [ ] Test draft-only scalar auto-apply behind a second opt-in. Require an eligible actor and an idle editor. Simulate a lost lock, relink and pause during a queued job. Fall back to review on any uncertainty.
- [ ] Before normal-site rollout, design and review a separate destination adapter, recovery support matrix, audit retention, uninstall behavior and kill switch. Preserve isolated project guards. No automatic publication.

**Gate** — Disabling automation cancels pending operations. No stale task can mutate a disconnected or published post.

## FS-10 · Natural Rose acceptance run

Use a private disposable homepage and a separate post. Record source reading, operation IDs, affected paths, revision, screenshot comparisons, receipt and rollback result for each case.

| Exercise | Expected result |
| --- | --- |
| Generate and link Home, then link a legacy post manually | Correct source suggestion and reviewed adoption |
| Rename an instance and edit Contact | No Home content proposal |
| Change heading, image and button variant | Three scoped changes with validated asset identity |
| Reorder story and FAQ, add a section, preserve a local banner | Correct order with no duplicated mobile tree or lost sibling |
| Edit body copy locally and change it differently in Figma | Conflict, no silent overwrite |
| Accept heading, keep local body, defer image | Only approved content changes. Deferred image remains pending |
| Delete a locked section or modify shared pattern | Refusal or separate impact review |
| Save concurrently, then retry after refreshing | Stale plan refused, new plan applied once |
| Accept remaining changes and check twice | Zero new operations on both checks |
| Restore previous revision and compare again | Matching baseline restored and expected differences reappear |

Release only after editor, designer and maintainer sign off on the evidence. Record unsupported cases and the verified modes separately. Roll back by pausing checks, disabling writes, reconciling incomplete receipts and restoring affected checkpoints. Retain ordinary WordPress content.
