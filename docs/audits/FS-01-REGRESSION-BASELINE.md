# FS-01 · Regression baseline

[Source baseline](FS-01-INFRASTRUCTURE-AUDIT.md) · [Pilot policy](FS-01-DESIGN-SYNC-READINESS.md) · [Synthetic scenario](FS-01-scenario.json)

## Verified locally

PHP CLI 8.3.7, PHPUnit 10.5.66, Node v22.23.5. Tests ran before documentation edits. No live generation, model request, Figma mutation or site save.

|Command from builder root|Outcome|
|---|---|
|`vendor/bin/phpunit --do-not-cache-result`|959 tests, 18 failures in CatalogueForgeryEntrypointTest. Wrong refusal reason due to missing explicit framework root.|
|`TAIPB_TEST_FRAMEWORK_ROOT="$HOME/Documents/Personal/timberland" vendor/bin/phpunit --do-not-cache-result`|959 passed, 8,140 assertions. Includes FigmaReadingCacheWriteTest, FigmaReviewCacheShapeTest, FigmaAssetsTest, MarkupValidatorTest, ScopedEditingTest and ScopedNestedLockTest.|
|`node --test tests/js/*.test.mjs`|72 passed, 4 failed. Three ACF oracle cases and promotion-trusted-identity import expect sibling framework.|
|Same Node command in temporary clean tracked tree|78 passed. Partial archive of tests/tools/bin/cli first failed six entries due to missing source. Full archive resolved it.|
|`docker info --format '{{.ServerVersion}}'`|CLI unavailable. Disposable integration Blocked.|

Reproduce the successful Node layout with no edits to project paths.

```sh
d=$(mktemp -d)
mkdir "$d/plugin"
ln -s "$HOME/Documents/Personal/timberland" "$d/framework"
git archive HEAD | tar -xf - -C "$d/plugin"
ln -s "$PWD/node_modules" "$d/plugin/node_modules"
(cd "$d/plugin" && node --test tests/js/*.test.mjs)
```

The initial failures are baseline environment dependencies. Counts differ because a module import failure prevents constituent tests from registering. The sibling requirement matters even when ACF_JS_DIR is set because tests/js/promotion-trusted-identity.test.mjs:9 imports a relative module.

## Blocked and skipped

FS-01 item 2 remains open. Follow [operator testing](../OPERATOR-TESTING.md). Provision Docker with cached pinned images, verified clean core, Chrome via CHROME_PATH, private synthetic project copies and separate empty output directories outside repositories. Keep production mounts, credentials and network disconnected. Run `python3 tests/isolated/run.py --core-cache "$CORE" --output "$OUT"` for baseline generation, then separate supported modes `--editing`, `--template-lock` and `--review` with fresh outputs and their documented fixture prerequisites. Record versions, saved revision IDs, serialized hashes and recovery results without customer data. Do not enable constants on the pilot. No build, paid evaluation, destination promotion or real rollback attempted.

Before FS-02 acceptance, use the scenario below as test input guidance. It is a synthetic specification, not a runner payload. Materialize real registered fields and disposable IDs. Generate with scripted responses, save, verify receipt replay and expiry, reopen Gutenberg and compare durable metadata and ACF companions. Prepare a targeted update, race a second writer, test stale denial, then apply a fresh approved plan and recover it. Compare exact untouched siblings, revision state, design evidence and rendered desktop/mobile. Refuse missing policy, mismatched job, external cache, wrong actor, invalid nonce, unavailable revisions, changed catalogue and changed locks. Test both created draft deletion and existing draft restoration. Repeat with sync disabled for legacy posts.

For FS-03–07 add duplicate and detached IDs, nested movement, local inserts, unavailable libraries, divergent edits, skipped paths, shared references, partial readings, unchanged rechecks, staged media failures, native revision restore, crash after save and retry. Require no unapproved changes and zero provider calls on known mappings.

## Verification closeout • 2026-12-25

**Partial.** Independent plugin 67771d7 and framework 2f38975 clones, sibling layout, copied plugin Composer dependencies. PHP 8.3.7, Node 22.23.5. No shared WordPress bootstrap, live write or design mutation.

* **Verified** targeted PHP rerun with TAIPB_TEST_FRAMEWORK_ROOT pointing at the sibling clone and `vendor/bin/phpunit --do-not-cache-result --filter 'Scoped|ProjectEditing|GenerationReceipt|GuardedSave|Figma|MarkupValidator'`. 229 tests passed, 775 assertions. These overlap the full suite above. Filter terms do not prove individual class coverage.
* **Verified** `python3 -m unittest discover -s tests/isolated -p 'test_*.py'` passed all 79 Docker-free controls in the disposable clones. First run failed the mode_exec_suid subcase at tests/isolated/test_build_output_policy.py:123. The execution sandbox reduced the requested 04755 to 0755 on an inert temporary file. Running the same suite outside that sandbox passed without changing any assertion. Includes output containment, cleanup, installed inputs, project descriptor and template contract. These tests do not exercise a running editor or database.
* **Verified** authorized Figma node read with shared data requested returned HTTP 200. No instances or shared metadata surfaced. Local variables endpoint returned 403. File contents and credentials stayed out of fixtures. **Blocked** for published-instance parity. Continue to require explicit structured evidence.
* **Blocked** for FS-01 item 2. Chrome is installed but no Docker CLI, local daemon socket or Compose runtime was found. Local PHP and MySQL do not satisfy tests/isolated/run.py:147,232–240. Provision Engine 28+ with Compose v2 and the exact synthetic image IDs in framework src/tools/project-promotion/runtime-images.json, verified clean core cache and isolated dependencies. Run the modes above, including rollback evidence, before checking off this item. Existing job, policy and actor gates remain mandatory.

## Update • 2026-12-25 (environment hardening)

The framework checkout is now resolved by one rule (see [operator testing](../OPERATOR-TESTING.md)), so the two baseline environment failures above no longer occur.

|Command from builder root|Outcome|
|---|---|
|`vendor/bin/phpunit --do-not-cache-result` (no environment variable)|959 passed, 8,140 assertions.|
|`node --test tests/js/*.test.mjs` (no environment variable, plain working tree)|78 passed, 0 failed.|
|`docker info`|Engine 29.10.2 with Compose 5.8.1.|

All four image pins are now registry digests. They were pulled on a clean machine and checked: `mysqli` and WebP support are present in the WebP image. 

## Isolated baseline run • 2026-12-26

**Verified, baseline mode only.** `python3 tests/isolated/run.py --core-cache <workspace>/wordpress --output <out>` passed: 56 WordPress assertions and 30 real browser assertions, including the generated-media spec (two positive cases and the targeted missing-output failure). No containers or networks were left behind.

Inputs: WordPress 7.2 downloaded from wordpress.org and checked against its published SHA-1, the plugin and framework working trees copied into a private workspace (`plugin/`, `framework/`, `wordpress/` as siblings), the four pinned images pulled by digest, Chrome through `CHROME_PATH`, Node 22.23.5, and Playwright from the plugin and framework `node_modules`.

The first attempt failed at the structured-orchestration assertion with `Class "Timberland\Framework\FigmaStructure" not found`. The cause was a harness gap, not a plugin defect: the Figma layer moved into the framework, but the baseline's synthetic WordPress had no theme to load it and did not mount the framework. `tests/isolated/run.py` now mounts the framework read-only and registers an autoloader for `Timberland\Framework\` in the baseline mu-plugin, the same resolution the PHP unit bootstrap uses.

Not run: `--project-cache`, `--editing`, `--template-lock`, `--review`, `--handoff`, `--promotion-control`, `--development-project`, `--layout-project`, `--webp`, `--image-editor`, `--performance`. These need project caches and marked private workspaces. FS-01 item 2 remains open for disposable generation, targeted editing and rollback.

## Isolated editing run • 2026-12-26

**Verified, with the limits below.** Natural Rose (parent `timberland-starter`, child `natural-rose`, spare `timberland-child`, extras `timberland-extended` and `acf-editor-palette`) was prepared as a private marked workspace and `run.py --editing` passed: 107 PASS lines, 22 WordPress assertions, the catalogue reported 51 blocks, and the contained production build, accessibility, media and CSS-budget checks passed. The recovery and rollback assertions in that run passed, including ordered recovery of a created preview, refusal of recovery after a later manual metadata edit, rejection and rollback of native content that differs from the captured revision, a failed native recovery that leaves the ticket recoverable, and retention of a pending status. The Docker-free git rollback procedure tests (`rollback_unit.py`, 11 tests) passed too.

Preparation, in order: sibling clones of the framework, plugin, parent, child and spare at their integration commits; framework generated inputs (`npm run build:prod`, `composer install --no-dev` in `lib/acf`); the plugin's production vendor; the child built natively; `prepare-project.py`; the runtime framework projection; `prepare-development.py`; `linux_native_deps.py` for the parent and child of the development project; `run.py --build-development`; then `run.py --editing` with `TAIPB_PROJECT_DESCRIPTOR` exported, because the browser step starts a nested build that reads the descriptor from the environment.

Limits. The dependency trees were copies of the installed Starter tree, not clean installs from the locks, because the child's lockfile is out of sync. `run_matrix.py` was not used, so its 60 GB free-disk preflight was not applied (this machine had about 17 GB free). Nothing was frozen, no packet was built, and the result is a focused run, not acceptance evidence. Two harness defects were fixed on the way: `prepare-development.py` passed a block category the project does not have, and `build-development.py` built its descriptor arguments without `project_workspace`.

Still not run: `--template-lock`, `--review`, `--handoff`, `--handoff-chain`, `--promotion-control`, `--layout-project`, `--webp`, `--image-editor`, `--performance`, `--catalogue-only` and the other project-cache modes.
