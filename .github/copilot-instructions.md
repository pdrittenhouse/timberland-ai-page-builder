# Copilot instructions

This repository is the Timberland AI page builder plugin. It adds no instructions of its own: the Timberland skills below are the single canonical guidance, already discovered by GitHub Copilot from `.agents/skills`.

## Use the existing skills

Open the skill that matches the task and follow it. Do not restate or copy skill bodies.

- [`design-to-site`](../.agents/skills/design-to-site/SKILL.md): Build or refine a site, page, section, component or targeted edit from a design using the effective project catalogue, native assembly and measured visual feedback.
- [`page-assembly`](../.agents/skills/page-assembly/SKILL.md): Assemble or edit real editor content using the current project catalogue, existing field mapping and native scoped save protocol; not template development.
- [`site-checkpoint`](../.agents/skills/site-checkpoint/SKILL.md): Capture, inspect and recover a disposable task workspace using its trusted broker; real-site backup and restore remain unsupported.
- [`timberland-framework`](../.agents/skills/timberland-framework/SKILL.md): Develop within the framework and its consuming themes or plugins using existing tier-aware generators, contracts, builds and verification tools.
- [`design-to-component`](../.agents/skills/design-to-component/SKILL.md): Build, extend or restyle one block, pattern or component from a design while retaining native contracts, ownership, behaviour and consuming-page verification.
- [`project-optimization`](../.agents/skills/project-optimization/SKILL.md): Optimize a completed project against actual page content after styling, functionality and correctness checks, or diagnose local versus production performance.

Each entry is a generated pointer. It explains how to locate the installed framework package and which canonical skill to read there. If the framework cannot be located unambiguously, report the missing prerequisite instead of inventing a path.

## Boundaries that stay in force

- **Explicit theme selection.** Select the project theme from the trusted runtime identity or the existing job contract, never from a directory name, an alphabetical sibling, a design reference or a guess. A plugin directory cannot identify the active theme by itself: pass the selected theme explicitly and verify it, and do not assume a plugin tier.
- **No write authority.** The skills and this file confer none. Real-site writes, WordPress or database operations, promotion, deployment and release stay separately gated and are not authorized by this file or by the skills.
- **Secrets.** Never read, print, copy or commit `.env`, `auth.json`, tokens, keys or database dumps.
- **Evidence.** Report a build, test or review as done only when it was actually run in this session, with its command and exit status; otherwise say it was not run.

## Microsoft 365 Copilot

A reusable, owner-created Microsoft 365 Copilot agent for planning and requirements (no code execution) is documented once in the `docs/guides/microsoft-365-copilot.md` page of the installed framework package. Nothing in this repository configures it.
