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
ok(tools.length === 11 && !tools.some((x) => /create|write|update|apply|publish|delete/.test(x)), 'eleven tools, none of them writes: ' + tools.join(','));
ok((await c.listTools()).tools.every((x) => x.annotations && x.annotations.readOnlyHint === true), 'every tool is annotated read only');
const info = JSON.parse(text(await c.callTool({ name: 'site_info', arguments: {} })));
ok(info.writes === false && info.not_run.length > 0, 'site_info is honest about what did not run');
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
await c.close();
ok(true, 'closed cleanly');
console.log('ALL OK (' + n + ')');
