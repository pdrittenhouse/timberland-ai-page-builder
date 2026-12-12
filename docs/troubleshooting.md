---
title: Troubleshooting
---

# Troubleshooting

| Symptom | Likely cause | What to do |
|---|---|---|
| No **Generate Layout** panel in the editor | The editor script is not built, or you cannot edit posts | Run `npm run build` in the plugin directory. The script is only enqueued when `build/index.asset.php` exists and the user has `edit_posts`. |
| Model selector is empty, or generation says a key is not configured | No provider key | Add `TAIPB_API_KEY` or `TAIPB_OPENAI_API_KEY`, or set a key on **Settings > AI Page Builder**. The **Environment** section shows which keys are detected. |
| "Hourly rate limit reached" or the daily equivalent | Per-user limits | Wait, or raise **Rate Limit (per hour/day)**. |
| A user cannot generate | Role not allowed | Add the role to **Allowed roles**. |
| Figma reading is refused, or an admin notice mentions the Figma layer | No Timberland theme active (the framework arrives through the theme), or no token | Activate a Timberland-based theme; configure `TAIPB_FIGMA_TOKEN` or the settings field. |
| Stale design after editing in Figma | Readings are cached up to one hour | Refresh, or run `wp taipb figma-flush --url=<frame url>`. |
| New or changed blocks are not offered | Stale manifest | Regenerate the manifest on the settings screen, or `POST /wp-json/taipb/v1/manifest/regenerate` as an administrator. |
| A page is large and details seem missing from output | The component-context budget trimmed field detail | Raise **Component Context Budget**, set `TAIPB_TOKEN_BUDGET`, or use the `taipb_token_budget` filter. The report states what was withheld. |
| Generation is refused for a page with a pending development request | The site holds a pending request for that page | Supply a verified developer result in **Get help completing this design**, or choose **Cancel this development request**. |
| Out-of-memory errors on large layouts | Block parsing of large generated content | The plugin raises the admin memory limit and avoids rendering content in editor REST requests; also review host PHP memory settings. |
| Handoff export looks incomplete | Capture issue or changed description | Read the notices above the prepared text; prepare again after changing the description. |

## Getting more information

- The settings screen **Manifest** section shows block, layout and pattern counts.
- Provider errors are shown with credentials redacted. If you see `<redacted>`, the original text contained a key-shaped string.
- Operators: see [Operator testing](OPERATOR-TESTING.md) for the test entrypoints and what each does and does not prove.
