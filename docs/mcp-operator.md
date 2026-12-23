# MCP: setup for site operators

This connects an AI client you already use (Claude Code, Claude Desktop, or another MCP client) to a WordPress site that runs the AI Page Builder. The client's own model does the thinking; the plugin never calls a model for MCP and spends nothing on the site's provider budget.

What a connected client can do: read pages, blocks, patterns, media details and Figma frames the person could already see, check block markup, and make or update **draft** pages. It cannot publish, delete, or change a published page. See `mcp-access.md` for the exact rules and routes.

## Read this first: what the connection secret is

The secret the plugin issues is a normal WordPress **application password** for the person. **Today it is not limited to the MCP routes.** Anyone holding it can use it for anything that person's account can do over the WordPress REST API and XML-RPC, not just the plugin's tools. Treat it like that person's password:

- Keep it in a file only they can read (mode 600), never in a repository, chat or screenshot.
- The plugin's own routes check it again on every call (switch on, person approved, this exact credential), and an administrator can remove access at any time, which stops those routes at once and deletes the credential.
- Restricting the credential to the MCP routes is possible; it has been measured but is not built yet. See the feasibility notes kept with the project. Until then, approve only people you would trust with their own login over the API.

## Turn it on (administrator)

1. **AI Page Builder > MCP Access**: switch MCP on (or define `TAIPB_MCP` as true in wp-config.php, which then decides alone). It is off by default. Turning it on does not turn conversations on.
2. Optional: choose who is told about new requests (the screen says whether WordPress accepted the mail; delivery is not confirmed).
3. A person with the Editor role (or another role allowed in the plugin settings) opens **AI Page Builder > MCP Access** and asks. You see a badge on the menu; Approve or Deny. A denial has a 24-hour wait before they can ask again.
4. The approved person presses **Make my connection**. The secret is shown **once**. Save it to a file.

## Connect a client (the person)

Install the bridge once, on the machine that runs the client:

```
cd wp-content/plugins/timberland-ai-page-builder/mcp-bridge
npm ci
```

(Node 18 or newer. The bridge folder is the only part that needs Node.) Then give the client this server definition. For Claude Code, run in a terminal:

```
claude mcp add timberland --env TAIPB_SITE_URL=https://your-site.example --env TAIPB_USER=your-wp-username --env TAIPB_APP_PASSWORD_FILE=$HOME/.config/taipb/secret -- node /full/path/to/mcp-bridge/server.mjs
```

Other clients take the same three environment variables and the command `node /full/path/to/mcp-bridge/server.mjs`. The site address must be `https` (plain `http` works only for local development sites). If the site or the connection is not ready, the bridge prints a short reason and exits instead of starting.

## Using it

Ask the client to look at a page, check markup, or draft a change. A draft is two steps: `prepare_draft` shows a summary and a diff and saves nothing; `apply_draft` saves a **draft** after the person agrees. Open the preview link from the answer (signed in to WordPress) to look at it before anything is published.

## Stopping it

- A person can give up their connection on **MCP Access**. An administrator can remove anyone's access, or switch MCP off for everyone.
- Removing a person from the site, or deleting them, removes their access and credential.
- You can also revoke the application password from the person's WordPress profile; the routes then refuse it.

## Checking it works

The tool `site_info` lists what the connection can do, which checks ran, and which did not (for example, the Figma token is reported only as configured or not, never shown). It does not claim a check it did not run.

## Not covered yet

- A real model-backed client has not yet been tried end to end against a real model; tests use the MCP SDK's own client.
- Multisite behaviour is written but has not been run on a network.
- Real email delivery is not verified (only that WordPress accepted the message).
- Production-site visual comparison is not offered.
