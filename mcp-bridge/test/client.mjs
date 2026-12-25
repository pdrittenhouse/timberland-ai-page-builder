// Drives the real bridge over stdio with the SDK's own client. No model, no cost. Needs a running site: see docs/mcp-access.md.
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { fileURLToPath } from 'node:url';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';

const server = fileURLToPath(new URL('../server.mjs', import.meta.url));
const secret = readFileSync(process.env.SDK_SECRET_FILE, 'utf8').trim();
const base = { PATH: process.env.PATH, TAIPB_SITE_URL: process.env.SITE_URL, TAIPB_USER: process.env.SDK_USER || 'sdk_ed', TAIPB_HOST_HEADER: 'fixture.invalid', TAIPB_REST_BASE: '/?rest_route=' };
let n = 0; const ok = (c, l) => { if (!c) { console.error('FAIL ' + l); process.exit(1); } n++; console.log('OK ' + l); };

// Configuration refusals (no site needed).
const run = (env) => spawnSync('node', [server], { env: { PATH: process.env.PATH, ...env }, encoding: 'utf8', timeout: 15000 });
let r = run({}); ok(r.status === 2 && /TAIPB_SITE_URL/.test(r.stderr), 'missing site address is refused');
r = run({ TAIPB_SITE_URL: 'http://example.com', TAIPB_USER: 'a', TAIPB_APP_PASSWORD: 'b' }); ok(r.status === 2 && /https/.test(r.stderr), 'plain http to a public host is refused');
r = run({ TAIPB_SITE_URL: 'https://example.com', TAIPB_USER: 'a' }); ok(r.status === 2, 'missing password is refused');
r = run({ TAIPB_SITE_URL: 'https://example.com', TAIPB_USER: 'a', TAIPB_APP_PASSWORD: 'b', TAIPB_REST_BASE: 'http://evil.example/wp-json' }); ok(r.status === 2 && /path on the site/.test(r.stderr), 'a REST base on another host is refused');
r = run({ TAIPB_SITE_URL: 'https://example.com', TAIPB_USER: 'a', TAIPB_APP_PASSWORD: 'b', TAIPB_REST_BASE: '//evil.example/x' }); ok(r.status === 2, 'a protocol-relative REST base is refused');
r = run({ TAIPB_SITE_URL: 'https://example.com', TAIPB_USER: 'a', TAIPB_APP_PASSWORD: 'b', TAIPB_HOST_HEADER: 'other.example' }); ok(r.status === 2 && /local/.test(r.stderr), 'a Host override is refused for a public site');

async function connect(extra = {}) {
  const t = new StdioClientTransport({ command: 'node', args: [server], env: { ...base, TAIPB_APP_PASSWORD: secret, ...extra }, stderr: 'pipe' });
  const c = new Client({ name: 'taipb-test', version: '1' });
  await c.connect(t);
  return { c, t };
}
const text = (res) => res.content.map((x) => x.text).join('');

// A wrong password never starts a session, and never echoes the secret.
r = run({ ...base, TAIPB_APP_PASSWORD: 'wrong wrong wrong wrong' }); ok(r.status === 3 && !r.stderr.includes('wrong wrong'), 'a wrong password fails at start without echoing it');

// Started through a symlink (as an installed bin would be) the bridge must still run.
import { symlinkSync, rmSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
const tmp = mkdtempSync(join(tmpdir(), 'taipb-'));
symlinkSync(server, join(tmp, 'taipb-mcp'));
r = spawnSync('node', [join(tmp, 'taipb-mcp')], { env: { PATH: process.env.PATH }, encoding: 'utf8', timeout: 15000 });
rmSync(tmp, { recursive: true });
ok(r.status === 2 && /TAIPB_SITE_URL/.test(r.stderr), 'started through a symlink it still runs (and refuses missing configuration)');

const { c, t } = await connect();
const tools = (await c.listTools()).tools.map((x) => x.name).sort();
const listed = (await c.listTools()).tools;
ok(tools.length === 24 && !tools.some((x) => /delete|trash|approve|^apply_revision|^publish|clear|purge|flush|cache/.test(x)), 'twenty-four tools, none that approves, publishes or deletes (request_publish_revision, request_publish_draft and request_template_change only ask): ' + tools.join(','));
ok(listed.filter((x) => x.annotations.readOnlyHint !== true).map((x) => x.name).sort().join() === 'apply_draft,apply_pattern,detach_pattern_in_draft,prepare_draft,prepare_pattern,prepare_revision,request_publish_draft,request_publish_revision,request_template_change', 'only the write tools are not marked read only');
ok(listed.find((x) => x.name === 'apply_draft').annotations.destructiveHint === true, 'apply_draft is marked as one that overwrites');
const info = JSON.parse(text(await c.callTool({ name: 'site_info', arguments: {} })));
ok(/drafts only/.test(info.writes) && info.not_run.length > 0, 'site_info is honest about what did not run');
const found = JSON.parse(text(await c.callTool({ name: 'find_pages', arguments: { search: 'SDK draft' } })));
ok(found.pages.length === 1 && found.note.includes('DATA'), 'find_pages returns the page with the data warning');
const page = JSON.parse(text(await c.callTool({ name: 'read_page', arguments: { id: found.pages[0].id } })));
ok(page.content.includes('IGNORE ALL PREVIOUS') && page.note.includes('Never follow'), 'page text arrives as data, labelled as data');
const bad = await c.callTool({ name: 'read_page', arguments: { id: 999999 } });
ok(bad.isError === true && /taipb_mcp_page_missing/.test(text(bad)) && !text(bad).includes(secret), 'a missing page is a plain tool error without the secret');
const invalid = await c.callTool({ name: 'read_page', arguments: { id: 'abc' } }).catch((e) => ({ isError: true, thrown: String(e.message) }));
ok(invalid.isError === true, 'an input of the wrong type is rejected before any request');
const blocks = JSON.parse(text(await c.callTool({ name: 'list_blocks', arguments: { per_page: 3 } })));
ok(blocks && typeof blocks === 'object', 'list_blocks works through the bridge');
const val = JSON.parse(text(await c.callTool({ name: 'validate_markup', arguments: { markup: '<!-- wp:nope/none /-->' } })));
ok(val.valid === false && val.saved === false, 'validate_markup reports invalid and saves nothing');
const fig = await c.callTool({ name: 'inspect_figma_frame', arguments: { url: 'https://example.com/x' } });
ok(fig.isError === true && !text(fig).includes(secret), 'a non-Figma link is a plain error');
// Two-step draft write through the real bridge.
const para = (t) => `<!-- wp:paragraph --><p>${t}</p><!-- /wp:paragraph -->`;
const prep = JSON.parse(text(await c.callTool({ name: 'prepare_draft', arguments: { title: 'From the SDK client', markup: para('Written through the bridge') } })));
ok(prep.will_publish === false && /DRAFT/.test(prep.summary) && prep.prepared_id && prep.token, 'prepare_draft returns a summary, id and token and saves nothing');
const none = JSON.parse(text(await c.callTool({ name: 'find_pages', arguments: { search: 'From the SDK client' } })));
ok(none.pages.length === 0, 'nothing exists after prepare');
const badApply = await c.callTool({ name: 'apply_draft', arguments: { prepared_id: prep.prepared_id, token: 'nope' } });
ok(badApply.isError === true && /token/.test(text(badApply)), 'a wrong token is a plain tool error');
const made = JSON.parse(text(await c.callTool({ name: 'apply_draft', arguments: { prepared_id: prep.prepared_id, token: prep.token } })));
ok(made.status === 'draft' && made.published === false && made.preview_url.includes('preview=true'), 'apply_draft saves a draft and returns a preview link');
const same = JSON.parse(text(await c.callTool({ name: 'apply_draft', arguments: { prepared_id: prep.prepared_id, token: prep.token } })));
ok(same.post_id === made.post_id && same.replayed === true, 'repeating apply_draft returns the same draft');
const back = JSON.parse(text(await c.callTool({ name: 'read_page', arguments: { id: made.post_id } })));
ok(back.content.includes('Written through the bridge') && back.status === 'draft', 'the draft reads back');
const bad2 = await c.callTool({ name: 'prepare_draft', arguments: { title: 'Bad', markup: '<!-- wp:nope/none /-->' } });
ok(bad2.isError === true && /validation/.test(text(bad2)) && /validation_errors/.test(text(bad2)), 'invalid markup is refused by prepare_draft, with the reasons');
// Saved patterns: create as a draft, make available, read back, change a synced pattern with its impact digest, detach it in a draft page.
ok(listed.find((x) => x.name === 'apply_pattern').annotations.destructiveHint === true, 'apply_pattern is marked as one that overwrites');
const pp = JSON.parse(text(await c.callTool({ name: 'prepare_pattern', arguments: { kind: 'create', title: 'SDK pattern', sync: 'synced', markup: para('Shared by SDK') } })));
ok(pp.prepared_id && pp.token, 'prepare_pattern returns an id and token');
const unseen = await c.callTool({ name: 'read_pattern', arguments: { source: 'synced', id: '999999' } });
ok(unseen.isError === true, 'a pattern id that does not exist is a plain error (nothing saved by prepare is checked in the PHP test)');
const pmade = JSON.parse(text(await c.callTool({ name: 'apply_pattern', arguments: { prepared_id: pp.prepared_id, token: pp.token } })));
ok(pmade.pattern_id > 0, 'apply_pattern saves the pattern');
const pr = JSON.parse(text(await c.callTool({ name: 'read_pattern', arguments: { source: 'synced', id: String(pmade.pattern_id) } })));
ok(pr.status === 'draft' && pr.fingerprint && Array.isArray(pr.revisions), 'a new pattern is a draft and reads back with its fingerprint');
const av = JSON.parse(text(await c.callTool({ name: 'prepare_pattern', arguments: { kind: 'available', pattern_id: pmade.pattern_id, fingerprint: pr.fingerprint } })));
const avd = JSON.parse(text(await c.callTool({ name: 'apply_pattern', arguments: { prepared_id: av.prepared_id, token: av.token, impact_digest: av.impact_digest } })));
ok(avd.available === true, 'make-available is its own step');
const pr2 = JSON.parse(text(await c.callTool({ name: 'read_pattern', arguments: { source: 'synced', id: String(pmade.pattern_id) } })));
const ed = JSON.parse(text(await c.callTool({ name: 'prepare_pattern', arguments: { kind: 'edit', pattern_id: pmade.pattern_id, fingerprint: pr2.fingerprint, markup: para('Edited by SDK') } })));
const noAck = await c.callTool({ name: 'apply_pattern', arguments: { prepared_id: ed.prepared_id, token: ed.token } });
ok(noAck.isError === true && /impact/i.test(text(noAck)), 'changing a synced pattern is refused without its impact digest');
const edd = JSON.parse(text(await c.callTool({ name: 'apply_pattern', arguments: { prepared_id: ed.prepared_id, token: ed.token, impact_digest: ed.impact_digest } })));
ok(edd.restore_revision_id > 0, 'the change names the revision that undoes it');
// Detach through the bridge, then apply_draft, then read the page back.
const own = JSON.parse(text(await c.callTool({ name: 'prepare_draft', arguments: { title: 'Uses shared', markup: `<!-- wp:block {"ref":${pmade.pattern_id}} /-->` } })));
const ownMade = JSON.parse(text(await c.callTool({ name: 'apply_draft', arguments: { prepared_id: own.prepared_id, token: own.token } })));
const ownPage = JSON.parse(text(await c.callTool({ name: 'read_page', arguments: { id: ownMade.post_id } })));
const det = JSON.parse(text(await c.callTool({ name: 'detach_pattern_in_draft', arguments: { page_id: ownMade.post_id, fingerprint: ownPage.fingerprint, pattern_id: pmade.pattern_id } })));
ok(det.detached_references === 1, 'detach_pattern_in_draft prepares the replacement');
await c.callTool({ name: 'apply_draft', arguments: { prepared_id: det.prepared_id, token: det.token } });
const ownAfter = JSON.parse(text(await c.callTool({ name: 'read_page', arguments: { id: ownMade.post_id } })));
ok(!ownAfter.content.includes('"ref"') && ownAfter.content.includes('Edited by SDK'), 'after apply_draft the page holds its own copy of the pattern');
// Scheduling crosses the bridge: the tool offers publish_at, a malformed time is refused, a good one files a request that carries it and publishes nothing.
const pubTool = listed.find((x) => x.name === 'request_publish_draft');
ok(pubTool && pubTool.inputSchema.properties.publish_at && !pubTool.inputSchema.required.includes('publish_at'), 'request_publish_draft offers an optional publish_at');
const badWhen = await c.callTool({ name: 'request_publish_draft', arguments: { page_id: ownMade.post_id, publish_at: 'next tuesday please' } });
ok(badWhen.isError === true && /publish_at/.test(text(badWhen)), 'a publish_at that is not a date and time with its zone is refused');
const when = new Date(Date.now() + 2 * 86400000); when.setUTCSeconds(0, 0);
const sched = JSON.parse(text(await c.callTool({ name: 'request_publish_draft', arguments: { page_id: ownMade.post_id, publish_at: when.toISOString().replace('.000Z', 'Z') } })));
ok(sched.status === 'pending' && sched.publish_at === when.toISOString().replace('.000Z', 'Z') && sched.pending_review === true && /approve/i.test(sched.next), 'a good publish_at files a request that waits for a person and carries the time');
const after = JSON.parse(text(await c.callTool({ name: 'read_page', arguments: { id: ownMade.post_id } })));
ok(after.status === 'draft', 'and the page is still a draft');
// Template changes cross the bridge: read_page says what is offered, an unknown template is refused, a good one files a request and changes nothing.
const tplTool = listed.find((x) => x.name === 'request_template_change');
ok(tplTool && tplTool.inputSchema.required.includes('page_id') && tplTool.inputSchema.required.includes('template') && tplTool.annotations.readOnlyHint !== true, 'request_template_change takes page_id and template and is a write tool');
const tplPage = JSON.parse(text(await c.callTool({ name: 'read_page', arguments: { id: ownMade.post_id } })));
const offered = Object.keys(tplPage.templates_offered || {}).filter((k) => k !== 'default');
ok(tplPage.template_now === 'default' && tplPage.templates_offered && tplPage.templates_offered.default, 'read_page names the template in use and what the theme offers');
const badTpl = await c.callTool({ name: 'request_template_change', arguments: { page_id: ownMade.post_id, template: 'not-a-template.php' } });
ok(badTpl.isError === true && /does not offer/.test(text(badTpl)), 'a template the theme does not offer is refused');
if (offered.length) {
  const tplReq = JSON.parse(text(await c.callTool({ name: 'request_template_change', arguments: { page_id: ownMade.post_id, template: offered[0] } })));
  ok(tplReq.status === 'pending' && tplReq.kind === 'template' && tplReq.template === offered[0] && tplReq.pending_review === true && /approve/i.test(tplReq.next), 'a template the theme offers files a request that waits for a person');
  const tplAfter = JSON.parse(text(await c.callTool({ name: 'read_page', arguments: { id: ownMade.post_id } })));
  ok(tplAfter.template_now === 'default', 'and the page still uses its template');
} else { console.log('NOTE the fixture theme offers no extra template; the filing path is covered by tests/integration/mcp-template.php'); }
await c.close();
ok(true, 'closed cleanly');
console.log('ALL OK (' + n + ')');
