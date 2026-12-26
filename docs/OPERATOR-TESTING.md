# Plugin testing and operator entrypoints

Plugin-specific test instructions. The long, shared procedures (readiness stages, environment setup, the complete check matrix, the frozen pilot matrix, backup and recovery, provisioning, transition and rollback, acceptance) are maintained once, in the framework's operator manual, and are not copied here:

Each procedure is identified by its source path in the framework repository. A hosted copy, when available, is published from the framework's main branch when its docs workflow runs; that address may not be live.

- Operator testing and controlled-rollout manual: framework `docs/operations/index.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations>)
- Readiness stages: framework `docs/operations/readiness-stages.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations/readiness-stages>)
- Test environment setup: framework `docs/operations/test-environment-setup.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations/test-environment-setup>)
- Automated check matrix: framework `docs/operations/check-matrix.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations/check-matrix>)
- Frozen pilot matrix: framework `docs/operations/frozen-pilot-matrix.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations/frozen-pilot-matrix>)
- Backup and recovery: framework `docs/operations/backup-and-recovery.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations/backup-and-recovery>)
- Pilot provisioning and authorization: framework `docs/operations/pilot-provisioning.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations/pilot-provisioning>)
- Controlled transition and rollback: framework `docs/operations/controlled-transition-and-rollback.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations/controlled-transition-and-rollback>)
- Human acceptance and known checks: framework `docs/operations/human-acceptance.md` (hosted, may not be live: <https://pdrittenhouse.github.io/timberland/operations/human-acceptance>)

The plugin's own documentation is built locally from its `site/` folder (see the plugin `README.md`); it has no publishing workflow. Nothing on this page authorizes a pilot, a release or a change to any real site. Passing these tests proves only what each entry below says.

## Unit and static checks (fast)

Prerequisites: PHP 8.1 or newer, Composer, and the Node range required by the framework. Use independent clones; never run against a live site.

```sh
composer install
TAIPB_TEST_FRAMEWORK_ROOT="$FRAMEWORK_CLONE" composer test    # PHPUnit unit suite
npm ci --include=dev
npm run test:handoff                                          # node --test tests/js/*.test.mjs
npm run build                                                 # run twice; hashes must match and build/ must not change
```

- The framework checkout is chosen once, in this order: `TAIPB_TEST_FRAMEWORK_ROOT` (the directory containing `src/`; a wrong value stops the run with an error and never falls back), a framework vendored under a theme (`themes/<any>/vendor/<vendor>/<package>`), then a sibling checkout named `framework` or `timberland` next to this plugin. The PHP bootstrap exports the choice to child processes. The JavaScript tests resolve it through `tests/js/framework-root.mjs`. If nothing is found the run stops with a message naming these options. A suite that stopped at the start is blocked, not passed. The unit suite is pure logic and never loads WordPress.
- The PHPUnit configuration fails on warnings, notices, deprecations and risky tests.
- `TAIPB_TEST_FRAMEWORK_ROOT=<framework> composer analyse` (PHPStan, level 5, with a ratchet baseline) and `composer sniff` (PHPCS) run from a plain clone once Composer dependencies are installed. At the tested commit they are **not clean**: 19 PHPStan errors and 32 PHPCS errors plus 49 warnings, identical at the preceding commit and not baselined. Report the counts, not a pass.

## Redaction and manual handoff controls

- The shared corpus `tests/fixtures/handoff-redaction-corpus.json` is read by both `tests/js/handoff-redaction-corpus.test.mjs` and `tests/unit/HandoffRedactionCorpusTest.php`; they must produce the same exact outputs, leave no secret, and be idempotent.
- Redaction is best-effort pattern matching, not secret detection. Never put real secrets into a handoff.
- Export tests: `tests/unit/HandoffExportTest.php` and the `tests/js/handoff-*.test.mjs` files. Browser coverage: the `--handoff` mode below.

## Isolated end-to-end runner (Docker and browser)

`tests/isolated/run.py` is the single integration runner. It always needs `--core-cache` (a verified clean WordPress core copy) and `--output` (an empty directory outside every repository). Docker with the locally cached pinned images and a local Chrome or Chromium (`PHASE2_BROWSER_EXECUTABLE` or `CHROME_PATH`) are required; nothing is pulled or downloaded. Every mode uses synthetic data, scripted model responses and no paid calls.

| Mode flags | What it covers |
|---|---|
| (none) | Synthetic core with the REST and template pipeline |
| `--project-cache` | Copied project code with synthetic data, signed read-only collector, project smoke test |
| `--project-cache --catalogue-only` | Effective-project catalogue |
| `--development-project` | Design intake and development |
| `--editing` | Scoped configuration and content editing, including human-lock refusals |
| `--template-lock` | Developer-declared InnerBlocks locks on the real `acf/button` and `acf/table` through the scoped-edit route; needs the private project cache and a marked private workspace; runs alone |
| `--review` | Rendered design review |
| `--performance` | Sequential Lighthouse runs; the result is deliberately "not accepted" |
| `--promotion-control` | Synthetic controlled promotion with a host public key |
| `--handoff`, `--handoff-chain` | Manual handoff editor in the real block editor; trusted producer-to-application chain |
| `--build-development`, `--layout-project`, `--webp`, `--image-editor` | Build, generated layout, WebP and image-editor fixtures |

Mode prerequisites and exclusions (some modes cannot be combined) are enforced by the script's argument checks. Each mode requires marker files in its workspace root and a workspace under the system temporary directory; prepare it with `prepare-project.py` and `prepare-development.py`, which copy only code (never `wp-config.php`, dumps, uploads, `.env` files or credentials). Output goes to the directory you give; scratch directories and the run's containers are removed afterwards.

**Implementation gap:** the runner and its helpers hard-code a particular site-owned child theme directory and a starter theme directory name. They are not yet generic, and no maintained entrypoint runs every mode in sequence for a frozen matrix.

### Container images

The runner reads `framework/src/tools/project-promotion/runtime-images.json` and never pulls. All four pins are registry digests, so any machine can obtain the identical images. Pull them once with the commands in the framework's `docs/operations/environment-facts.md`, section "Container images". The two PHP images are private packages under `ghcr.io/pdrittenhouse/timberland-workspace-php`: run `docker login ghcr.io` with a token that has `read:packages` first. `tests/isolated/Dockerfile.webp` and the framework's `src/tools/site-workspace/runtime/Dockerfile` remain the recipes. Rebuilding gives a different digest, so changing a pin is a reviewed change with new evidence. Disk needs and the portability of pixel baselines between macOS and Linux are not documented. Measure and record them for your environment.

## Negative and mutation controls

Break the guard in a disposable copy and confirm the intended test fails, with the production source unchanged:

- `tests/isolated/guard-mutations.py --out DIR` (copies the plugin; needs `TAIPB_TEST_FRAMEWORK_ROOT`)
- `mutations.py`, `mutations-integration.py`, `catalogue-mutations.py`, `development-mutations.py`, `editing-mutations.py` (each requires its marker file in a private temporary workspace)
- Docker controls: `docker_build_timeout_control.py`; unit controls: `test_build_output_policy.py`, `test_cleanup_preserves_unowned.py`, `test_installed_build_input.py`; package controls: `package-parity-check.py`, `skill-entrypoints-check.py`.

A run that stops before any assertion is blocked, not a result.

## Open checks

- The `acf/button` and `acf/table` declared InnerBlocks lock is enforced and verified in a disposable run (`tests/isolated/run.py --template-lock`); a person still has to confirm the editor behaviour. See framework `docs/operations/human-acceptance.md`, section "Developer-declared InnerBlocks locks".
- Plugin PHPStan and PHPCS are not clean: 19 PHPStan errors and 32 PHPCS errors plus 49 warnings, identical at the preceding commit and not baselined (framework selected with `TAIPB_TEST_FRAMEWORK_ROOT`).

## Related plugin documents

[Generation and verification contracts](GENERATION-VERIFICATION.md), [Isolated verification tools](isolated-verification.md), [Manual development handoff](manual-development-handoff.md), [Trusted build records](handoff-trusted-build.md), [Configuration and editing](CONFIGURATION-EDITING.md), [Project catalogue](PROJECT-CATALOGUE.md), [Design development](DESIGN-DEVELOPMENT.md), [Rendered review](RENDERED-REVIEW.md).
