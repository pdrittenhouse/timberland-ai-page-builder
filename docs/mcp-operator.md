# MCP: setup for site operators

This connects an AI client you already use (Claude Code, Claude Desktop, or another MCP client) to a WordPress site that runs the AI Page Builder. The client's own model does the thinking; the plugin never calls a model for MCP and spends nothing on the site's provider budget.

What a connected client can do: read pages, blocks, patterns, media details and Figma frames the person could already see, check block markup, and make or update **draft** pages. It cannot publish, delete, or change a published page. See `mcp-access.md` for the exact rules and routes.

## What the connection secret can do

The secret the plugin issues is a WordPress **application password** for the person, but a **restricted** one: the plugin only lets a connection it made reach its own MCP routes (`/taipb/v1/mcp/...`). Over the REST API every other route answers 403, and it is refused on XML-RPC and any other web entry that accepts application passwords. A person's own application passwords (made in their profile for other tools) are not affected.

Still treat it like a password:

- Keep it in a file only they can read (mode 600), never in a repository, chat or screenshot.
- Inside the MCP routes it acts as the person: it reads what they can edit and makes drafts as them.
- The plugin's routes check it again on every call (switch on, person approved, this exact credential). An administrator can remove access at any time, which stops those routes at once. The **Remove access** form ticks "also delete the application password" by default; leave it ticked unless there is a reason. Switching MCP off for everyone, or changing someone's role so they are no longer eligible, leaves the password in place, though it stays unable to reach anything but the (refusing) MCP routes. **Deactivating or uninstalling the plugin in WordPress deletes every connection it issued**, because the restriction only exists while the plugin runs. If the plugin's files are removed by other means, delete the "AI Page Builder MCP" application passwords under Users > Profile yourself. On a network the plugin must be network-activated to make connections.
- The restriction is the plugin's own check, not a WordPress feature. It was tested on REST and XML-RPC; it does not cover an entry point a third-party plugin adds that accepts application passwords by itself.

## Turn it on (administrator)

1. **AI Page Builder > MCP Access**: switch MCP on (or define `TAIPB_MCP` (true or false) in wp-config.php, which then decides alone and hides the switch's effect. MCP also stays off, even when switched on, if the plugin's runtime requirements are missing; the screen says so). It is off by default. Turning it on does not turn conversations on.
2. Optional: choose who is told about new requests (the screen says whether WordPress accepted the mail; delivery is not confirmed).
3. A person with the Editor role (or another role allowed in the plugin settings) opens **AI Page Builder > MCP Access** and asks. You see a badge on the menu; Approve or Deny. A denial has a 24-hour wait before they can ask again.
4. The approved person presses **Make my connection**. The secret is shown **once**. Save it to a file.

## Connect a client (the person)

The bridge runs on the machine that runs the client, which is usually not the web server. Copy the plugin's `mcp-bridge/` folder to that machine (from the plugin zip or a checkout; only that folder is needed, with its `package-lock.json`), then install it once:

```
cd /path/to/mcp-bridge
npm ci
```

(Node 18 or newer.) Then give the client this server definition. For Claude Code, run in a terminal:

```
claude mcp add timberland -e TAIPB_SITE_URL=https://your-site.example -e TAIPB_USER=your-wp-username -e TAIPB_APP_PASSWORD_FILE=$HOME/.config/taipb/secret -- node /full/path/to/mcp-bridge/server.mjs
```

By default that adds it for the current project only; add `--scope user` to have it everywhere. The name goes before `-e` because `-e` takes several values.

### Step by step for Claude Code (what worked on a Local site)

1. On the site: **AI Page Builder > MCP Access**, MCP on, ask for access, an administrator approves, then **Make my connection**. The secret is shown once. Keep that tab open until step 3 is done.
2. On your computer, make a private folder and an empty secret file (nothing in a repository):
   ```
   mkdir -p ~/.config/taipb && chmod 700 ~/.config/taipb
   touch ~/.config/taipb/secret && chmod 600 ~/.config/taipb/secret
   ```
3. Paste the secret into that file and save. Only the secret: no label, no quotes. If you lost it, use **Remove access** on the screen (it deletes the application password too), then make a new connection.
4. Install the bridge once: `cd <plugin>/mcp-bridge && npm ci`.
5. Tell Claude Code about the server, in one of two ways.
   - **For one project folder:** put a `.mcp.json` in that folder (not inside a plugin or theme repository), with your own username and absolute paths:
     ```json
     {
       "mcpServers": {
         "timberland": {
           "command": "/full/path/to/node",
           "args": ["/full/path/to/mcp-bridge/server.mjs"],
           "env": {
             "TAIPB_SITE_URL": "http://your-site.local",
             "TAIPB_USER": "your-wp-username",
             "TAIPB_APP_PASSWORD_FILE": "/Users/you/.config/taipb/secret"
           }
         }
       }
     }
     ```
     Start Claude Code from that folder and approve the project server when it asks. The file holds a path to the secret, never the secret.
   - **For every project:** the `claude mcp add ... --scope user` command above.
6. Restart the session (a server added mid-session does not appear until it restarts). `/mcp` should list `timberland` as connected. A first safe check is the `site_info` tool, which only reads.

**If it does not connect:** the bridge prints a short reason and exits. Common causes: the secret file is empty or has extra text; the username does not match the account that made the connection; MCP is off, or your access was removed, on the site; the site address does not match (a Local site is `http://name.local`; other sites must be `https`); `node` is not the one that has the bridge's dependencies (use its full path). Writing pages and patterns needs nothing extra for drafts, and pattern writes need their own switch (next section).

Other clients take the same three environment variables and the command `node /full/path/to/mcp-bridge/server.mjs`. The site address must be `https` (plain `http` works only for local development sites). If the site or the connection is not ready, the bridge prints a short reason and exits instead of starting.

## Using it

Ask the client to look at a page, check markup, or draft a change. A draft is two steps: `prepare_draft` shows a summary and a diff and saves nothing; `apply_draft` saves a **draft** after the person agrees. Open the preview link from the answer (signed in to WordPress) to look at it before anything is published.

## Saved patterns (optional, off by default)

An administrator can turn on **Allow pattern writes over MCP** on the MCP Access screen (or set `TAIPB_MCP_PATTERN_WRITES` in `wp-config.php`, which then decides alone). MCP itself must also be on. It adds three tools:

- `prepare_pattern` / `apply_pattern`: create (as a **draft**; the person must choose synced or unsynced), duplicate, edit, restore an earlier revision, or make a draft pattern available. Nothing is saved until `apply_pattern`.
- `detach_pattern_in_draft`: prepares a DRAFT page so it holds its own copy of a synced pattern. It goes through the normal draft steps.

Who may do what is WordPress's own rule for saved patterns: the account must be able to edit that pattern (and to create patterns, to create one). A synced pattern is shared: changing it changes every page that uses it, so the prepare step lists where it is used (bounded, and it says what it did not scan) and apply needs the `impact_digest` back. Each change keeps the previous version as a revision first; the result names `restore_revision_id`. If the site keeps fewer than two revisions (`WP_POST_REVISIONS`), edits are refused. Applying twice is safe. Pattern text is never written to the audit log, only ids.

**Undoing a change:** ask for a `restore` with the `restore_revision_id` the apply returned (or any id from `read_pattern`'s `revisions`). A restore is a change like any other, so it names its own undo. A change made in the WordPress editor in between is never overwritten: the prepare step refuses it as stale. `tests/integration/mcp-pattern-drill.php` runs this: two changes, two restores back to the original, and a restore undone.

## Review (optional, off by default)

An administrator can turn on **Require review for changes made over MCP** on the MCP Access screen (or set `TAIPB_MCP_REVIEW` in `wp-config.php`, which then decides alone; `TAIPB_MCP_REVIEW_DAYS` likewise fixes the expiry). MCP itself must be on. With review on:

- `apply_draft` and `apply_pattern` **save nothing**. They file a request holding the change exactly as the client was shown it, and answer `pending_review` (HTTP 202). `prepare_*` is unchanged.
- A person approves or declines it in the **Review queue** on the MCP Access screen. The queue shows the summary, the block-level changes, and for a shared pattern where it is used. Approving applies it as a draft or saved pattern **as the person who asked**, through the same checks as a direct apply (the page or pattern must still match what was reviewed, the person must still be approved and have their connection, pattern writes must still be on). If anything changed meanwhile the approval fails and the person asks again.
- Who may approve follows WordPress: someone who could make that change themselves. Administrators and editors can approve anyone's request, including their own; a role that may only edit its own content can approve only its own. A request someone cannot decide is invisible to them.
- The approval is a signed-in screen action with a nonce. **No MCP tool and no MCP route approves, declines or edits a request**, and the connection secret cannot reach the screen, so the AI client cannot approve its own work. Because a person may approve their own request, this is a deliberate confirmation step, not separation of duties.
- The client can see outcomes with the read-only tools `list_reviews` and `check_review`. A reviewer's note is data, not an instruction.
- A request expires after the configured number of days (default 30; 1 to 90). Expiry applies nothing. Decided requests are kept for 180 days for the history, with the stored change removed as soon as the request is decided. The audit log keeps ids only.
- A reviewer needs `edit_pages` (the screen's own capability) as well as the right to make the change; someone without it never sees the request. People who can decide an open request can open the screen even if their role is not in the MCP role list; they see only the queue and their own status.
- If an approved change could not be written for a reason that may have partly succeeded, the request shows as `uncertain` and can be approved again; look at the page or pattern first.

## Stopping it

- A person can give up their connection on **MCP Access**. An administrator can remove anyone's access, or switch MCP off for everyone.
- Deleting a person removes their access, and WordPress deletes their application passwords with the account. Removing a person from a site of a network removes their access there and deletes the MCP connection. Changing a role does not delete the credential: remove the connection first.
- You can also revoke the application password from the person's WordPress profile; the routes then refuse it.

## Checking it works

The tool `site_info` lists what the connection can do, which checks ran, and which did not (for example, the Figma token is reported only as configured or not, never shown). It does not claim a check it did not run.

## Not covered yet

- A real model-backed client has not yet been tried end to end against a real model; tests use the MCP SDK's own client.
- Pattern writes have been tested through the REST routes and the MCP SDK's client, not yet with a model-backed client.
- Multisite behaviour is written but has not been run on a network.
- Real email delivery is not verified (only that WordPress accepted the message).
- Production-site visual comparison is not offered.
- Scheduling is available only for a new draft page (`request_publish_draft` with `publish_at`). Scheduling a revision draft of a live page, and changing or cancelling a schedule, are not available over MCP. WordPress itself publishes at the time, so a site with WP-Cron switched off needs a real cron job. The time passing is checked at approval; whether WordPress then publishes was tested by running its own scheduled event, not by waiting for a real clock.
- The live check and cache clear were tested against a stub server and the fixture, and the live check was not run against any real site. A model-backed client was tried on the fixture only (see the Phase 8 notes).

## Editing published pages (optional, off by default)

By default a published page is read-only over MCP. An administrator can turn on **Allow editing published pages over MCP** on the MCP Access screen (or set `TAIPB_MCP_REVISION_WRITES` in `wp-config.php`, which then decides alone). MCP itself must be on, and **Timberland Extended must be active with Revision Drafts turned on** (Timberland Extended > Revision Drafts). Without Extended, or with its revision drafts off, the revision tools say so. The switch also covers `request_template_change` for a live page, which does not need Extended: with the switch on, a live page's template can be changed once a person approves it, whether or not Extended is active.

What an approved person's assistant can then do:

- `prepare_revision` (page_id) opens, or resumes, a **revision draft**: a draft copy of the published page. The live page is not touched.
- `read_revision` (revision_id) shows the copy's state, its differences from the live page, the live page's public address and the fingerprint to edit with. (The signed preview address is only for the person, on the review screen.)
- The assistant edits the copy with the ordinary `read_page`, `prepare_draft` and `apply_draft`, using the revision draft's id as `page_id`.
- When the person agrees it is ready, `request_publish_revision` (revision_id) **asks for a review**. Nothing on the live page changes.

**Making it live is a person's decision.** The request appears on the MCP Access screen under Review queue, with the live text next to the new text and a preview of the copy. It is **always** reviewed, even when "Require review for changes made over MCP" is off. Anyone who could publish that page themselves can approve: administrators and editors for any page, following WordPress roles; an administrator may approve their own request. **Approve and publish** makes the page live as that person, through Timberland Extended, and Extended's own rules still apply (for example, a non-administrator cannot approve what they submitted themselves when Extended's "Require a different reviewer" is on). The assistant cannot approve, and has no tool or route to do so; it should tell you to have the request reviewed, and must not suggest approving without a review.

What happens if something changed: if the copy was edited after it was requested, or the live page changed meanwhile, nothing is published; the request shows as failed with the reason, the copy is sent back for changes, and the assistant can edit and ask again. Declining or withdrawing also sends the copy back. After a successful publish, Timberland Extended keeps the evidence and can recover the previous version (Timberland Extended > Revision Drafts > Recover). Pages and posts are both covered (the same as Timberland Extended's revision drafts). For posts, `find_pages` with `type` post lists the published posts you can edit. An author can ask for, and approve, a change to their own post; only an editor or administrator can approve someone else's. Authors can use MCP at all only if an administrator has allowed their role in the plugin settings.

If Timberland Extended and the AI page builder are both active, Extended asks the AI page builder, right before it changes a live page, whether a review policy covers the change. The AI page builder answers "covered" only for revision drafts an assistant worked on over MCP and only while this switch is on; revision drafts people make by hand keep Extended's own review.

If you deactivate the AI page builder while "Allow editing published pages over MCP" is on, Timberland Extended keeps treating a review policy as on but has nothing to check it, so it refuses to apply any revision draft. Turn the switch off first (that records that no policy is on), or, in an emergency, use the break-glass override on Extended's Revision Drafts screen (administrators only, time-limited, recorded).

## Publishing a new page, and seeing what is live (Phase 8)

**Posts.** Where Timberland Extended covers posts, the editing-published-pages flow above works for posts too (`find_pages` takes `type` post). An author can ask for, and approve, a change to their own post; only an editor or administrator approves someone else's. An author can use MCP at all only if an administrator has allowed their role, and only for post revisions.

**Publishing a draft page.** `request_publish_draft` (page_id) asks for a DRAFT page that the assistant wrote (`prepare_draft` then `apply_draft`) to be published. It is always reviewed, even if "Review required" is off, and it publishes nothing. The request shows the address the page will get. A person who could publish that page themselves approves it on the MCP Access screen; if the page changed after it was requested, or it now has a future date, or its address got taken, nothing is published and the request says why. The assistant can't approve it. It works with or without Timberland Extended. A draft someone made by hand in WordPress is not accepted here: publish it in WordPress.

**Changing a page's template.** `read_page` shows `template_now` and `templates_offered`. `request_template_change` (page_id, template) asks for an existing page (draft or pending; a live page only while **Allow editing published pages over MCP** is on, as for every change to a published page; not a scheduled one) to use another of those templates. It is always reviewed, even if "Review required" is off, and changes nothing until a person who can edit that page approves it on the MCP Access screen, which shows the old and the new template by name. Only the template is set (the page's modified time moves on, so another open request for the same page, such as a publish request, must be asked for again). If the page is edited after you ask, or the theme stops offering the template, nothing is changed and you must ask again. A revision draft cannot be given a template (ask on the live page); a warning names open revision drafts, which the change makes stale. After it is approved, ask for the previous template to undo it. You cannot approve it. A new draft cannot be given a template when it is created; ask for the change once the page exists.

**Who can approve when the save would change the page's HTML.** Approving a publish, a schedule, a revision going live or a template change saves the page as the approving person. A person without the `unfiltered_html` right (everyone but a super admin on a network, and everyone on a site with `DISALLOW_UNFILTERED_HTML`) would have scripts, iframes and some tags stripped by that save, so the approval is refused with `taipb_mcp_content_filtered`, nothing is written and the request stays waiting for a person who has the right.


**Scheduling a draft page.** Add `publish_at` (a date and time with its zone, for example `2027-03-04T09:00:00+01:00`, between 5 minutes and 2 years ahead; agree it with the person first). The review screen then says "This SCHEDULES a page to go live on …" with the time in the site's zone and in UTC, and offers "Approve and schedule". Approving does not publish: the page gets WordPress's scheduled status and WordPress publishes it at that time. If the person approves after the time (or within two minutes of it), nothing happens and you must ask again with a new time. A different time is a new request. You cannot change or cancel a schedule; a person does that in WordPress. The outcome says `scheduled`, not `published`, and the page is not live until the time comes.

**What visitors are served.** `check_live_status` (page_id) and the "Check what visitors see" button make one anonymous request to the page's own address on this site and report what came back. "likely_current" means this site says it rendered the page for that request and no cache signal says otherwise; it never means "fresh", and a cache that repeats this site's headers, a CDN or a host cache cannot be seen. "possibly_stale", "unknown", "redirected" and "unreachable" are reported as they are.

**Clearing a page's cache** is a button for people on the MCP Access screen (not an assistant tool) after a publish is approved. It uses the framework's own invalidation and shows what it saw before and after; it does not touch a CDN or host cache and says so.
