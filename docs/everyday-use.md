---
title: Everyday use
---

# Everyday use

The plugin adds a **Generate Layout** panel and a **History** panel to the block editor sidebar for users who can edit posts.

## Generate a layout

1. Open a page or post. Choose a model if more than one provider is configured.
2. Choose generation mode with **Multi-step generation**. On (default): plan, review the structure, then assemble. Off: a single model call.
3. Enter a description under **Describe the layout you want**, then generate. Or use **Figma frame link** with **Read design**, or **Build from an image** ([Design intake](design-intake.md)).
4. If pattern candidates appear, choose **Use N selected patterns** or **Generate from scratch instead**. Cancel if neither is right.
5. Answer clarification questions if asked, then **Generate**.
6. Review the layout plan and structure, and the preview. The fidelity panel compares the confirmed plan with the generated tree; it does not inspect the browser.
7. Insert the result with **Append to page**, **Insert at cursor** or **Replace all**. **Replace all** replaces the editor content; use undo to step back.

Generation is rate limited per user (see [Privacy and costs](privacy-and-costs.md)).

## When blocks are missing

If a generation reports gaps, **Get help completing this design** opens. Use it to export a request for a developer; see [Manual development handoff](manual-development-handoff.md).

## History

The **History** panel lists earlier generations for the post. History is stored in the site database.

## Checks after saving

If **Post-Publish Checks** is enabled in settings, the editor expects someone to run the generated-page verification queue. That queue runs only in disposable test projects. See the [verification contracts](GENERATION-VERIFICATION.md).

## Existing content

Changing existing pages while keeping human-set locks, alignment and settings is covered by [Scoped edits](CONFIGURATION-EDITING.md). Those routes are for disposable projects, not for a real site.
