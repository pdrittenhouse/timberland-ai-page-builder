# timberland-ai-page-builder
Generation and disposable verification contracts, limits and reproduction steps are documented in [Generation and verification contracts](docs/GENERATION-VERIFICATION.md).

## Proposed Figma Design Sync

See the [specification](docs/FIGMA-DESIGN-SYNC.md) and [Natural Rose implementation plan](docs/FIGMA-DESIGN-SYNC-PLAN.md) for per-post linking, change review and recovery.

## Isolated project matching

See [effective-project catalogue and matching plans](docs/PROJECT-CATALOGUE.md) for on-demand runtime capture, bounded developer/editor retrieval and advisory region decisions. This workflow does not grant write permission or modify a real site.

See [isolated design intake and development](docs/DESIGN-DEVELOPMENT.md) for shared design specifications and catalogue-bound development handoffs.

For isolated typed configuration and selected-block/section editing, see [configuration and editing](docs/CONFIGURATION-EDITING.md).

For actual browser/reference comparisons and target-bound feedback, see [rendered design review](docs/RENDERED-REVIEW.md). Plan/tree fidelity remains separate.

## Testing and operator documentation

For test entrypoints, mutation controls and open checks, see [plugin testing and operator entrypoints](docs/OPERATOR-TESTING.md). The shared operator procedures (readiness stages, frozen pilot matrix, backup and recovery, transition and rollback) live in the framework's operator manual, which that page links.

Documentation map: [generation and verification](docs/GENERATION-VERIFICATION.md) | [project catalogue](docs/PROJECT-CATALOGUE.md) | [design development](docs/DESIGN-DEVELOPMENT.md) | [configuration and editing](docs/CONFIGURATION-EDITING.md) | [rendered review](docs/RENDERED-REVIEW.md) | [manual handoff](docs/manual-development-handoff.md) | [trusted build records](docs/handoff-trusted-build.md) | [isolated verification tools](docs/isolated-verification.md) | [testing and operator entrypoints](docs/OPERATOR-TESTING.md)

## Design and native assembly skills

Discover `design-to-site` and `page-assembly` through this plugin's `.agents/skills` or `.claude/skills` entrypoints. Select the theme from trusted project identity and resolve its framework through Composer installed metadata. The shared framework guide `docs/guides/agent-execution.md` covers scoped development and execution limits. Plugin discovery does not grant writes or enable real-site operations.

## Manual design-help requests

Editors can prepare a self-contained copy/download request for a developer without a running agent or an additional model call. See [manual development handoff](docs/manual-development-handoff.md) for usage, context/privacy limits and tests. This does not launch a worker or change the original site.

## Documentation site (local)

The `docs/` folder is also the content of a local Docusaurus site in `site/`, with its own `package.json` and lockfile (the plugin's root `package.json` and editor build are unaffected). It is built and browsed on your machine; there is no publishing workflow for it.

```sh
cd site
npm ci
npm run docs:start   # local development server
npm run docs:build   # static build into site/build; broken links and anchors fail the build
npm run docs:check   # same build into site/build-check, for verification only
```

Shared operator procedures live in the framework's operator manual (`docs/operations/` in the framework repository). The plugin pages reference them by source path; any hosted address is published from the framework's main branch when its docs workflow runs and may not be live.
