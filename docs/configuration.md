---
title: Configuration
---

# Configuration

The plugin has one top-level admin section, **AI Page Builder**, with **Conversations** (anyone who can edit pages and holds an allowed role, while conversations are on), **Settings** and **Block Curation** (administrators). Configuration comes from three places: constants defined in `wp-config.php` (or the environment's own bootstrap), the settings screen at **AI Page Builder > Settings**, and a small number of filters. Constants override stored settings, so an environment can supply credentials without them reaching the database.

All names below are read from the plugin source (`includes/`).

## Credentials

| Setting | Constant | Settings screen field | Notes |
|---|---|---|---|
| Anthropic API key | `TAIPB_API_KEY` | **API Key** | The constant wins over the stored option. |
| OpenAI API key | `TAIPB_OPENAI_API_KEY` | **OpenAI API Key** | The constant wins over the stored option. |
| Figma access token | `TAIPB_FIGMA_TOKEN` | **Figma Access Token** | The constant wins; a stored token lives in its own option, not in `taipb_settings`. |

Keys saved through the screen are encrypted at rest when the install has usable salts and OpenSSL; the **Environment** section reports whether a key is configured, from a constant or the option. Stored values are never rendered back into the form. Leave a key field blank to keep the stored value. Prefer constants on shared or managed hosting:

```php
define('TAIPB_API_KEY', '<your Anthropic key>');
define('TAIPB_OPENAI_API_KEY', '<your OpenAI key>');
define('TAIPB_FIGMA_TOKEN', '<your Figma token>');
```

The model list in the editor only offers models for providers that have a key. Provider error text is passed through credential redaction before it is shown.

## Settings

Stored in the `taipb_settings` option. Defaults are from `Plugin::get_default_settings()`.

| Setting | Default | Meaning |
|---|---|---|
| Default Model | `claude-sonnet-5-5` | Available models: Claude Sonnet 5.5, Claude Opus 5.5 (Anthropic key); GPT-4o, GPT-4.1 (OpenAI key). |
| Max Output Tokens (`max_tokens`) | `8192` | Output ceiling per request for the Anthropic client. |
| Component Context Budget (`token_budget`) | `0` (use the built-in 8,000) | Target size of component context in a prompt. See below. |
| Block Context Mode (`context_mode`) | `tools` | `tools` lets the model fetch field detail for the blocks it chooses; `inline` puts it in the prompt. Any other value is saved as `tools`. |
| Rate Limit (per hour) | `20` | Per user, enforced with transients. |
| Rate Limit (per day) | `100` | Per user. |
| Allowed roles (`allowed_roles`) | `administrator`, `editor` | Roles that may generate. |
| Include Genesis Layouts | on | Include layout definitions in context. |
| Include Editor Patterns | on | Include registered editor patterns in context. |
| Post-Publish Checks (`expect_post_publish_checks`) | off | Tells the editor that someone runs the generated-page verification queue for this site. Turning it on does not run a browser. |
| Custom System Prompt | empty | Extra instructions added to the system prompt. |

### Token budget

`PromptBudget` resolves the component-context ceiling in this order, later steps overriding earlier ones:

1. Shipped default, `8000`.
2. `taipb_settings['token_budget']`, when greater than zero.
3. The `TAIPB_TOKEN_BUDGET` constant.
4. A per-request `ignore_budget` context, which sets the ceiling to unlimited.
5. The `taipb_token_budget` filter, which receives the ceiling and the request context.

A ceiling of `0` or less means unlimited, and the report says the budget was not enforced. The budget never blocks generation: a large page generates with less field detail and a report saying so. Tokens are estimated at four characters per token.

### Filters

| Filter | Purpose |
|---|---|
| `taipb_token_budget` | Adjust the prompt token ceiling per request. |
| `taipb_curated_metadata` | Adjust curated block guidance. |

## Curation

**AI Page Builder > Block Curation** (`manage_options`) lists every registered block, its shipped guidance and this site's overrides, stored in `taipb_curated_overrides`. It changes what the model is told site-wide, so treat it as configuration.

## Manifest

The plugin keeps a manifest of blocks, layouts, patterns, post types and taxonomies in the `taipb_manifest` option. Regenerate it from the settings screen, or with `POST /wp-json/taipb/v1/manifest/regenerate` as an administrator, after adding or changing blocks.

## WP-CLI

`wp taipb figma-flush` clears cached Figma readings (`--url=<figma url>` or `--all`). WP-CLI is optional.

## Constants used only in disposable test environments

These are set by operators of isolated test projects and have no use on a normal site. They are listed so they are recognizable, not as a setup step.

| Constant | Role |
|---|---|
| `TAIPB_DISPOSABLE_JOB` | Identity of a disposable job; must match the stored `taipb_disposable_job` option. |
| `TAIPB_ISOLATED_VERIFICATION` | Enables generated-page verification runs in a disposable project. |
| `TAIPB_ISOLATED_PROMOTION` | Enables the synthetic promotion and scoped-editing runtime. |
| `TAIPB_PROMOTION_LEASE`, `TAIPB_PROMOTION_PUBLIC_KEY` | Host-provided lease file and public key for synthetic promotion. |
| `TAIPB_TRUSTED_BUILD_KEY_FILE` | Key file for reading trusted build records. |
| `TAIPB_VERIFICATION_COLLECTOR_URL`, `TAIPB_VERIFICATION_COLLECTOR_KEY`, `TAIPB_VERIFICATION_PROFILE_SHA256`, `TAIPB_SYNTHETIC_INPUTS` | Measured-input adapter for verification. |
| `TAIPB_TEST_FRAMEWORK_ROOT` | Environment variable for the unit tests: path to a framework clone. |

Do not define these on a real site. See [Operator testing](OPERATOR-TESTING.md).

## Conversation history

Under **AI Page Builder → Settings → Conversation history**, enter the number of months to keep an author's conversations and save changes. The default is **12 months**. Enter a whole number from 1 to 120. Missing or invalid submissions preserve the previous valid setting. This site-level setting applies to existing and future conversations, separately on each site.

The clock starts at the last successful save in UTC. Reading a conversation does not extend its life. Expired conversations are excluded from reads and exports immediately. Shortening the period can hide older conversations as soon as you save. Increasing it can make unpurged history visible again. After cleanup, the plugin cannot restore a conversation.

The daily `taipb_expire_conversations` WP-Cron job deletes up to 50,000 expired conversations per run. A low-traffic site may run late. If WP-Cron is disabled, schedule normal WordPress cron processing on the host. The job continues while the plugin is active even when the conversation feature is switched off. Deactivation stops the job and preserves data.

Only the author can resume a conversation through the service. Authorized WordPress personal data exports and erasure requests include conversation history. Conversations are stored as JSON in the site's database. Site operators with database access and backups may still have copies. Do not put credentials in prompts. This policy does not control provider retention, existing generation history, backups, development logs, pages or media.

Draft retry records are stored separately. They contain a request fingerprint, proposal digest, draft ID, receipt ID and creation time. They remain until site-level plugin uninstall so repeating a request cannot silently create another page. Uninstall also removes the site's conversation table and cleanup schedule. On a network, deleting the plugin cleans every site of the network.

### Phase 1 switch

Conversation services are **off by default**. The retention setting is available before enablement. Changing it does not enable chat. Turn it on with the **Enable page conversations** checkbox under AI Page Builder → Settings → Conversation history (administrators only, `manage_options`), or by `define('TAIPB_CONVERSATIONS', true);` in `wp-config.php` before WordPress loads. When the constant is defined it decides alone, true or false, and the checkbox is shown locked, so a host can force the feature on or off. Back up the database first: enabling creates the plugin's tables on the next page load. Switch the checkbox (or the constant) off to disable new conversations and draft writes; stored conversations are kept until they reach the retention period (the cleanup schedule keeps running once the tables exist) and draft retry records stay until uninstall. On a multisite network the checkbox is stored per site, so any site administrator can enable it for their own site; define the constant network-wide to lock it. Existing one-shot controls remain available. Even with the switch off, a few things stay present: the conversation entries in Tools → Export/Erase Personal Data (they return nothing on a site that never enabled it), the retention field, the user-deletion cleanup hooks (on a network they visit each site), and, on a site that was enabled once, one-shot generation receipts still go to the `taipb_receipts` table. Nothing else is written and no object-cache swap happens. The editor panel, dashboard, MCP and publishing workflows belong to later phases.

See [the foundation and verification guide](conversation-foundation.md) before enabling the switch.
