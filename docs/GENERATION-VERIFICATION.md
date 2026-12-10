# Generation and verification contracts

This implementation is being exercised in private, disposable checkouts. It does not authorize promotion or real-site writes. Targeted editing itself is a later phase; only its receipt interface is provided here.

## Design and field context

Direct and structured generation accept the same `decomposition` object. `DesignContext` preserves its JSON values, including section/group styles, typography, responsive relationships, image identities/crops and explicit behaviour. Zero and false are meaningful. Payloads exceeding 32 KiB or JSON depth 16 are refused, not truncated. This carries design facts; it does not certify their provenance or grant authority.

All blocks remain discoverable through the cheap catalogue. `get_block_fields` fetches at most 12 blocks per call. Optional `fields`, `categories`, `limit` and `offset` select detail. Default pages contain at most 24 fields; the maximum page is 60. Fetch more pages/categories explicitly. Categories are a discovery heuristic; exact names and storage schemas remain authoritative. Content and functional selectors are included by default. Styling/layout/behaviour fields are retrieved when needed.

The REST equivalent is `GET /taipb/v1/blocks/fields?block=acf/example`, with the same selection parameters. `contract.fields` contains types, choices, defaults, conditions and storage shape where authoritative metadata exists. `default_known` distinguishes an unknown default from an explicit false/zero/null default. `metadata_complete:false` is not permission to invent constraints. Unresolved condition references remain unknown. Oversized field contracts are explicitly unavailable. ACF companion keys stay server-side.

Structured output must use listed blocks, valid field names and bounded child lists. Tool-driven output must use admitted context. Unlisted core-block substitutions and invalid/exhausted output are explicit failures. The editor does not automatically spend another model call on a different generation path. If an existing pattern requires an unlisted block, review its supported representation rather than silently downgrading it.

## Gaps and saved content

Both paths return `gaps` separately from `context.withheld`. Reported gaps are persisted even if the structured reply is invalid. The editor shows both categories; budget refusal is not a missing component.

A validated result returns `generation:{id,state:'awaiting-save',expires_in:3600}`. Generation and insertion alone do not enroll a post. The shared `GenerationReceipt` service matches the actual persisted block sequence on `wp_after_insert_post`. It tolerates attribute-key order but requires content and block structure to match. Both generation paths omit inert alignment scaffolding where the registered block does not support it (for example Row); unsupported non-default alignment refuses explicitly. The catalogue refreshes either cache layer when live alignment supports differ. Receipt matching itself remains strict after Gutenberg saves. Receipts are scoped to the requesting user and optional target post, expire, and are consumed. Repeated acknowledgement is idempotent for the same saved enrollment.

Clients with a newly assigned post ID acknowledge a successful save using `POST /taipb/v1/generation/applied` with `post_id` and `receipt`. The server independently verifies saved content. The editor observes an actual successful non-autosave save before acknowledging. A refused save cannot enroll. A failed acknowledgement remains visibly pending with a retry action after the insertion notice clears; retry independently checks the saved fragment. An absent or different fragment cannot enroll. Saved generation state is available to authorized editors through `/checks/status`.

Direct, structured and future `targeted-edit` receipts use the same service. The latter is tested as an interface, not as a completed selected-edit feature. Receipt parsing refuses markup over 512 KiB, over 400 blocks or deeper than 24 levels; oversized jobs need smaller regions. These are operational bounds, not authorization rules.

## Disposable verification only

Verification is disabled unless both `TAIPB_ISOLATED_VERIFICATION === true` and a nonempty `TAIPB_DISPOSABLE_JOB` match the synthetic database's `taipb_disposable_job` option. Do not set these on a real destination. This marker protects against accidental targeting; it is not an account or operating-system trust boundary.

The runner first calls authenticated `POST /taipb/v1/checks/start` with `post_id`. WordPress checks permission on that exact post and captures its fingerprint before the browser runs. The response provides a run ID and a 10-minute opaque cookie for one exact GET route. Draft/private pages use the normal WordPress query and theme-template pipeline. The ticket does not log in a WordPress account, create a user or authorize REST/admin actions. Preview responses are private/no-store/noindex. Invalid IDs, extra query parameters, wrong cookies, expiration and consumed tickets are refused.

The application password authenticates the REST client, not the front-end browser. The cookie is passed to Playwright in process environment; it is not written into its temporary config. Ticket-bearing traces are disabled. Read-only generated runs retain the build-lock refusal but never seed fixtures or delete locks. Missing configured CSS budgets/requirements remain incomplete coverage, never a green result.

## Fingerprints and measured-input adapter

`VerificationRun` binds the actual post row, rendered metadata, design state, PHP/WordPress versions and five independently measured inputs: `source`, `build`, `configuration`, `media`, `reference`. The isolated project adapter fetches a fresh Ed25519-signed response from a separate read-only collector. Its immutable provisioner profile, job ID, random request challenge, algorithm and response age are checked. The worker receives only the verification public key and profile hash. A missing collector, unknown algorithm, invalid signature, stale response or unclosed symlink fails closed. A worker's `taipb_verification_inputs` filter cannot replace configured collector measurements. The old callback exists only under the explicit standalone synthetic-test seam.

`ProjectMeasurement` hashes actual file bytes, modes and modification times (templates and asset selection use them), including deployment code and vendor runtime dependencies, locks, builds, media files/variants, the provisioner's runtime image identifiers and design-reference bytes. All tables in the synthetic database prefix are scanned in a read-only consistent snapshot; rows are HMACed with a collector-only key. Rendering options, post/page options, attachment metadata and reusable content therefore participate without exporting secrets. Active configuration-class cache payloads are included because they choose filtered versus unfiltered CSS on the next render. Their timeout refresh timestamps are excluded; an expired payload is measured as absent. Other explicitly named transient/cron and verification/editor bookkeeping are excluded. AUTO_INCREMENT allocation counters are normalized because reads/report inserts must not change the content identity. Added, absent, renamed and deleted resources are measured. Development caches are excluded and blocked by the isolated HTTP transport.

The collector has SELECT permission only and a separate read-only control mount. It never bootstraps WordPress. This separates its key from the worker container, not from another process running as the same host user. It is not promotion authority. The host-account trust decision and checkpoint 2 remain required before destination integration.

Full project measurements are taken before and after a browser run. Preview requests check the local post binding on every request; a global resource change during the run is rejected when its report is submitted. First-render caches must settle before starting acceptance. The harness proves convergence rather than accepting changed resources. The project fixture uses copied deployment code with a newly configured synthetic database, not an export of real content/options.

Submit `POST /taipb/v1/checks/report` with `post_id`, `run_id` and `report`. A changed fingerprint returns 409, even within the same modification timestamp. Tickets are principal-bound, expire, and are consumed using compare-and-swap. Legacy timestamp-only submission is refused. Six named specs must each report nonzero coverage: canary, CSS complement, accessibility, load order, CSS budget and generated-media. Missing coverage is rejected; runner errors cannot be submitted as green.

These records describe test execution. They are not broker grants, signed promotion evidence, visual acceptance or permission to apply changes to a destination. Contract-version integration and checkpoint 2 remain separate.

## Media and performance limits

`FidelityReport` compares plan/tree structure and typed attachment slots. It no longer counts selector/position strings as images. It reports missing imported IDs with multiplicity and explicitly says rendered resources are not yet verified.

The browser's `generated-media.spec.js` checks real rendered IMG and background resources. Attachment candidates come from actual size metadata, existing cached srcsets and WebP variants that exist on disk. URLs are matched exactly, not by filename substrings. Missing output fails. Duplicate slots require distinct rendered occurrences. Background resources must have been fetched by the page and decode from those response bytes; the check does not request a missing expected image to make it pass.

This is not visual similarity, screenshot acceptance or a Lighthouse optimization pass. Those require completed styling/functionality, representative content and the later visual/performance phases. A synthetic fixture does not establish a real project's CSS budget or production score.

## Reproducing isolated checks

Use cached Composer/Node dependencies and installed WordPress core code. Never copy `wp-config.php`, a real database or real uploads. Only explicit private code checkouts and synthetic fixture themes/plugins are mounted.

- Unit: `TAIPB_TEST_FRAMEWORK_ROOT=/path/to/private/framework php vendor/bin/phpunit --testsuite unit --do-not-cache-result`.
- Build: `npm run build`.
- Integration: `python3 tests/isolated/run.py --core-cache /path/to/core-code --output /path/to/evidence`. Requires cached `mysql:8.0` and `timberland-workspace-php:phase1` Docker images. No image pull occurs.
- Set `PHASE2_BROWSER_EXECUTABLE` to an installed Chromium/Chrome binary if Playwright's browser cache is absent. Each test launches a fresh profile.
- Mutation controls: `python3 tests/isolated/mutations.py`, then `python3 tests/isolated/mutations-integration.py`. These refuse an unmarked checkout outside the system temp directory. Create `.phase2-isolated` only beside private framework/plugin clones. Run a final clean integration matrix after mutations.

The harness creates a unique internal Docker network, synthetic DB and copied core. MySQL has no host port. Browser traffic reaches only a loopback proxy forwarding into that fixture. The plugin is mounted read-only. Cleanup removes only the runner's named containers/network and private scratch tree. Warnings/errors in WordPress's log fail the positive run. Negative controls require the exact assertion failure and restore source bytes in `finally`; syntax errors and unrelated failures do not count.

### Actual project acceptance

Create a marked private cache with `tests/isolated/prepare-project.py --site-code <read-only-code-root> --output <private-temp>/project-cache --framework <private-framework> --parent-source <private-parent> --acf-vendor-cache <cached-acf-vendor>`. The copier excludes real configuration, DB exports, uploads, credentials and development caches. If parent npm checks need build configs/tests, stage those separately in private storage; they are not deployed by the fixture copier. Preserve the package directory name when running legacy manifest generators, which use it as a tier label.

Run `python3 tests/isolated/run.py --core-cache <core-code> --project-cache <private-temp>/project-cache --output <evidence>`. The harness activates the actual parent/child/extension/page-builder code, real ACF/Timber, builds the effective catalogue and renders generated sections through actual templates. Scripted model responses avoid paid calls. The browser exercises actual Gutenberg insertion/save/enrollment and its failure/retry path. Source/build/media/reference and option mutations must reject stale reports and restore resources. These protocol probes are explicitly distinct from the six-spec positive browser reports. Fresh browser profiles use an origin-restricted proxy; containers have an internal network and no published ports. The actual log parser rejects diagnostic corruption inside or after informational records.

Positive project acceptance precedes resource mutation probes. Probes restore both bytes and timestamps, so they cannot invalidate the fixture through cache freshness alone. Asset snapshots and full input digests bracket the complete three-page queue.
