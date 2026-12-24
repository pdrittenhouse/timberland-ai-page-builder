# MCP access (Milestone 5, slice 1: the access foundation)

MCP lets an outside AI tool that a person runs themselves read this site and, in later slices, prepare drafts as that person. This slice adds only the switch, the approval process, the central check and the audit. There are no tools yet; `taipb/v1/mcp/ping` proves a connection end to end.

## Rules

- **Off by default.** An administrator turns it on in AI Page Builder > MCP Access (`manage_options`), or a host sets `TAIPB_MCP` in `wp-config.php` (true or false; when defined it decides alone, over the screen). The choice is kept in its own option, `taipb_mcp_settings`, so saving the main settings cannot erase it, and it survives upgrades. It is separate from the dashboard and editor conversations. Turning it on creates no credential and authorizes nobody.
- **Per person, approved by a human.** A person who can edit pages and has a role the plugin allows (the same rule as the rest of the plugin) can ask. An administrator approves or denies, with an optional reason (200 characters). Approval grants no role and no capability. Two states cannot both win: every change is a compare-and-set on the current status, so a repeated or stale decision is refused. One request per person at a time.
- **Asking again.** After an administrator denies or removes someone's access they wait 24 hours (`McpAccess::COOLDOWN`). A person's own withdrawal or giving up their access has no wait.
- **Each person's own connection.** An approved person makes their own connection: an application password named "AI Page Builder MCP" with a fixed application id, bound to their approval row. Its secret is shown once, in the response that made it, and is never stored, logged or shown again. One connection at a time.
- **The gate** (`McpGate::authorize`) runs on every MCP route and is read fresh each time: the switch, the person's current capability and role, their approval, and that this request authenticated with exactly their bound application password. A cookie session or another application password is not their connection; the credential is only read when it authenticated the current user in this request, and is cleared at the start of every authentication pass. Losing a role, being removed, or switching MCP off stops the next request; nothing is cached.
- **What disabling does and does not do.** The connection is an application password that this plugin restricts to its own routes (see the end of this page). Switching MCP off does not delete it; removing access deletes it unless the administrator unticks "also delete the application password" (ticked by default). Deactivating or uninstalling the plugin through WordPress deletes every connection it issued (audited), because the restriction exists only while the plugin runs. If the plugin is removed outside WordPress (files deleted or renamed by hand or by a host), the connections stay and work as ordinary, unrestricted application passwords for that person: delete the "AI Page Builder MCP" application passwords under Users > Profile.
- **Notifications** (optional). One new-request mail per person per hour, however often they ask. Always plain text. Off until an administrator turns them on and picks recipients (current administrators only). A mail says who asked and links to the login-protected screen; it never carries a credential, content or a sign-in link. "Accepted for sending" is recorded as exactly that; real delivery is not confirmed. A failure is recorded and never changes a request; resending a notification never touches the request. Optionally the requester is told the decision and the reason.
- **Audit.** Every switch change, request, decision, connection, removal and notification outcome is recorded (who, whom, when, a short detail). Never credentials, prompts or page content. Entries are kept 24 months. Email addresses are redacted from details.
- **Per site.** The two tables (`taipb_mcp_access`, `taipb_mcp_audit`) use the current site's prefix. Deleting a user removes their access row on every site of a network, and removing a person from a site removes their approval there (both audited; the multisite paths are written like the conversation store's but have not been run on a network here). Privacy export includes the access record and the audit lines where the person is the subject or the actor; erasure removes the record and reports the audit lines as retained (they name the account by number). Uninstall drops the tables and options. Application passwords people made themselves (any other app id) are never touched; the connections this plugin issued are deleted on deactivation and uninstall.

## Routes

`GET /wp-json/taipb/v1/mcp/status`: the signed-in person's own state (no secrets). Visible while MCP is off, saying so.
`GET /wp-json/taipb/v1/mcp/ping`: through the gate. Returns who the connection acts as.

## Screen

Administrators: switch, notification settings, waiting requests (with a menu badge), people with access (connection name, made, last used), history. Everyone who could ask: their own status, request/withdraw, make or remove their connection, give up access. Non-administrators see no administrator section.

## Tests

`tests/integration/mcp-access.php` (fixture database; Mailpit for the mail checks via `TAIPB_TEST_MAILPIT=<api port>`), and `TAIPB_TEST_MCP_CONST=0|1` for the constant. The browser suite that drives the screens and sends real application-password requests is kept outside this repository with the other browser tests.


As in WordPress itself, ending access (removing a person, removing their connection, giving access up) is always possible, including while MCP is off and for someone who is no longer eligible. The Deny button comes before Approve in each request row so that pressing Enter in the reason box can never approve.

## Read-only tools (Phase 5, slice 2)

Once a person is approved and connected, the routes under `taipb/v1/mcp/*` let an MCP client read the site and make or update drafts. Every route goes through the same gate as `ping`. Nothing calls a model: the client's own model does the thinking.

| Tool (bridge) | Route | Notes |
| --- | --- | --- |
| `site_info` | `GET /mcp/site` | What works, which checks ran, and what did not (`not_run`). |
| `find_pages`, `read_page` | `GET /mcp/pages`, `/mcp/pages/<id>` | Pages the person can edit. A missing page and one they cannot edit look the same (404). Content over 60,000 characters is cut and says so. Each page carries a `fingerprint` that a later write must quote. |
| `list_blocks`, `describe_block`, `block_fields` | `/mcp/blocks*` | Same catalogue and field rules the dashboard and the model use. |
| `list_patterns`, `read_pattern` | `/mcp/patterns*` | Synced, unsynced and registered patterns. |
| `find_media` | `/mcp/media` | Metadata and address only. Images are **not interpreted** (that needs a model); use the client's own model on the address. |
| `inspect_figma_frame` | `POST /mcp/figma/inspect` | The site's own Figma reader (measured text and structure). Counts against the person's rate limit. |
| `validate_markup` | `POST /mcp/validate` | Checks block markup against the site's rules. Saves nothing. |

Anything quoted from the site (page text, patterns, media text, Figma text) is data. Responses say so, and the bridge's instructions repeat it.

### The bridge

`mcp-bridge/` is a small Node program (official MCP SDK 1.32.3 and zod, exact versions; `npm ci` inside the folder, `node_modules` is not committed). It speaks MCP over stdio and forwards each tool call to the routes above as the approved person. Configure it with environment variables only; the secret is never accepted on a command line:

```
TAIPB_SITE_URL=https://example.com
TAIPB_USER=<wordpress username>
TAIPB_APP_PASSWORD_FILE=/path/to/file-holding-the-application-password   # or TAIPB_APP_PASSWORD
```

`https` is required, except for local development hosts (localhost, 127.x, `.local`, `.test`, `.localhost`). The bridge checks the connection at start-up and exits with a plain message if the site refuses it (MCP off, not approved, wrong or replaced credential).

Tests: `tests/integration/mcp-read.php` covers the routes, and `mcp-bridge/test/client.mjs` drives the real bridge over stdio with the SDK's own client against a running disposable site (`SITE_URL`, `SDK_SECRET_FILE`, user `sdk_ed`; the harness that prepares that site is kept outside the repository). Neither uses a model. Not yet tested: a real model-backed client.

## Draft writes (Phase 5, slice 3)

The only write is a **draft page**, through the same reviewed writer the conversations use (a transaction, a request key, a receipt, a re-check under lock). Published pages are never changed, and nothing is published or deleted.

1. `prepare_draft` (`POST /mcp/drafts/prepare`): title and block markup; for an existing draft also `page_id` and the `fingerprint` from `read_page`. The markup is validated by the same rules as the dashboard. Nothing is saved. The answer holds a plain-language `summary`, a structured `diff` (added / changed / removed / kept top-level blocks, built from the validated markup only), a `prepared_id` and a `token`. Invalid markup gets reasons and no token. A fingerprint that no longer matches is refused (409) and the current one is returned.
2. `apply_draft` (`POST /mcp/drafts/apply`): only `prepared_id` and `token`. The server uses what it stored at prepare time, never new input, and checks again that the page is unchanged. The `prepared_id` is the request key, so repeating the call returns the same draft (`replayed: true`) and creates nothing twice. The answer has the draft's edit and preview links (they open for signed-in people with access).

Rules: a person can hold 10 prepared changes for 30 minutes (applying one frees its place); 30 drafts an hour (filter `taipb_mcp_draft_hourly_limit`). Both caps are approximate: several simultaneous calls can pass the check together. A repeat of `apply_draft` after it succeeded is answered from the draft table by `prepared_id` alone (for the same person only); the token is checked on the first apply; prepare and create are audited (ids and a short digest, never page text). Turning MCP on installs the writer's tables but does **not** turn conversations on.

Consent: the token proves the client received the summary; it is not a human click. The bridge describes `apply_draft` as a tool that overwrites, so clients that ask before running such tools will ask the person. What a client does is up to the client. Every draft is only a draft and can be reviewed in WordPress before anything is published.

Tests: `tests/integration/mcp-draft.php` (run with conversations off) and the two-step run in `mcp-bridge/test/client.mjs`.

## The connection is limited to the MCP routes

A connection made by the plugin (application password with this plugin's app id) is limited by `McpGate`:

- Over REST, any route outside `/taipb/v1/mcp/` answers 403 `taipb_mcp_scope` (including `/batch/v1`, which cannot be used to reach other routes).
- It is refused as a login on XML-RPC and on any non-REST web request. (The CLI test harness is exempt, since it has no web request; a real HTTP run covers the refusal.)
- Application passwords made by the person for anything else are not touched.
- On a network, connections can only be made when the plugin is network-activated (an application password works across the whole network, the restriction only where the plugin runs).
- A login that a REST route performs itself with this password (for example a token endpoint) is refused: it is accepted only as a request's own authentication.
- This is the plugin's own check; core has no scoped application passwords. Tests: `tests/integration/mcp-scope.php` and a real-HTTP run kept outside the repository.

## Saved-pattern writes (Phase 6)

Behind the separate switch `taipb_mcp_pattern_writes` (constant `TAIPB_MCP_PATTERN_WRITES` decides alone; MCP must also be on). Routes, all through `McpGate::authorize` and refused with `taipb_mcp_pattern_writes_off` while off:

- `POST /mcp/patterns/prepare` with `kind` = `create|duplicate|edit|restore|available` and the fields of `PatternWriter::prepare*`.
- `POST /mcp/patterns/apply` (`prepared_id`, `token`, `impact_digest` for a synced pattern).
- `POST /mcp/patterns/detach` (`page_id`, `fingerprint`, `pattern_id`): runs `PatternWriter::detach` then the page-draft prepare; the result is applied with `apply_draft`.
- `GET /mcp/patterns/item` additionally returns `status`, `fingerprint` and `revisions` for a pattern the person may edit (and serves such a pattern while it is still a draft).

Tests: `tests/integration/mcp-pattern.php` (service), `tests/integration/mcp-pattern-routes.php` (routes and switch), and the SDK client test.

## Review of MCP writes (Phase 6a)

`McpReview` (table `taipb_mcp_review`, switch `taipb_mcp_review` / `TAIPB_MCP_REVIEW`, expiry `taipb_mcp_review_days` / `TAIPB_MCP_REVIEW_DAYS`, default 30, 1 to 90). With review required, `POST /mcp/drafts/apply` and `POST /mcp/patterns/apply` call `McpReview::submit` instead of writing and answer 202 with the request. Read-only routes: `GET /mcp/reviews` (own requests; accounts with the WordPress "edit others" right, i.e. editors and administrators, also see and may decide others') and `GET /mcp/reviews/{id}`. There is deliberately no route that decides a request. The admin screen calls `McpReview::decide` behind a nonce bound to the request id; approval runs `McpDrafts::apply` / `PatternWriter::apply` as the requester inside `McpGate::whileReviewing` (their approval and a live application password are still required). Tests: `tests/integration/mcp-review.php` (service), `mcp-review-routes.php` (routes, form refusals, screen), `mcp-bridge/test/client-review.mjs` (SDK client, approval out of band) and the browser run.

## Editing published pages (Phase 7, slice 1)

`McpRevisions` (switch `taipb_mcp_revision_writes` / constant `TAIPB_MCP_REVISION_WRITES`, default off; MCP must be on; `McpRevisions::extendedReady()` checks that Timberland Extended's `Revisions\Service` exists and its revision drafts are on). Routes: `POST /mcp/revisions/prepare` (page_id) calls Extended's `Service::create_or_resume` as the signed-in person and marks the revision draft in a per-draft option `taipb_mcp_rev_{id}` (not on the draft, so Extended's evidence and fingerprints are unaffected); `GET /mcp/revisions/{id}` reads it through `Service::get`. Editing the copy reuses `prepare_draft` / `apply_draft`: `DraftProposal::context( $target, true )` lets a revision draft through only from the MCP path after `McpRevisions::mayEdit` (switch on, Extended ready, draft state `draft` or `changes_requested`, the person can edit both posts); the flag is stored in the prepared context and rechecked at apply. The conversation draft writer still refuses revision drafts.

`McpRevisionGovernance` is our side of Extended's governance contract (version 1), on the filter `timberland_extended/governance/service`. `covers()` is true only for a revision draft MCP touched while the switch is on; `policy_version()` is the constant `taipb-mcp-revision-1` (Extended folds it into every approval, so it must not follow a setting); `approval_valid()` is true only inside `McpRevisionGovernance::granting( original, candidate, fingerprint, user, callable )`, which the review step (next slice) opens for one request. Nothing in the client path calls Extended's `approve` or `apply`, and the MCP credential cannot reach Extended's own REST routes.

Tests: `tests/integration/mcp-revision.php` (run with Extended available and absent), plus `mcp-bridge/test/client.mjs` (23 tools).

### Asking for it to go live, and the reviewer's Approve (Phase 7, S2)

`POST /mcp/revisions/{id}/request-publish` (tool `request_publish_revision`) calls `McpRevisions::requestPublish()`: it refuses when nothing differs from the live page (`taipb_mcp_no_changes`) or the live page changed since the copy was opened (`taipb_mcp_live_changed`), requires that MCP wrote to the copy (`taipb_mcp_not_touched`), submits the copy to Extended as the requester (`Service::submit`; a copy left `in_review` by OUR expired request is first sent back with `request_changes`; one a person submitted or approved in Extended is refused), then takes the diff, the checks and the fingerprint from ONE `compare` read after the submit and files a row in the review table with `kind = 'revision'`, `op = 'publish'`, `target_id` = the live page, and, for this kind only, `impact_digest` = the revision draft's id (so an open or closed request is found by draft id), the fingerprint in the serialized `record` and Extended's `submitted` ledger id in `detail`. **Review is mandatory for this kind** whatever `McpReview::required()` says: `McpReview::fileRevision()` does not consult it. A second ask returns the same request.

Deciding (`McpReview::decide`, called only from the signed-in MCP Access screen; no MCP route reaches it) for this kind: `canDecide` needs `edit_post` on the live page and the page type's `publish_posts` (own request or not; another person's also needs `edit_others_posts`). Approve claims the row (`approving`), then `McpRevisions::publish()` runs **as the reviewer**: it re-reads the row, checks the switch and Extended, the page still published and the reviewer's rights, compares Extended's current fingerprint with the requested one (`taipb_mcp_revision_changed`, and the copy is sent back), calls `Service::approve( id, note, fingerprint )`, then `Service::apply( id )` inside `McpRevisionGovernance::granting( original, candidate, fingerprint, reviewer, ... )`, so our governance service answers "approved" for exactly that reviewer, draft and fingerprint. Extended's own gates still run (separate-reviewer rule, live page unchanged, locks, evidence, recovery). Any failure before the apply sends the copy back with `request_changes` and the row ends `failed` with Extended's code in `result`; an interrupted apply is left for Extended's Recover. Decline and withdraw also send the copy back; expiry cannot (nobody is signed in), and our expired request does not lock the copy: `McpRevisions::ownInReview` is true only when no request is open, the latest request of ours expired, and Extended's latest `submitted` ledger entry is the very one stored on that request (`result.submitted_ledger_id`), so a later submission by a person is never editable or sent back over MCP. A copy stuck `approved` after a crash, or left `in_review` by an approval that died and was closed after 10 minutes, is left for a person to send back in Extended (an unexpected exception during an approval sends back a copy that is still `in_review`). Other people's signed preview links are never sent to the client (only the requester's own copy's link, from `read_revision`, which works only in that person's own signed-in browser).

Tests: `tests/integration/mcp-revision-publish.php` (Extended available and absent; also Extended present with its revision drafts off, and our switch off). Beyond the repo's scripts (kept outside it, as throwaway harnesses): a race harness runs separate PHP processes at once on one request (two reviewers approving, the requester withdrawing in half the rounds): exactly one outcome wins every round, an approval changes the live page once and records one apply in Extended's ledger, and a withdrawal leaves the live page unchanged; and a real client (Claude Code, Haiku) opened a revision draft, edited it, asked for it to go live and could not approve, a person approved on the screen, and the client then read the outcome, treating the live page text and the reviewer's note as data (about $0.006 in all). Extended's own locking for a live page edited at the very moment of an apply is covered by Extended's live suites, which were not run against this site.


### What visitors are served: the live check (Phase 8, S3)

`check_live_status` (`GET /mcp/pages/{id}/live`) and the "Check what visitors see" button on an approved publish (MCP Access screen) run `McpLive::check`: read only; it edits no content and clears no cache (it is an ordinary anonymous page view, so a site may still start WP-Cron, fill its own page cache or count a view; on a server with one worker the request can wait for its 5 second timeout). For a PUBLISHED page or post the person can edit, it makes ONE `wp_safe_remote_get` to the page's own public address, as an anonymous visitor, with redirects off, a 5 second timeout and the body capped. The address must have this site's own scheme, host and port and no username (otherwise nothing is requested); WordPress's safe-URL check then lets only that address through, a draft or password protected page is not requested at all, and one check per person per 10 seconds. It reports status, a fixed list of response headers (`X-Timberland-Cache`, `Cache-Control`, `Age`, `Via`, `X-Cache`, `CF-Cache-Status` and similar, cut short and as text), whether the page title is in the response, the saved status and modified time, and the last framework build flush. Verdicts: `likely_current` only when this site's `X-Timberland-Cache` says MISS, no `Age` above 2 seconds (an `Age` that cannot be read counts as a cache), and no cache signal (Cloudflare other than MISS/BYPASS/DYNAMIC/EXPIRED, X-Cache, LiteSpeed, X-Cache-Status, X-Proxy-Cache, a two-id X-Varnish) saying a stored copy was served (a cache that replays this site's headers unchanged still cannot be seen, which is why it is `likely` and never `fresh`); `possibly_stale` when an `Age` is older than the time since the last save; `unknown` otherwise (a HIT, no header, or a cache in front); `not_live`, `redirected` (not followed), `error_status`, `unreachable`. It never reports fresh from missing evidence and states that it cannot see a CDN, host or browser copy. The framework sends no build or content version header, so a visitor's copy cannot be proven newest. Tests: `tests/integration/mcp-live.php` (the stub `tests/integration/stub/live-stub.php` on a loopback port for real requests, `TAIPB_STUB_PORT`; `TAIPB_EXPECT_STUB=1` makes a missing stub fail, `pre_http_request` for each verdict).

### Publishing a draft by request (Phase 8, S2)

`request_publish_draft` (`POST /mcp/drafts/{id}/request-publish`, needs `edit_pages`) asks for a DRAFT page that MCP wrote (`prepare_draft` then `apply_draft`; `McpPublish::mark`) to be published. It files a review request of kind `publish`, which is mandatory whatever the general review switch says, and publishes nothing. It works with or without Timberland Extended. Refused up front (and again at approval): a page that is already live, anything not a draft or pending, a draft with a future date (`taipb_mcp_scheduled`: no scheduling over MCP), an address that is already taken (`taipb_mcp_slug_taken`: WordPress would otherwise quietly publish it as `name-2`; the reviewer sees the final address), a draft MCP never wrote to (checked when asking; at approval the fingerprint is what binds the request), and a revision draft (use `request_publish_revision`). The reviewer is shown the final address and the content, and the request holds a fingerprint of the draft plus that address. A person who could publish that page themselves approves on the MCP Access screen; Approve re-checks the rights of the signed-in person (`wp_update_post` checks none), the fingerprint, the date, the address and the editing lock, then publishes as that person. If the client edits the draft after asking, the older request fails with `taipb_mcp_publish_changed` and asking again replaces it. No MCP route approves. Tests: `tests/integration/mcp-publish.php`.

### Posts (Phase 8, S1)

Timberland Extended covers `page` and `post`; `McpRevisions::types()` is Extended's `Candidates::post_types()` limited to those two (pages only without Extended), and every page-only check in the revision path now asks `supportsType()`. New drafts (`prepare_draft` with no `page_id`) are still pages only. What changed for posts: `find_pages` takes `type` (`post` is refused with `taipb_mcp_type_off` unless the revision switch is on and Extended covers posts); `read_page` also reads a post's revision draft (not the live post); `DraftProposal::context` and `DraftService` judge a revision draft by its own type's edit capability (`McpRevisions::editCap`, `edit_posts` for posts) instead of `edit_pages`; `McpReview::canDecide` for a revision uses the target's type (publish right of that type, `edit_others_posts` for someone else's), so an author can approve their own post and nobody can approve another author's without edit-others. Who may use the MCP surface at all (`McpRevisions::mayUseSurface`, used by eligibility, the screen and the review check): pages as before (`edit_pages`), plus, only while posts are open (switch on, Extended covers posts), people who can edit published posts. The existing administrator choice of allowed roles still applies, so authors have no access until an administrator allows their role. The wider surface is for post revisions only: patterns, media, blocks, Figma, validation, new-page drafts and the review of anything but a revision still need `edit_pages` (a route-level check, `taipb_mcp_pages_only`). Posts count as open only while Extended's revision drafts are usable, not merely switched on here. Revision drafts that people make by hand stay under Extended's own review (the governance service does not cover them). Tests: `tests/integration/mcp-revision-posts.php`.

### The recorded policy state (Phase 7, S1b)

Timberland Extended no longer guesses from "is the AI page builder active?". `McpRevisions::syncDeclaration()` keeps the durable option `timberland_governance_declaration` (`contract` 1, `enabled`, `by` = `timberland-ai-page-builder`, `policy`, `at`) equal to `McpRevisions::enabled()`: written when the switch or MCP itself changes, on `init` for a constant-controlled switch, only when the value changes, never over another plugin's record, deleted (ours only) on uninstall. Extended reads it without this plugin loading. Consequences, all tested in `tests/integration/mcp-revision-declaration.php` (needs Extended): switch off means nothing is declared and Extended's own review applies even with no service answering; switch on with this plugin active means our service answers (`covers()` only for MCP-touched drafts); switch on with this plugin deactivated or broken means Extended refuses every apply until an administrator uses its recorded, time-limited break-glass override (a covered change with no approval is never lifted).

