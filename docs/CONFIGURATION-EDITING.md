# Isolated configuration and scoped editing

Read framework `docs/guides/configuration-scoped-editing.md` for the API contract, native adapter coverage, exact presence/type semantics, conditional dependencies, scope, durable targets, draft behavior, revision/context retention, transactional recovery and actual-content build/verification procedure.

The runtime entrypoints are `POST /taipb/v1/project/edits/context`, `/prepare`, `/apply`, `/status` and `/recover`. They remain disabled without the existing disposable environment identity and a trusted provisioner policy. They are not real-destination grants. Use the executable synthetic policy fixture only in the guarded test harness; do not install it on a site.

Existing generation/assembly primitives and receipts remain authoritative. Supported registered core structures are explicitly listed by `MarkupAssembler::CORE_STRUCTURE_TYPES` and must also be admitted by policy. Existing native core warnings remain visible in a prepared validation result; only the specifically approved registered-core informational warning can be admitted. Any other validation warning or error prevents saving.

Use actual returned target paths and hashes for explicit legacy identity adoption. A normal scoped edit then uses the durable ID, post context and exact subtree hash. Unaffected canonical sibling blocks, wrappers and metadata must remain equal. Unknown/static insertion points fail; they are never guessed.

The fixture first demonstrates configuration round trips, native rollback, stale/manual edit refusal and published-source draft previews. It then creates a real assembled ACF page with logical attachment IDs, applies a selected block update, exports the native `SafelistScan`, runs complete parent/child builds against those actual values, and executes the existing browser queue on the draft and real consumers. The test runner only writes within the marked private workspace and runner-owned containers. `PHASE5_SKIP_BUILD=1` is a diagnostic probe seam, not accepted production-build evidence.

Context/recovery tickets have bounded transient retention; preserve the separate workspace checkpoint. No paid model call, live database, site user, baseline, remote repository or real-site file is changed by these isolated checks.
