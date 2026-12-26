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
