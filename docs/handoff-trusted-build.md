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
results, removal of the trusted record revoking a cached approval, an acknowledgement before the save, a wrong-target acknowledgement and replays, and the stale-save controls (a human edit after the offer, a concurrent human write at the check/write boundary through a second database connection, and a row-lock probe during the guarded save). The check mapping is stated in the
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
`GenerationReceipt::offer` never completes a handoff; `GenerationReceipt::apply` (the save acknowledgement) completes it only with EVIDENCE OF A GUARDED SAVE (below) and after finding the offered canonical blocks in the stored page, bound to site/user/target/handoff/tree/record/catalogue.

## Stale generated saves cannot overwrite intervening edits (`GuardedSave`)

The editor applies a generated page through an ordinary WordPress save, so the plugin checks at the real save boundary, BEFORE the write, on core's own hooks. It recognises a plugin application
from SERVER state only (the user's outstanding receipt for that page whose offered canonical blocks are contained in the content being saved, and whose handoff is still the live, approved one);
nothing a client sends can name, omit or disable it. A save that does not carry the offered blocks is an ordinary human edit and is never refused.

For a recognised application the save runs in four steps. (1) `wp_insert_post_empty_content` (the last abort point): the approval is revalidated through the same `validate()` path with no lock held, then the page
row is locked (`START TRANSACTION` + `SELECT ... FOR UPDATE`; it joins `ProjectEditing`'s transaction when there is one) and the content stored RIGHT NOW is compared with the approved baseline. Any mismatch aborts the
write: core returns an error, REST answers HTTP 409 `taipb_stale_generated_save`, the page is byte-identical, the receipt and the handoff stay as they were. If the row cannot be locked (not InnoDB, lock failure) it
refuses: it never writes unchecked. (2) `wp_insert_post_data` records what core is about to write. (3) `wp_after_insert_post` priority 1 (before `GenerationReceipt::on_save`) ENDS THE TRANSACTION FIRST and only then
decides what happened (below). (4) `shutdown` rolls an unfinished guarded save back (a failed write).

**Obsolete offers.** A receipt whose handoff is no longer the live one (replaced by a newer prepare, cancelled, or a receipt that predates the pending handoff) has no authority. A save that newly introduces its blocks
is refused before the write exactly like a stale one (HTTP 409, no lock needed, page byte-identical), whether or not a human edited the page meanwhile; it cannot enroll anything or complete the replacement handoff
(`apply()` needs guarded-save evidence). Obsolete content is judged on its OWN: a live receipt in the same save authorises only the blocks it was approved for. An obsolete offer is acceptable in a save only when the
stored page already holds it (an ordinary edit that keeps it) or when a live receipt of that save was approved for blocks that include it (identical old and new markup: the current authorization governs and the obsolete
receipt alone never authorises anything). Live B plus newly introduced obsolete A, in either order or nested in blocks, is refused as a whole before any lock or write. When a handoff completes, its other receipts and
obsolete receipts of the very same blocks are retired; other replaced offers stay refused.

**Expired offers.** Every offer is also kept in a durable, server-owned per-post record (id, user, blocks hash and length, handoff binding; no secrets, no markup) that outlives the receipt's one-hour transient. While a
development handoff is pending for the page an expired offer remains recognised: it authorises nothing, cannot enroll or complete (the transient is gone), and a save that would newly introduce its blocks is refused
exactly like an obsolete one. Recognition ends with the operation: when nothing is pending for the page the record of an expired receipt is dropped, and its content is an ordinary save. That is the one explicit
boundary: with no handoff pending the guard has no gate to enforce. The record is bounded (200 offers per page); a further offer is refused (fail closed) rather than evicting an older one.

**The record is shared by every editor of the page, so ownership decides.** A record is dropped only when ITS OWNER has nothing left to be checked against: its receipt expired AND the owner's own workflow state (read by the
owner's user id through the runtime seam, never inferred from whoever happens to be saving) holds no pending handoff for this page on this site. Editor B's ordinary save therefore never erases editor A's recognition while
A's handoff is pending. A record whose owner or target is ambiguous, or whose owner's state cannot be read, is kept. **Absent is provable absence only**: the owner no longer exists, the owner has no stored workflow option at all, or the (well-formed) option has no record for this page. A record that is PRESENT but malformed (a scalar where a record belongs), a malformed whole stored option, a record naming another site or user, and any read failure are all `unknown`, and `unknown` keeps the record. The owner's option is read through `HandoffRuntime::pending_state_strict()`, which (unlike `pending_state()`, which still normalises a non-array value to `[]` for its established callers) returns `null` for "nothing stored", the array when one is, and throws for a present non-array value, so malformed storage is never mistaken for absence. Every change to the record (add, remove, prune) is
a read-modify-write under a per-post database lock that re-reads the stored value first, so an interleaved operation of another editor cannot discard records it did not touch; a lock that cannot be taken changes nothing
(an offer is not enrolled; a prune keeps every record). The bound of 200 is enforced inside that lock too.

**Nested saves.** A save that starts while a guarded save is in progress never inherits its authority. It is classified on its own content and target: an obsolete offer it would introduce is refused, an ordinary save
passes and is tracked as a shadow of the outer operation (its write and after-insert hooks are never mistaken for the outer save's, so the outer intended-content and evidence tracking stay with the outer operation),
and a nested generated APPLICATION is refused outright. The guard never opens a second transaction inside the first and never ends a transaction it does not own. If a nested ordinary save changes the guarded page's
content after the guarded write, the read-back no longer equals what was written and the outcome is reported as uncertain (no evidence, no completion).

**Transaction outcome.** The guard checks the result of `COMMIT` (wpdb returns `0`, not `true`, on success: only `false` is a failure), rolls a failed commit back explicitly and re-reads the row AFTER the transaction ended.
Only a successful COMMIT plus a read-back equal to the content core wrote is evidence; receipts are consumed and the handoff completes only from that evidence, never from this connection's uncommitted view.
A failed commit whose read-back is the approved baseline is `not-saved` (certain); a failed ROLLBACK, an ambiguous commit, a commit that reported success but lost the write, or any read-back that is neither the
baseline nor the written content is `uncertain`. Both make the REST response an error (HTTP 500 `taipb_guarded_save_failed`, `data.outcome`) whatever core answered, reconcile the object caches, consume no receipt and
leave the handoff pending; non-REST callers read `GuardedSave::last_failure()`. An uncertain outcome is never replayed automatically: a page that is not the approved baseline refuses the retry as stale. If the
release step itself throws, the guarded state is kept so shutdown can still roll back. When `ProjectEditing` owns the enclosing transaction the guard never commits or rolls back: evidence is staged from the in-transaction
read-back and is only durable if the owner commits; the owner's failure path calls `GuardedSave::outer_transaction_failed()` (evidence discarded, caches flushed) and reports a failed ROLLBACK as uncertain.

Completion needs that evidence: `apply()` refuses (and consumes nothing) for any receipt bound to a handoff when no guarded-save evidence exists for it in this request, and `complete()` revalidates against the content
measured under the lock, not the historical hash copied into the receipt. The evidence is also recorded as `guarded_save` in the generation state. Refusal never consumes the receipt: once the page is back at the
approved content (or the dependency is restored) the same save succeeds. Because the row lock is held from the check to the commit, a concurrent writer cannot interleave; it waits (InnoDB) and, if it arrives after the
guarded save, is an ordinary later human edit.

`ProjectEditing::apply` (scoped edit) enrolls its receipt BEFORE its write when a handoff is pending, so the same guard recognises it. Saves for other targets or by other users are not guarded (they cannot complete
anything). Limits: the guard applies only while a handoff exists for the page or a receipt carries one (production sites without a sealed effective catalogue never have one); a human who pastes the offered blocks while a
handoff is pending is treated as applying them and is subject to the same check (cancel the handoff to drop it); an InnoDB deadlock/timeout surfaces as a refused save; a second write in the same request after a failed
guarded write is not re-guarded (the request ends).
