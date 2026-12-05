import { test } from 'node:test';
import assert from 'node:assert/strict';
import { captureHandoffRequest, createDevelopmentPrompt, generationFailureMeta, safeHandoffData, safeReferenceUrl } from '../../src/utils/developmentHandoff.mjs';
const capture = () => captureHandoffRequest({ prompt: 'Build the pricing section; keep the footer', siteUrl: 'https://example.test/subsite/', siteName: 'Project', blogId: 2,
    postId: 37, postType: 'page', title: 'Pricing', pageUrl: 'https://example.test/subsite/?page_id=37&preview_nonce=secret', mode: 'multi-step',
    figmaUrl: 'https://www.figma.com/design/Example/Project?node-id=10-2&token=secret', decomposition: { sections: [{ intent: 'Pricing comparison', content: { price: 0, available: false, title: '' } }] } });
const prompt = (request = capture(), meta = {}) => createDevelopmentPrompt({ request, meta, scope: 'section', target: 'Pricing below the hero', preserve: 'Footer and all other pages' });
test('captures source identity, exact selected design and native false/zero/empty states', () => {
    const r = capture(); assert.equal(r.source.blog_id, 2); assert.equal(r.source.post_id, 37); assert.equal(r.source.page_url, 'https://example.test/subsite/?page_id=37');
    assert.equal(r.references.figma_url, 'https://www.figma.com/design/Example/Project?node-id=10-2');assert.deepEqual(r.plan.sections[0].content, { price: 0, available: false, title: '' });
});
test('snapshot survives later changes to the original decomposition', () => {
    const plan = { sections: [{ intent: 'Original intent' }] };const r = captureHandoffRequest({ decomposition: plan });plan.sections[0].intent = 'New intent';assert.equal(r.plan.sections[0].intent, 'Original intent');
});
test('exports gaps, unknown blocks and withheld context distinctly, without claiming absence or approval', () => {
    const s = prompt(capture(), { gaps: { reported: [{ need: 'comparison', why: 'No inspected match' }], unknown_blocks: ['acf/maybe'] }, context: { withheld: ['block-details'] } });
    for (const text of ['comparison','acf/maybe','block-details','not proof that a component is absent','not a missing capability','not authorization','private isolated copy','paid model calls automatically','exact steps to resume']) assert.ok(s.includes(text), text);
});
test('rejects missing scope and requires a described partial/site target', () => {
    assert.throws(() => createDevelopmentPrompt({ request: capture(), scope: '' }), /Choose/);
    for (const scope of ['section','component','targeted-edit','site']) assert.throws(() => createDevelopmentPrompt({ request: capture(), scope }), /Describe/);
    assert.ok(createDevelopmentPrompt({ request: capture(), scope: 'page' }).includes('Preserve everything outside'));
});
test('does not silently truncate a large request or deep payload', () => {
    assert.throws(() => captureHandoffRequest({ prompt: 'x'.repeat(170000) }), /too large/);
    let deep={};for(let i=0;i<132;i++)deep={nested:deep};assert.throws(()=>safeHandoffData(deep),/too large/);
});
test('known private transport and credential fields are excluded, recursively', () => {
    const clean = safeHandoffData({ nested: { api_key: 'private-a', nonce: 'private-b', headers: { Authorization: 'private-c' }, api_response: { secret: 'private-d' }, source: 'design' } });
    assert.deepEqual(clean, { nested: { source: 'design' } });
    const r = captureHandoffRequest({ ...capture(), prompt: 'Allowed', api_response: { secret: 'wire-secret' }, settings: { nonce: 'nonce-secret' } });assert.ok(!JSON.stringify(r).includes('wire-secret'));assert.ok(!JSON.stringify(r).includes('nonce-secret'));
});
test('URL credentials/signatures/nonces are removed; Figma node and WordPress IDs survive', () => {
    assert.equal(safeReferenceUrl('https://user:pass@example.test/page?p=4&signature=private&preview_nonce=private#private'), 'https://example.test/page?p=4');
    assert.equal(safeReferenceUrl('javascript:alert(1)'), '');assert.equal(safeReferenceUrl('not a url'), '');
    assert.equal(safeReferenceUrl('https://figma.com.evil.test/?node-id=1-2&token=secret'), 'https://figma.com.evil.test/');
});
test('obvious credentials embedded in free text are redacted without executing design text', () => {
    const s = prompt(captureHandoffRequest({ prompt: 'API_KEY=abc123 password="dont-share" Bearer abc.def.ghi https://user:pass@example.test/?token=private' }));
    for(const secret of ['abc123','dont-share','abc.def.ghi','user:pass','token=private'])assert.ok(!s.includes(secret),secret);
    assert.ok(s.includes('[redacted]'));
});
test('missing design or access stays a concrete request for supplied references', () => {
    const s=prompt(captureHandoffRequest({ prompt:'Match my image',imageReference:{attachment_id:23,name:'Design.png'} }));assert.ok(s.includes('Design.png'));assert.ok(s.includes('Attach the original image/design file'));assert.ok(s.includes('not a live job'));
});
test('normalizes direct/structured error envelopes without exporting arbitrary error data', () => {
    const a=generationFailureMeta({data:{gaps:[{need:'A'}],withheld:['B'],nonce:'secret'}});assert.deepEqual(a.gaps.reported,[{need:'A'}]);assert.deepEqual(a.context.withheld,['B']);assert.ok(!JSON.stringify(a).includes('secret'));
    const b=generationFailureMeta({data:{gaps:{reported:[{need:'C'}],unknown_blocks:['acf/unknown']},context:{withheld:['D']}}});assert.equal(b.gaps.reported[0].need,'C');assert.deepEqual(b.gaps.unknown_blocks,['acf/unknown']);assert.deepEqual(b.context.withheld,['D']);
});

test('image confidence and missing context are explicit, not silently upgraded',()=>{const r=captureHandoffRequest({prompt:'Match screenshot',imageReference:{attachment_id:23},imageFidelity:{vision_verified:false,notice:'Reduced fidelity'}});assert.equal(r.references.image_fidelity.vision_verified,false);const s=prompt(r,{handoff_capture_issue:'Full plan unavailable; attach original'});assert.ok(s.includes('Reduced fidelity'));assert.ok(s.includes('Full plan unavailable; attach original'));});
