# Isolated effective-project catalogue

Use this workflow only in a provisioned disposable project. It has no destination write or content-assembly capability. The full workflow and limits are in the framework guide `docs/guides/project-catalogue.md`.

1. Build/register approved components and use `POST /taipb/v1/manifest/regenerate` in the disposable site.
2. Capture `GET /taipb/v1/project/catalogue-snapshot` as its administrator. Add `post_id` for a specific permitted editor context. The runtime guard refuses non-isolated capture. No application password should be placed in a model-written record or exported evidence.
3. Build with the framework's `catalogue:project` command, using provisioner-supplied `wordpress` and `framework` roots. Source mappings are local inputs, not embedded machine paths in the catalogue.
4. Browse or inspect one resource with the offline CLI:

```sh
php tools/project/plan.php --catalogue catalogue.json --query '' --surface editor --limit 12
php tools/project/plan.php --catalogue catalogue.json --query 'card' --surface developer
php tools/project/plan.php --catalogue catalogue.json --detail 'block:acf/image'
php tools/project/plan.php --catalogue catalogue.json --request matching-request.json --output matching-plan.json
```

The CLI requires cached Composer dependencies but does not load WordPress or connect to a database. Bind `matching-request.json` to the SHA256 of the exact catalogue bytes. Its only top-level fields are `catalogue_sha256`, `scope` and `regions`. Supported scopes include one section, one component and a targeted edit as well as page/site work. The framework guide documents each region field and the five strategies. Child development is the default external allowlist; trusted callers may pass repeated `--allow-tier` flags. Requests cannot widen it.

Matching decisions must review existing candidates and state gaps, assets, interactions and render/visual/accessibility/performance checks. Interaction/development decisions require functional/contract checks respectively. Proposed field configuration and registered nesting checks are not field-value validation, target anchoring or passing verification evidence. Keyword misses never prove that a component is absent.

Implement gaps in the appropriate tier, build/regenerate, recapture and rebuild/check the catalogue before assembly. `--check` needs a **fresh runtime snapshot**; reusing old JSON cannot detect changed database state. The plan remains advisory (`authorization: none`). Workspace grants, revisions, signed freshness, backups, scoped application and downstream actual-design/performance verification remain separate requirements.

## Tests

```sh
TAIPB_TEST_FRAMEWORK_ROOT=/path/to/private/framework vendor/bin/phpunit --testsuite unit
PYTHONDONTWRITEBYTECODE=1 python3 tests/isolated/run.py \
  --core-cache /path/to/cached/wordpress \
  --project-cache /path/to/disposable-project-cache \
  --catalogue-only --output /path/to/private/evidence
```

Paths are caller-supplied placeholders. The project cache is deployment code prepared by the existing guarded `prepare-project.py`, never a live database/site-config export. The harness creates only labelled disposable containers, synthetic content/options/media and a fresh DB; it cleans up its own resources. The catalogue fixture checks actual template source/render provenance for all four tiers, inactive plugin exclusion, runtime registration/regeneration, child block/pattern rediscovery, registered versus synced content, stale/source negatives, bounded retrieval and reusable/development-needed advisory plans. Synthetic references demonstrate the matching workflow; they do not certify real Figma/image fidelity.
