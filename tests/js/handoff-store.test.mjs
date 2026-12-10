import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import * as utilities from '../../src/utils/developmentHandoff.mjs';
const require=createRequire(import.meta.url),babel=require('@babel/core');
function harness(response) {
    let config, state, calls=[];
    const source=babel.transformSync(fs.readFileSync(new URL('../../src/store/index.js',import.meta.url),'utf8'),{babelrc:false,configFile:false,plugins:[require.resolve('@babel/plugin-transform-modules-commonjs')]}).code;
    const mock=(id)=>{
        if(id==='@wordpress/data')return{createReduxStore:(_,c)=>(config=c),register:()=>{},select:()=>({getEditedPostAttribute:()=> 'Pricing',getCurrentPostLink:()=> 'https://example.test/?page_id=37&preview_nonce=private'})};
        if(id==='@wordpress/api-fetch')return async(req)=>{calls.push(req);return response(req);};
        if(id==='../utils/developmentHandoff.mjs')return utilities;
        throw Error('Unexpected dependency '+id);
    };
    new Function('require','module','exports','window',source)(mock,{exports:{}},{},{taipbSettings:{siteUrl:'https://example.test/',siteName:'Project',blogId:2,parentTheme:'parent',childTheme:'child'}});
    state=config.reducer(undefined,{});
    const select=new Proxy({},{get:(_,key)=>(...args)=>config.selectors[key](state,...args)});
    const dispatch=new Proxy((action)=>{state=config.reducer(state,action);return action;},{get:(_,key)=>(...args)=>{const action=config.actions[key](...args);if(typeof action==='function')return action({dispatch,select});state=config.reducer(state,action);return action;}});
    return{dispatch,select,calls};
}
const plan=()=>({sections:[{intent:'Comparison',content:{price:0}}]});
test('direct error keeps original plan and actual clarification prompt after cleanup; gaps survive',async()=>{
    const h=harness(()=>{throw{message:'Missing component',data:{gaps:[{need:'comparison',why:'not inspected'}],withheld:['details'],nonce:'do-not-export'}};});
    h.dispatch.setPrompt('Original request');h.dispatch.setDecomposition(plan());h.dispatch.setFigmaUrl('https://figma.com/design/A/B?node-id=1-2');
    await h.dispatch.generateWithPatterns('Original request','page',37,['pattern_hero'],{image_handling:'keep'});
    assert.equal(h.calls.length,1);assert.equal(h.select.getDecomposition(),null);assert.equal(h.select.getGenerationMeta().gaps.reported[0].need,'comparison');
    const r=h.select.getHandoffRequest();assert.equal(r.plan.sections[0].intent,'Comparison');assert.ok(r.request.includes('Keep the existing pattern image unchanged.'));assert.equal(r.request,h.calls[0].data.prompt);assert.equal(r.source.post_id,37);assert.deepEqual(r.selected_patterns,h.calls[0].data.use_patterns);assert.equal(r.generation_path,'direct');assert.equal(r.requested_generation_mode,'multi-step');assert.deepEqual(r.clarification_answers,{image_handling:'keep'});assert.ok(!JSON.stringify(r).includes('do-not-export'));
});
test('structure followed by assembly retains the plan even when assembly clears it',async()=>{
    const tree={blocks:[{block:'acf/image',data:{alt_text:'Actual proposal'}}]};
    const h=harness((r)=>r.path.endsWith('/structure')?{block_tree:tree,gaps:{reported:[]}}:{markup:'<!-- fixture assembly response -->',validation:{valid:true},generation:{id:'fixture-receipt'}});
    h.dispatch.setPrompt('Build comparison');h.dispatch.setDecomposition(plan());await h.dispatch.generateStructure('Build comparison','page',37);
    await h.dispatch.assembleMarkup('page',37);assert.equal(h.select.getDecomposition(),null);assert.equal(h.select.getHandoffRequest().plan.sections[0].intent,'Comparison');assert.equal(h.select.getBlockTree().blocks[0].data.alt_text,'Actual proposal');assert.equal(h.select.getHandoffRequest().generation_path,'structured');
});
test('starting another request clears stale handoff/gaps',async()=>{
    const h=harness(()=>({}));h.dispatch.setHandoffRequest({request:'Old'});h.dispatch.setGenerationMeta({gaps:{reported:[{need:'Old'}]}});h.dispatch.setHandoffCaptureIssue('old issue');h.dispatch.setMatching(true);
    assert.equal(h.select.getHandoffRequest(),null);assert.equal(h.select.getGenerationMeta(),null);assert.equal(h.select.getHandoffCaptureIssue(),'');
});
test('optional export-size refusal never blocks or repeats generation, and no longer dead-ends the handoff',async()=>{
    const h=harness(()=>{throw{message:'Deliberate test response',data:{gaps:[]}};});h.dispatch.setDecomposition({sections:[{intent:'Large',content:{copy:'x'.repeat(170000)}}]});
    await h.dispatch.generateStructure('Original request','page',37);assert.equal(h.calls.length,1);assert.match(h.select.getHandoffCaptureIssue(),/full plan could not/);assert.equal(h.select.isStructuring(),false);
    assert.equal(h.select.getHandoffRequest().plan,null);assert.ok(h.select.getHandoffRequest().plan_omitted);assert.equal(h.select.getHandoffPlanSource().sections[0].intent,'Large');
});

test('a new image invalidates the old plan/tree/reference even when image reading fails',async()=>{const h=harness(()=>{throw{message:'Image unavailable'};});h.dispatch.setDecomposition(plan());h.dispatch.setBlockTree({blocks:[{block:'acf/old'}]});h.dispatch.setFigmaUrl('https://figma.com/design/Old/Frame?node-id=1-1');h.dispatch.setHandoffRequest({request:'Old attempt'});await h.dispatch.decomposeImage(99,'New design.png');assert.equal(h.select.getDecomposition(),null);assert.equal(h.select.getBlockTree(),null);assert.equal(h.select.getFigmaUrl(),'');assert.equal(h.select.getHandoffRequest(),null);assert.equal(h.select.getHandoffImage().attachment_id,99);assert.equal(h.select.isImageVisionVerified(),false);});
test('B2: cancel is an explicit nonce-bearing POST; a developer result is evidence that is sent only when present',async()=>{
    const h=harness(()=>({markup:'<!-- wp:acf/card /-->',validation:{valid:true}}));
    h.dispatch.setBlockTree({blocks:[{block:'acf/card',data:{}}]});
    await h.dispatch.assembleMarkup('page',37);
    assert.equal(JSON.stringify(h.calls.at(-1).data).includes('developer_result'),false,'omitted (on the wire): the server still decides from its own pending record');
    h.dispatch.setDeveloperResult({version:'taipb-developer-result/1'});assert.deepEqual(h.select.getDeveloperResult(),{version:'taipb-developer-result/1'});
    await h.dispatch.assembleMarkup('page',37);
    assert.deepEqual(h.calls.at(-1).data.developer_result,{version:'taipb-developer-result/1'});
    await h.dispatch.cancelHandoff({postId:37,nonce:'n-1',reason:'not needed'});
    const call=h.calls.at(-1);assert.equal(call.path,'/taipb/v1/handoff/cancel');assert.equal(call.method,'POST');assert.deepEqual(call.data,{post_id:37,nonce:'n-1',reason:'not needed'});
});
