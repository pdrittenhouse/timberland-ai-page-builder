---
name: design-to-component
description: "Build, extend or restyle one block, pattern or component from a design while retaining native contracts, ownership, behaviour and consuming-page verification."
---

<!-- generated-agent-pointer v1; edit canonical skill/manifest or generator -->

Select the project theme from the trusted runtime identity or the existing job contract. A plugin or site directory cannot identify the active theme by itself. For a containing theme, read its style.css Template header and resolve the declared parent among installed themes. Read that parent's Composer configuration (including config.vendor-dir) and composer/installed.json within that configured vendor directory. Locate the unique installed pdrittenhouse/timberland package using its install-path metadata and resolve symlinks; verify its composer.json package name. Do not execute Composer scripts, read auth.json, guess slugs, assume a plugin tier, or follow an unrelated sibling theme. If identity or installation is missing or ambiguous, report the prerequisite instead of inventing a path.

Within that framework, read docs/agent-skills/design-to-component/SKILL.md. Resolve supporting links from that canonical directory and framework-relative tool paths from the package root. The read-only skills:resolve CLI can verify this discovery once the framework is located; pass an explicit selected theme for site/plugin contexts.

This discovery pointer confers no write authority. Reuse the established user scope; all destination operations remain separately gated.
