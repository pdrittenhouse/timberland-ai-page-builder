// Review flow through the real bridge with the SDK client (no model). The site must have review required; REVIEWER_CMD approves a request out of band
// (the way a person does on the site's screen) and receives the request id in REQUEST_ID.
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { fileURLToPath } from 'node:url';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';

const server = fileURLToPath(new URL('../server.mjs', import.meta.url));
const secret = readFileSync(process.env.SDK_SECRET_FILE, 'utf8').trim();
let n = 0; const ok = (c, l) => { if (!c) { console.error('FAIL ' + l); process.exit(1); } n++; console.log('OK ' + l); };
const t = new StdioClientTransport({ command: 'node', args: [server], env: { PATH: process.env.PATH, TAIPB_SITE_URL: process.env.SITE_URL, TAIPB_USER: 'sdk_ed', TAIPB_HOST_HEADER: 'fixture.invalid', TAIPB_REST_BASE: '/?rest_route=', TAIPB_APP_PASSWORD: secret }, stderr: 'pipe' });
const c = new Client({ name: 'taipb-review-test', version: '1' });
await c.connect(t);
const text = (res) => res.content.map((x) => x.text).join('');
const json = async (name, args = {}) => JSON.parse(text(await c.callTool({ name, arguments: args })));
const names = (await c.listTools()).tools.map((x) => x.name);
ok(names.includes('check_review') && names.includes('list_reviews') && !names.some((x) => /approve_|decide|decline/.test(x)), 'review tools exist and no tool approves anything');
const listed = (await c.listTools()).tools;
ok(['check_review', 'list_reviews'].every((k) => listed.find((x) => x.name === k).annotations.readOnlyHint === true), 'both review tools are read only');
const info = await json('site_info');
ok(info.review_required === true && /REVIEW IS REQUIRED/.test(info.writes), 'site_info says review is required');

const para = (s) => `<!-- wp:paragraph --><p>${s}</p><!-- /wp:paragraph -->`;
const prep = await json('prepare_draft', { title: 'Needs a person', markup: para('Waiting for review') });
const filed = await json('apply_draft', { prepared_id: prep.prepared_id, token: prep.token });
ok(filed.pending_review === true && filed.status === 'pending' && /cannot approve/.test(filed.next), 'apply_draft files a request instead of saving');
ok((await json('find_pages', { search: 'Needs a person' })).pages.length === 0, 'nothing was saved');
const chk = await json('check_review', { request_id: filed.request_id });
ok(chk.status === 'pending' && chk.summary === prep.summary, 'check_review shows it pending with the summary the client saw');
ok((await json('list_reviews')).requests.some((x) => x.request_id === filed.request_id), 'list_reviews lists it');
const bad = await c.callTool({ name: 'check_review', arguments: { request_id: '00000000-0000-4000-8000-000000000000' } });
ok(bad.isError === true, 'an unknown request is a plain error');

const approved = spawnSync('sh', ['-c', process.env.REVIEWER_CMD], { env: { ...process.env, REQUEST_ID: filed.request_id }, encoding: 'utf8', timeout: 60000 });
ok(approved.status === 0 && /APPROVED/.test(approved.stdout), 'a person approves it out of band (' + approved.stdout.trim().split('\n').pop() + ')');
const after = await json('check_review', { request_id: filed.request_id });
ok(after.status === 'approved' && after.result.post_id > 0 && after.result.published === false, 'check_review now shows it approved, with the draft that was made');
const page = await json('read_page', { id: after.result.post_id });
ok(page.status === 'draft' && page.content.includes('Waiting for review'), 'the draft exists and holds what was reviewed');
const again = await json('apply_draft', { prepared_id: prep.prepared_id, token: prep.token });
ok(again.status === 'approved' && again.pending_review === false, 'applying again returns the approved request');
await c.close();
console.log('ALL OK (' + n + ')');
