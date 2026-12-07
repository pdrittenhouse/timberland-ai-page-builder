# Handoff application path: server-owned gate and trusted build records

Scope: synthetic/isolated environments only. Who the real operator is, and which account owns the trusted key, is **undecided**; nothing here
provisions a real one. Same-UID host processes remain trusted: this is workflow integrity, not OS isolation.

## 1. What the server derives (B1)

`POST /taipb/v1/handoff/prepare` captures the actual registry snapshot (`ProjectCatalogueRuntime::capture`), builds the sealed effective
catalogue from it (`ProjectCatalogueBuilder`, a PHP port of the framework builder for every field `CatalogueIntegrity::verify` re-derives),
and verifies it against the provisioned roots AND the snapshot (`HandoffCatalogue::effective`). Editor and developer candidates, eligibility
exclusions, guidance and gaps come from that catalogue; the analysis is bound to project, target post, current content hash and catalogue
identities. Model-reported gaps never enter it. Known gap: Twig docblock `parameters`/`unresolved_inheritance` are empty in the PHP-built catalogue
(stated in its `limitations`). When no authoritative catalogue can be captured (not an identified disposable environment, or a source changed
mid-capture) the manual export still works from the generation manifest, labelled `generation-manifest`, and creates no mandatory gate.

## 2. Mandatory gate (B2)

When the analysis requires development, the server stores a pending record (per blog and per authenticated user, a user option; never a
transient, never a request flag). While it exists, content for that target cannot be applied except through:

* an accepted developer result for the exact target, current page content, block tree and scope (approval is recorded in the server record), or
* an explicit cancel: `POST /handoff/cancel` with the server-issued nonce and edit capability; logged as an abandonment.

Omitting or nulling `developer_result` / `handoff_analysis` or sending any marker changes nothing; a caller-supplied analysis is only compared with
the server's record. An operation that names no target is covered by any pending record of the user (otherwise omitting `post_id` would bypass it).
Re-preparing without gaps cannot clear a pending record; re-preparing with gaps replaces it and drops any approval.

Enforcement points: `/assemble`, `/generate` (refused before the model is called), `GenerationReceipt::offer` (the choke point every plugin generation
path enrolls through), `ProjectEditing::prepare`/`apply` (scoped native edits; promotion applies through them).

Out of scope by design: a human editing the page directly in WordPress is not a plugin path and is not stopped. After the approved markup is
enrolled the handoff completes; a scoped edit leaves its record in place until cancelled or replaced.

## 3. Trusted build records (B3)

`tools/handoff/produce-build-record.php` (CLI only, `--synthetic-only` required, key file mode 0600) reads the actual build result, artifact tree,
build log, check results and evidence files, the block tree, the analysis, and the fresh catalogue/snapshot/roots; recomputes every hash; refuses on any
mismatch; and writes the HMAC-authenticated record to `--store-file` or, with `--wp-load`, to the `taipb_trusted_build_records` option. There is no REST
route that signs or writes records, and the returned developer manifest cannot certify its own checks: its `evidence_sha256` values must equal the
record's. The reader's key is the file named by the `TAIPB_TRUSTED_BUILD_KEY_FILE` constant (not `wp_salt`); absent or short fails closed.

Formats: build result `production-build-result` (exit_code 0, `build_sha256`, `outputs[{file,sha256}]`, `log_sha256`, `subject{analysis_sha256,
fresh_catalogue_fingerprint}`, `candidates[{id,source_sha256}]`); check result `taipb-check-result/1` (`kind`, `status`, `subject{build_sha256,
tree_sha256,scope_sha256,analysis_sha256,catalogue_fingerprint,target_post_id,candidates}`, `evidence[{file,sha256}]`).

Native proof of the full path is NOT part of the unit suite: `tests/isolated/run.py --handoff-chain --development-project ...` (script `tests/isolated/handoff-chain.cjs`) runs it in a
disposable WordPress: prepare from the sealed effective catalogue, a REAL offline production build of the developed component after the handoff exists, the real framework visual
queue specs and screenshots as checks, `capture-effective.php` / `describe-build.php` / the real producer CLI inside the provisioned container, the developer result, assemble,
the supported REST save, the save acknowledgement that completes the handoff, and the rendered page. Controls: wrong job, an unprovisioned fake loader, omitted/forged/other-tree/stale
results, removal of the trusted record revoking a cached approval, an acknowledgement before the save, a wrong-target acknowledgement and replays. The check mapping is stated in the
script: `render` = canary + load-order + css-complement + generated-media specs, `accessibility` = the axe spec, `performance` = the CSS-budget spec only (a budget gate, not a Lighthouse score),
`visual` = a smoke check (non-blank, no overflow, two captures within 8/255 per channel). None of these is design or performance approval.
`tests/isolated/handoff-browser.cjs` still exercises the sealed-catalogue prepare, the pending gate, forged/omitted results and cancel through the real editor UI.

## Disposable-root guard for `--wp-load` (C)

`--wp-load` now also requires `--expected-root DIR --job-id p2-...`. Before the loader is included, `tools/handoff/DisposableRootGuard.php` verifies the HMAC-bound
`taipb-provisioning.json` that `tools/handoff/provision-disposable-root.php` wrote when the fixture was provisioned: root, job, fixture database identity and the exact
bytes of `wp-load.php` / `wp-config.php` (config is read as text, never executed). After the loader runs and before any option write, the LOADED constants and the
`taipb_disposable_job` option must match. `--store-file` (offline) mode is unchanged. `TrustedRecordStore::write_option` reads the row back and compares the record, so a
failed write is detected and an unchanged value is not mistaken for a failure.

## Approval is revalidated, completion follows a verified save (A, B)

`HandoffWorkflow` stores the submitted developer result with the approval and runs ONE `validate()` (DeveloperResultGate against the live catalogue, trusted record,
evidence, target/content identity and tree) on first submission, on every use of a cached approval (assemble, offer, scoped edit) and again at completion.
`GenerationReceipt::offer` never completes a handoff; `GenerationReceipt::apply` (the save acknowledgement) completes it only after finding the offered canonical blocks in the stored page, bound to site/user/target/handoff/tree/record/catalogue.
