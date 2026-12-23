---
title: Privacy and costs
---

# Privacy and costs

This page describes what the plugin sends to model providers and to Figma, what it stores locally, and where limits are set. It is derived from the plugin source; if you change the code or add filters, re-check it.

## What is sent to a model provider

When you generate, plan, structure or assemble a layout, the plugin sends a request to the provider whose key you configured (Anthropic through `ClaudeClient`, OpenAI through `OpenAIClient`). The request is built from:

- **Your text.** The description you type, clarification answers, and (for section or component work) the plan or structure derived from them.
- **Site vocabulary.** A system prompt made of fixed rules, the catalogue of available blocks (names, titles, field definitions), nesting rules, the selected post type's context, layouts, patterns, and any pattern markup you selected. Block field detail can be fetched on demand (`tools` context mode) or placed inline (`inline` mode).
- **Your instructions.** The **Custom System Prompt** and any curated block guidance from **AI Page Builder > Block Curation**.
- **Design input.** For **Build from an image**, the image bytes (PNG, JPEG, GIF or WebP, 5 MB maximum) are sent to the provider as a base64 image. For a Figma link, the site's server reads the frame from the Figma API using the Figma token, and a bounded summary of the frame (structure, text, styles) is used in prompts. The full raw Figma tree is not placed wholesale into model context.

The opt-in conversation service also sends the supplied user and assistant turns to the selected provider. History stored locally is not automatically submitted. Treat text and references as potentially sensitive.

API keys are not placed in prompts. Provider error text is passed through credential redaction before it is shown. Do not put secrets or personal data into your description: it is sent as written.

The OpenAI image path is written to the provider's specification but has not been verified against the live service; `vision_is_verified()` reports `false` for it. Use the Anthropic path for image input.

## What is not sent

Preparing a **manual help request** (copy or download) calls the site's own `/handoff/prepare` route, which compares your design with the site's catalogue and writes nothing. It does not call a model provider. The exported text is yours to review before sharing; its redaction is heuristic pattern matching and cannot guarantee that free text contains no secret.

## What is stored on your site

| Data | Location |
|---|---|
| Private conversation history when enabled | Site table `{prefix}taipb_conversations`, in plain JSON. [Retention settings](configuration.md#conversation-history) default to 12 months after the last update. Daily cleanup, personal data requests and site uninstall can remove history. |
| Retry fingerprints, proposal digests, receipt and draft IDs | Site table `{prefix}taipb_draft_keys`. No conversation text. Kept independently until site uninstall to prevent duplicate creation. |
| Generation history: prompt, generated markup, model, token counts, validation result | Table `{prefix}taipb_history`; removed on uninstall |
| Settings and stored keys | Option `taipb_settings` (keys encrypted at rest when the install can); Figma token in its own option |
| Fetched Figma readings | Transient cache, up to one hour and 8 MiB per reading; `wp taipb figma-flush` clears it |
| Pending development requests | A per-user option, keyed by post |
| Gap log | Option `taipb_gap_log`, newest 200 entries |
| Rate-limit counters | Transients per user |

## Where cost limits are set

| Control | Where |
|---|---|
| Output tokens per request | **Max Output Tokens**, default 8192 |
| Prompt component context | **Component Context Budget** (`token_budget`), the `TAIPB_TOKEN_BUDGET` constant, or the `taipb_token_budget` filter; default target 8,000 tokens. It trims detail, it never refuses to generate |
| Requests per user | **Rate Limit (per hour)**, default 20, and **(per day)**, default 100 |
| Who may generate | **Allowed roles**, default administrator and editor |
| Which provider and model | Keys configured, plus **Default Model** and the editor's model selector |
| Multi-step versus single call | The **Multi-step generation** toggle; multi-step makes several model calls |

The plugin does not set a spending cap with your provider. Set one in the provider's console. Image decomposition, Figma reading, clarification, planning and assembly each can make model calls; check the History panel and your provider's usage for actual consumption.

## Operator and test runs

The unit suite uses a fake model client and makes no paid calls. Documented operator test modes state whether they call a provider; none of the checks in the [Operator testing](OPERATOR-TESTING.md) page needs paid calls unless you choose to run a live evaluation.
