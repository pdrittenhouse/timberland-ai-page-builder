# Isolated design intake and development

Read the framework's `docs/guides/design-intake-development.md` for the complete contract, cache/projection versions, generator procedure, chrome/token/font/icon work, and required verification. The Phase 3 catalogue and matching request are prerequisites; see [project matching](PROJECT-CATALOGUE.md).

`POST /taipb/v1/project/design-spec` requires administrator permission and the existing disposable-project guard. Figma inputs go through `FigmaReading` and the existing metered client. Review and normalized design intake share the fetched resource; consumer projections stay separate. Screenshots accept accessible attachment IDs, hash actual file bytes, measure dimensions, and label observations inferred. No generic Figma reader, real destination operation or arbitrary URL download is introduced.

Use `tools/project/design.php` offline to normalize exported data or produce a handoff. An explicit valid `--framework-root` is required for both normalization and handoff, and maps the framework's shared design limits and PHP classes; it does not load WordPress or fetch Figma. Supply private bounded JSON files and an explicit private reference directory, never credentials. Offline reading provenance stays unverified.

For handoffs, pass `--spec`, `--catalogue`, `--matching` (the Phase 3 request), `--work`, `--review`, `--output`; `--allow-tier` is externally supplied and defaults to child. The external review binds exact SHA256 for the four input documents. All regions must have a matching decision and review; every development gap must have work. Accepted deviations are separately recorded; original facts are not rewritten. This is an advisory packet, not the workspace broker's signed grant. No code is executed and verification stays `not-run`.

Work explicitly records existing patterns, new-artifact dependencies, the upstream entry to preserve for an override, required fields/docs/schema/story/assets, and actual build/runtime gates. Template work additionally supplies `template_options` using the existing generator's supported answers (`mode`, and its page/CPT/override questions); tier/location flags cannot be supplied there. Its file identity must match the declared work name, and existing generator validation still applies. Do not guess a base layout or PHP dispatch path.

Important integration requirements:

- ACF group titles use the prefixes reported by `FieldKeyMap::group_title_prefixes()`. Inspect actual registered field maps, not just JSON files.
- Generate owner schemas with all applicable upstream `--acf` roots. Keep authored configuration guidance under `How to Configure This Block`.
- A parent's explicit child binding is an ancestry fact, not the first installed directory. Rebuild the consuming parent after child entry changes, then the child with its own dependencies.
- CSS and JS need independent provenance. An inherited interaction working does not prove a child's entry was loaded; the fixture checks a real child extension reacting to native inherited events and checks computed project CSS.
- Both generation paths accept the normalized record under the existing plan's `design_specification`. Their common prompt retains classification and the existing 32 KiB context limit. Whole-site data should be selected region by region.

## Reproduction

Use fresh private temporary framework/plugin/parent/child copies, copied dependency caches and the existing WordPress deployment cache; mark only that private root `.phase4-isolated`. Do not mark a shared checkout or use a real database.

`tests/isolated/prepare-development.py --parent-source ... --child-source ... --parent-deps ... --child-deps ...` creates `development-project` only beneath that marked root. It drives the real generators, applies the small authored fixture overlay, and delegates the collapse entry to the actual upstream source. It refuses to overwrite an existing project. Both macOS copy-on-write and Linux copies are supported; dependency caches are copied, never hardlinked to shared source. Then run `tests/isolated/build-development.py` for schema generation and full parent/child production builds. Host WP-CLI and network warming are deliberately disconnected; actual disposable-site browser requests perform runtime warm-up afterward.

Run `tests/isolated/run.py --core-cache ... --project-cache ... --development-project ... --output ...` with a dedicated headless Chrome executable if needed. This mode creates a fresh internal Docker job/DB, validates actual authenticated intake and reference identity, binds an external review/handoff, stages the built work, regenerates actual ACF metadata, assembles/saves through real services/receipts, and recaptures the catalogue. It checks actual click/Enter/Space transitions, the custom entry extension, dynamic tone CSS/custom properties and the existing six-spec queue on the new component and existing pages. It audits WordPress logs and removes its own containers/network/scratch data.

This fixture uses synthetic frame facts and explicitly records the missing real reference export. It proves the isolated development integration; it does not claim real Figma/image fidelity, run paid models, create a real-site user or authorize promotion. Complete actual-reference comparisons, real-content Lighthouse work, native-host/trust decisions and checkpoint 2 before destination integration.

Work owner identity is derived from the actual catalogue parent/child. Plugin work must explicitly name an active plugin component. The external tier allowlist does not authorize a different owner. Tier schema checks retain all intermediate ACF roots in baseline-to-owner order, matching artifact checks.

Imported listener/initialization modules must be declared as side effects in the owning package when its `sideEffects` policy excludes JavaScript. The fixture declares only its own `collapse/extension.js`, preserving normal tree shaking elsewhere. A source import alone does not prove production execution; require the resulting real DOM state/event effect.
