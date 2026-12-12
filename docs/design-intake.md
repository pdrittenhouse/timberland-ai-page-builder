---
title: Design intake
---

# Design intake

A design can enter the builder in three ways. In each, the scope you choose limits what may change; a full-page reference never implies permission to replace a page.

## In the editor

| Input | How | Notes |
|---|---|---|
| Description | Type under **Describe the layout you want** | Sent to the provider as written. |
| Figma frame | **Figma frame link**, then **Read design** | Needs a Figma token. The reading is cached for up to one hour. |
| Image | **Build from an image**, **Select or upload a design** | PNG, JPEG, GIF or WebP, up to 5 MB. Screenshot observations are inferred from pixels: exact fonts, hidden states and vector originals cannot be known from an image. |

## Design specification (disposable projects)

For development work the plugin can produce a structured design specification: `POST /taipb/v1/project/design-spec` (administrator, disposable project only) or the offline `tools/project/design.php`. The specification separates measured facts from inferences, uncertainties, missing assets, deviations and states. Deviations are proposals until a separate review accepts them. Details are in [Isolated design intake and development](DESIGN-DEVELOPMENT.md) and the framework guide `docs/guides/design-intake-development.md`.

## Matching against the catalogue

Before declaring a gap, compare the design with the site's effective catalogue. See [Project catalogue](PROJECT-CATALOGUE.md). A matching plan is advisory (`authorization: none`).

## Rendered review

To compare actual browser output with a supplied reference, see [Rendered review](RENDERED-REVIEW.md). Plan-to-tree fidelity and browser review are separate measurements; there is no single design score.
