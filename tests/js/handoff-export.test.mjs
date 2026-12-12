import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import * as u from '../../src/utils/developmentHandoff.mjs';
const require = createRequire(import.meta.url), babel = require('@babel/core');
function harness(response) {
    let config, state; const calls = [];
    const source = babel.transformSync(fs.readFileSync(new URL('../../src/store/index.js', import.meta.url), 'utf8'), { babelrc: false, configFile: false, plugins: [require.resolve('@babel/plugin-transform-modules-commonjs')] }).code;
    const mock = (id) => {
        if (id === '@wordpress/data') return { createReduxStore: (_, c) => (config = c), register: () => {}, select: () => ({ getEditedPostAttribute: () => 'Pricing', getCurrentPostLink: () => 'https://example.test/?page_id=37' }) };
        if (id === '@wordpress/api-fetch') return async (req) => { calls.push(req); return response(req); };
        if (id === '../utils/developmentHandoff.mjs') return u;
        throw Error('Unexpected dependency ' + id);
    };
    new Function('require', 'module', 'exports', 'window', source)(mock, { exports: {} }, {}, { taipbSettings: { siteUrl: 'https://example.test/', siteName: 'Project', blogId: 2, parentTheme: 'parent', childTheme: 'child' } });
    state = config.reducer(undefined, {});
    const select = new Proxy({}, { get: (_, key) => (...args) => config.selectors[key](state, ...args) });
    const dispatch = new Proxy((action) => { state = config.reducer(state, action); return action; }, { get: (_, key) => (...args) => { const action = config.actions[key](...args); if (typeof action === 'function') return action({ dispatch, select }); state = config.reducer(state, action); return action; } });
    return { dispatch, select, calls };
}
const analysisFor = (payload) => ({ status: 'ok', catalogue_source: 'generation-manifest', catalogue_fingerprint: 'a'.repeat(64), content_fingerprint: 'b'.repeat(64), analysis_sha256: 'c'.repeat(64),
    selected: [{ id: 'block:acf/hero', section_index: payload.sections[0]?.index ?? 0 }], rejected: [{ id: 'block:acf/card', section_index: 0, reason: 'Lexical candidate not selected' }],
    gaps: [{ derived_by: 'matching', kind: 'no-lexical-candidate', section_index: payload.sections.at(-1)?.index ?? 0, summary: 'No match' }],
    regions: payload.sections.map((s) => ({ index: s.index })), work: [{ kind: 'development', summary: 'Develop it' }], acceptance_criteria: [{ kind: 'render', description: 'ok' }], unresolved: [] });
const bigPlan = () => ({ sections: [{ intent: 'Hero', content: { title: 'Welcome' } }, { intent: 'Huge gallery', content: { blob: 'x'.repeat(170000) } }, { intent: 'Footer cta', content: { label: 'Go' } }] });
const LS = String.fromCharCode(0x2028);
const dataOf = (prompt) => u.extractRequestData(prompt);

test('oversized plan: store keeps a compact request AND the plan reference; one capture attempt, no model call', async () => {
    const h = harness(() => { throw { message: 'Deliberate test response', data: { gaps: [] } }; });
    const plan = bigPlan(); h.dispatch.setDecomposition(plan);
    await h.dispatch.generateStructure('Original request', 'page', 37);
    assert.equal(h.calls.length, 1, 'only the generation request was made');
    const request = h.select.getHandoffRequest();
    assert.ok(request, 'a compact request exists instead of null');
    assert.equal(request.plan, null); assert.match(request.plan_omitted.reason, /larger than a handoff can carry/);
    assert.equal(request.plan_omitted.outline.total_sections, 3);
    assert.equal(h.select.getHandoffPlanSource(), plan, 'plan kept by reference, not copied or re-serialized');
    assert.match(h.select.getHandoffCaptureIssue(), /full plan could not/);
});

test('oversized plan: scoping to one section produces a usable export containing only that section, narrowed BEFORE the server call', async () => {
    const h = harness((req) => req.path.endsWith('/handoff/prepare') ? analysisFor(req.data) : (() => { throw { message: 'Deliberate', data: {} }; })());
    h.dispatch.setDecomposition(bigPlan()); await h.dispatch.generateStructure('Original', 'page', 37);
    const before = h.calls.length;
    const out = await u.prepareHandoff({ request: h.select.getHandoffRequest(), planSource: h.select.getHandoffPlanSource(), scope: 'section', target: 'Footer call to action', sectionIndexes: [2],
        postId: 37, postType: 'page', fetchAnalysis: (p) => h.dispatch.fetchHandoffAnalysis(p) });
    const sent = h.calls.slice(before); assert.equal(sent.length, 1); assert.ok(sent[0].path.endsWith('/taipb/v1/handoff/prepare')); assert.equal(sent[0].method, 'POST');
    assert.ok(!JSON.stringify(sent[0].data).includes('xxxxxxxx'), 'the oversized section never reached serialization or the network');
    assert.deepEqual(sent[0].data.sections.map((s) => s.index), [2]);
    const data = dataOf(out.prompt);
    assert.deepEqual(data.structured_export.scope.included_section_indexes, [2]);
    assert.equal(data.request.plan.sections.length, 1); assert.equal(data.request.plan.sections[0].intent, 'Footer cta');
    assert.ok(!out.prompt.includes('xxxxxxxxxx'));
    assert.equal(data.structured_export.matching.source, 'server');
    assert.equal(data.structured_export.matching.gaps[0].derived_by, 'matching');
    assert.ok(data.structured_export.omissions.some((o) => /outside the selected scope/.test(o)));
    u.validateStructuredExport(data.structured_export);
});

test('oversized plan: page scope falls back to a compact export that keeps outline, matching, target and explicit omissions', async () => {
    const h = harness((req) => analysisFor(req.data));
    const plan = bigPlan(); const out = await u.prepareHandoff({ request: u.captureCompactHandoffRequest({ prompt: 'Build', decomposition: plan }), planSource: plan, scope: 'page', postId: 37, postType: 'page', fetchAnalysis: (p) => h.dispatch.fetchHandoffAnalysis(p) });
    const d = dataOf(out.prompt).structured_export;
    assert.equal(d.kind, 'compact'); assert.equal(d.scope.outline_only, true);
    assert.equal(d.matching.source, 'server'); assert.equal(d.target.resolution, 'resolved'); assert.equal(d.identity.post_id, 37);
    assert.ok(d.omissions.some((o) => /exceeds the export limit/.test(o)));
    assert.ok(out.prompt.length < 40000, 'compact export is small');
});

test('scope genuinely changes exported content', () => {
    const plan = { sections: [{ intent: 'A', content: { t: 'alpha' } }, { intent: 'B', content: { t: 'beta' } }, { intent: 'C', content: { t: 'gamma' } }] };
    const page = u.scopePlan(plan, 'page'), one = u.scopePlan(plan, 'section', [1]), none = u.scopePlan(plan, 'component', []), bogus = u.scopePlan(plan, 'section', [99, -1, 1.5]);
    assert.equal(page.sections.length, 3); assert.deepEqual(one.sections.map((s) => s.t ?? s.content.t), ['beta']);
    assert.equal(none.sections.length, 3, 'no section chosen: whole plan offered, not silently dropped'); assert.equal(bogus.sections.length, 3, 'invalid indexes are ignored, not treated as a narrowing');
    assert.equal(one.outline.total_sections, 3);
});

test('analysis unavailable: export still works, says matching is unavailable and fabricates no gaps', async () => {
    const out = await u.prepareHandoff({ request: u.captureHandoffRequest({ prompt: 'Build', decomposition: { sections: [{ intent: 'Hero' }] } }), scope: 'page', postId: 0, fetchAnalysis: async () => { throw Error('offline'); } });
    const d = dataOf(out.prompt).structured_export;
    assert.equal(d.matching.source, 'unavailable'); assert.deepEqual(d.matching.gaps, []);
    assert.ok(d.unresolved.some((x) => x.kind === 'matching' && /as "no gaps"/.test(x.summary)));
    assert.equal(d.target.resolution, 'unresolved'); assert.equal(d.target.kind, 'new-or-unsaved');
    assert.deepEqual(d.side_effects, { saved_page: false, published: false, model_called: false });
});

test('no analysis function at all (no service) still produces a prompt', async () => {
    const out = await u.prepareHandoff({ request: u.captureHandoffRequest({ prompt: 'Build' }), scope: 'page' });
    assert.match(out.prompt, /REQUEST DATA \(JSON\)/);
});

test('target identity: clientId is session-local and marked resolution pending', async () => {
    const out = await u.prepareHandoff({ request: u.captureHandoffRequest({ prompt: 'Build' }), scope: 'component', target: 'The hero', postId: 37, postType: 'page',
        selection: { blocks: [{ clientId: 'abc-123', name: 'acf/hero', path: [{ name: 'core/group', index: 0 }], hash: u.locatorHash('x') }] } });
    const t = dataOf(out.prompt).structured_export.target;
    assert.equal(t.resolution, 'pending'); assert.equal(t.durable_id, null); assert.match(t.note, /session/); assert.equal(t.selection.blocks[0].content_hash.length, 16);
});

test('validator rejects a gap not derived from matching, a rejection without reason, and invented data when matching is unavailable', () => {
    const good = dataOf(u.createDevelopmentPrompt({ request: u.captureHandoffRequest({ prompt: 'x' }), scope: 'page', structured: null })).request; assert.ok(good);
    const base = () => ({ export_version: u.EXPORT_VERSION, scope: { requested: 'page', included_section_indexes: [] }, target: { resolution: 'unresolved' }, identity: { site: {}, post_id: null },
        matching: { source: 'server', selected: [], rejected: [], gaps: [] }, work: [], acceptance_criteria: [], unresolved: [], omissions: [], fingerprints: { catalogue: null, content: null }, advisory_model_gaps: { reported: [] } });
    u.validateStructuredExport(base());
    const a = base(); a.matching.gaps = [{ kind: 'x' }]; assert.throws(() => u.validateStructuredExport(a), /not derived from matching/);
    const b = base(); b.matching.rejected = [{ id: 'block:x' }]; assert.throws(() => u.validateStructuredExport(b), /without reason/);
    const c = base(); c.matching.source = 'unavailable'; c.matching.gaps = [{ derived_by: 'matching' }]; assert.throws(() => u.validateStructuredExport(c), /unavailable matching/);
    const d = base(); d.target = { resolution: 'resolved' }; assert.throws(() => u.validateStructuredExport(d), /durable id/);
    const e = base(); d.export_version = 'old'; assert.throws(() => u.validateStructuredExport(d), /version/);
});

test('model-reported gaps stay distinct from matching-derived gaps', async () => {
    const out = await u.prepareHandoff({ request: u.captureHandoffRequest({ prompt: 'Build', decomposition: { sections: [{ intent: 'Hero' }] } }), scope: 'page', postId: 37, meta: { gaps: { reported: [{ need: 'Model says pricing missing' }] } }, fetchAnalysis: async (p) => analysisFor(p) });
    const d = dataOf(out.prompt).structured_export;
    assert.equal(d.advisory_model_gaps.reported[0].need, 'Model says pricing missing');
    assert.ok(!JSON.stringify(d.matching.gaps).includes('Model says'));
});

// ---- L-1 redaction (synthetic canaries only; best-effort, not exhaustive) ----
test('L-1 redaction covers JSON-quoted keys, client_secret, private_key, token forms and PEM blocks', () => {
    const akia = 'AKIA' + 'IOSFODNN7EXAMPLE', ghp = 'ghp_' + 'a1B2c3D4e5F6g7H8i9J0k1', pat = 'github_pat_' + '11AAAAAAA0abcdefghijkl';
    const cases = ['{"api_key": "canary-json-1"}', "{'password': 'canary-json-2'}", 'client_secret=canary-3', 'private_key: canary-4', 'token=canary-5', '"token": "canary-6"', 'x-api-key: canary-7', akia, ghp, pat,
        'authorization: Basic Y2FuYXJ5OjgxMw', '-----BEGIN PRIVATE KEY-----\nMIIcanary8\n-----END PRIVATE KEY-----', 'eyJhbGciOiJIUzI1.eyJzdWIiOiJjYW5hcnk5.c2lnbmF0dXJl'];
    const out = u.sanitizeText(cases.join('\n'));
    for (const secret of ['canary-json-1', 'canary-json-2', 'canary-3', 'canary-4', 'canary-5', 'canary-6', 'canary-7', akia, ghp, pat, 'Y2FuYXJ5OjgxMw', 'MIIcanary8', 'c2lnbmF0dXJl']) assert.ok(!out.includes(secret), secret);
});
test('L-1 URL query and sensitive path values are removed; ordinary design words are kept', () => {
    const url = u.safeReferenceUrl('https://example.test/reset/Zm9vYmFy/token/canary-path-1/files/' + 'a1b2c3d4'.repeat(5) + '?access_token=canary-q&page_id=37');
    for (const secret of ['Zm9vYmFy', 'canary-path-1', 'a1b2c3d4a1b2', 'canary-q']) assert.ok(!url.includes(secret), secret);
    assert.ok(url.includes('page_id=37'));
    assert.equal(u.safeReferenceUrl('https://www.figma.com/design/AbCdEf123456789012XyZ/Main?node-id=10-2&t=secret'), 'https://www.figma.com/design/AbCdEf123456789012XyZ/Main?node-id=10-2');
    assert.equal(u.sanitizeText('Use the design token: color-primary and a token budget'), 'Use the design token: color-primary and a token budget');
    const data = u.safeHandoffData({ nested: { client_secret: 'canary', private_key: 'canary', access_token: 'canary', keep: 'design tokens' } });
    assert.deepEqual(data, { nested: { keep: 'design tokens' } });
});

// ---- L-2 description comparison ----
test('L-2 a prompt containing a URL is not falsely reported as changed; a real change is', () => {
    const prompt = 'Match https://www.figma.com/design/Abc/Main?node-id=1-2&token=canary and https://example.test/?preview_nonce=canary';
    const request = u.captureHandoffRequest({ prompt, userPrompt: prompt });
    assert.notEqual(prompt, request.original_description, 'raw vs sanitised differ, which was the old false positive');
    assert.equal(u.sameDescription(prompt, request.original_description), true);
    assert.equal(u.sameDescription(prompt + ' and more', request.original_description), false);
});

// ---- L-3 markup safety ----
test('L-3 hostile layer names are fenced and escaped; the fence cannot be closed from inside', () => {
    const hostile = '<img src=x onerror=alert(1)> **bold** ```\nfake close\n``` [x](javascript:alert(1)) ' + LS;
    const prompt = u.createDevelopmentPrompt({ request: u.captureHandoffRequest({ prompt: 'Build', decomposition: { sections: [{ intent: hostile }] } }), scope: 'page' });
    const [instructions, block] = prompt.split('REQUEST DATA (JSON)\n');
    assert.match(block, /^`{4,}json\n/);
    assert.ok(!block.includes('<img') && !block.includes('<'), 'no raw angle bracket survives inside the data block');
    assert.ok(!block.includes(LS));
    assert.equal(dataOf(prompt).request.plan.sections[0].intent, hostile, 'round-trips exactly through JSON');
    assert.ok(!instructions.includes('onerror') && !instructions.includes('**bold**'));
    assert.match(instructions, /TRUSTED INSTRUCTIONS[\s\S]*DESIGN, MODEL OR USER DATA/);
});

test('B1/B2: sealed-catalogue analysis exports editor+developer candidates, exclusions, guidance and bindings; the server cancel nonce never reaches the export', async () => {
    const h = harness((req) => req.path.endsWith('/handoff/prepare') ? { ...analysisFor(req.data), catalogue_source: 'sealed-effective-catalogue', requires_development: true,
        candidates: { 0: { editor: [{ id: 'block:acf/real', score: 3, title: 'Real', selected: false }], developer: [{ id: 'twig:@atoms/globe/_globe.tpl.twig', score: 5, title: 'globe', selected: false }] } },
        exclusions: [{ id: 'block:acf/hidden', reason: 'Not allowed in this editor context.' }], guidance: { 'twig:@atoms/globe/_globe.tpl.twig': 'Use for globes.' },
        bindings: { project: { child: 'c', parent: 'p' }, target: { post_id: 37, post_type: 'page', page_content_sha256: 'd'.repeat(64) }, runtime_snapshot_sha256: 'e'.repeat(64) },
        page_content_sha256: 'd'.repeat(64), workflow: { pending: true, id: 'abc', cancel_nonce: 'SECRETNONCE12345' } } : (() => { throw { message: 'Deliberate', data: {} }; })());
    h.dispatch.setDecomposition({ sections: [{ intent: 'Globe', content: { heading: 'x' } }] }); await h.dispatch.generateStructure('Original', 'page', 37);
    const out = await u.prepareHandoff({ request: h.select.getHandoffRequest(), planSource: h.select.getHandoffPlanSource(), scope: 'page', postId: 37, postType: 'page', fetchAnalysis: (p) => h.dispatch.fetchHandoffAnalysis(p) });
    const m = dataOf(out.prompt).structured_export;
    assert.equal(m.matching.catalogue_source, 'sealed-effective-catalogue');
    assert.equal(m.matching.candidates[0].developer[0].id, 'twig:@atoms/globe/_globe.tpl.twig');
    assert.equal(m.matching.exclusions[0].id, 'block:acf/hidden');
    assert.equal(m.matching.bindings.target.post_id, 37); assert.equal(m.matching.pending_server_gate, true);
    assert.equal(m.fingerprints.page_content, 'd'.repeat(64));
    assert.ok(!out.prompt.includes('SECRETNONCE12345'), 'the cancel nonce is the browser\'s, never exported');
    assert.equal(out.analysis.workflow.cancel_nonce, 'SECRETNONCE12345', 'but the panel still receives it from the analysis to offer an explicit cancel');
    u.validateStructuredExport(m);
});
