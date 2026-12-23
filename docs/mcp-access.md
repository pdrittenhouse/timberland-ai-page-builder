# MCP access (Milestone 5, slice 1: the access foundation)

MCP lets an outside AI tool that a person runs themselves read this site and, in later slices, prepare drafts as that person. This slice adds only the switch, the approval process, the central check and the audit. There are no tools yet; `taipb/v1/mcp/ping` proves a connection end to end.

## Rules

- **Off by default.** An administrator turns it on in AI Page Builder > MCP Access (`manage_options`), or a host sets `TAIPB_MCP` in `wp-config.php` (true or false; when defined it decides alone, over the screen). The choice is kept in its own option, `taipb_mcp_settings`, so saving the main settings cannot erase it, and it survives upgrades. It is separate from the dashboard and editor conversations. Turning it on creates no credential and authorizes nobody.
- **Per person, approved by a human.** A person who can edit pages and has a role the plugin allows (the same rule as the rest of the plugin) can ask. An administrator approves or denies, with an optional reason (200 characters). Approval grants no role and no capability. Two states cannot both win: every change is a compare-and-set on the current status, so a repeated or stale decision is refused. One request per person at a time.
- **Asking again.** After an administrator denies or removes someone's access they wait 24 hours (`McpAccess::COOLDOWN`). A person's own withdrawal or giving up their access has no wait.
- **Each person's own connection.** An approved person makes their own connection: an application password named "AI Page Builder MCP" with a fixed application id, bound to their approval row. Its secret is shown once, in the response that made it, and is never stored, logged or shown again. One connection at a time.
- **The gate** (`McpGate::authorize`) runs on every MCP route and is read fresh each time: the switch, the person's current capability and role, their approval, and that this request authenticated with exactly their bound application password. A cookie session or another application password is not their connection. Losing a role, being removed, or switching MCP off stops the next request; nothing is cached.
- **What disabling does not do.** An application password is a general WordPress credential. Switching MCP off or removing access does not revoke it: the holder can still use WordPress's own APIs with it. Removing access can also delete it (a separate, explicit tick). Whether a credential can be made MCP-only is a later investigation; until then this plugin does not claim it.
- **Notifications** (optional). Off until an administrator turns them on and picks recipients (current administrators only). A mail says who asked and links to the login-protected screen; it never carries a credential, content or a sign-in link. "Accepted for sending" is recorded as exactly that; real delivery is not confirmed. A failure is recorded and never changes a request; resending a notification never touches the request. Optionally the requester is told the decision and the reason.
- **Audit.** Every switch change, request, decision, connection, removal and notification outcome is recorded (who, whom, when, a short detail). Never credentials, prompts or page content. Entries are kept 24 months.
- **Per site.** The two tables (`taipb_mcp_access`, `taipb_mcp_audit`) use the current site's prefix. Deleting a user removes their access row (audited). Privacy export includes the access record and audit lines; erasure removes the record and reports the audit lines as retained (they name the account by number). Uninstall drops the tables and options. Application passwords are people's own and are not removed by uninstall.

## Routes

`GET /wp-json/taipb/v1/mcp/status`: the signed-in person's own state (no secrets). Visible while MCP is off, saying so.
`GET /wp-json/taipb/v1/mcp/ping`: through the gate. Returns who the connection acts as.

## Screen

Administrators: switch, notification settings, waiting requests (with a menu badge), people with access (connection name, made, last used), history. Everyone who could ask: their own status, request/withdraw, make or remove their connection, give up access. Non-administrators see no administrator section.

## Tests

`tests/integration/mcp-access.php` (fixture; Mailpit for mail), the browser suite `mcp.mjs` (real application-password requests), and `TAIPB_TEST_MCP_CONST=0|1` for the constant.
