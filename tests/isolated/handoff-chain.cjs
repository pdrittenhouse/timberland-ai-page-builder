// Native producer-to-application handoff chain, in a disposable WordPress. No model calls, no mocked producer, no hand-signed record:
//   prepare (sealed effective catalogue) -> REAL production build of the developed component -> stage + register -> capture the fresh effective
//   catalogue -> REAL checks (framework visual queue specs + screenshots) -> REAL producer CLI (provisioned root, authenticated record in the options table)
//   -> developer result -> assemble -> verified save -> acknowledgement/completion -> rendered output.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto'),{spawnSync}=require('node:child_process');
const {chromium}=require('playwright');
const base=process.env.PHASE2_BASE,out=process.env.PHASE2_OUTPUT,web=process.env.PHASE2_PROJECT_WEB,dev=process.env.PHASE4_DEVELOPMENT_PROJECT,app=process.env.PHASE9_APP,job=process.env.PHASE9_JOB;
const fixture=JSON.parse(fs.readFileSync(process.env.PHASE2_FIXTURE));const auth=`Basic ${Buffer.from(`${fixture.user}:${fixture.password}`).toString('base64')}`;
const framework=path.resolve(__dirname,'../../../framework'),plugin=path.resolve(__dirname,'../..'),root=path.resolve(__dirname,'../../..');let assertions=0;
const KEY='/web/chain-key/trusted.key',CH='/web/chain',hostCh=path.join(web,'chain');
const failures=[];
// A failed check is recorded and the run CONTINUES, so one run reports every independent failure; the run still fails at the end. (Hard errors still stop it.)
function check(v,n){if(v){assertions++;console.log('CHAIN PASS: '+n);}else{failures.push(n);console.log('CHAIN FAIL: '+n);}}
async function http(route,method='GET',data,status=200){const r=await fetch(base+'/?rest_route='+route,{method,headers:{Authorization:auth,'Content-Type':'application/json'},...(data?{body:JSON.stringify(data)}:{})});const body=await r.json();if(status)assert.ok([status,201].includes(r.status)&&(r.status!==201||method==='POST'),route+' '+JSON.stringify(body).slice(0,600));return {status:r.status,body};}
const api=async(route,method,data)=>(await http(route,method,data)).body;
const save=(name,data)=>{const file=path.join(out,name);fs.writeFileSync(file,typeof data==='string'?data:JSON.stringify(data,null,2)+'\n');return file;};
const sha=file=>crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
const dx=(args,opts={})=>{const r=spawnSync('docker',['exec',...(opts.user?['-u',opts.user]:[]),app,...args],{encoding:'utf8',maxBuffer:64*1024*1024});return {status:r.status,stdout:r.stdout,stderr:r.stderr};};
const log=(name,r)=>{save(name+'.log','$ docker exec '+app+' '+'\n'+'exit='+r.status+'\n--- stdout\n'+r.stdout+'\n--- stderr\n'+r.stderr);return r;};
const producerArgs=(extra=[])=>['php','/plugin/tools/handoff/produce-build-record.php','--synthetic-only','--record-id','chain-1','--key-file',KEY,'--analysis',CH+'/art/analysis.json','--tree',CH+'/art/tree.json','--build-result',CH+'/art/build-result.json','--artifact-root',CH+'/art','--build-log',CH+'/art/build.log','--evidence-root',CH+'/evidence','--catalogue',CH+'/fresh/catalogue.json','--snapshot',CH+'/fresh/snapshot.json','--roots',CH+'/fresh/roots.json',...checkKinds.flatMap(k=>['--check',CH+'/art/check-'+k+'.json']),'--wp-load','/web/wp-load.php','--expected-root','/web','--job-id',job,...extra];
const checkKinds=['render','accessibility','visual','performance'];
const NOTICE={block:'acf/design-notice',data:{notice_label:'Show details',notice_details:'Synthetic acceptance detail text',notice_tone:'amber'}};
const TREE={blocks:[NOTICE]};
const {pngDiff}=require('./png-diff.cjs');
(async()=>{
 check(Boolean(dev)&&!dev.includes('/Local Sites/'),'development source is a separately provisioned private tree');
 for(const d of ['art','evidence','fresh'])fs.mkdirSync(path.join(hostCh,d),{recursive:true});
 const versions={node:process.version,php:dx(['php','-r','echo PHP_VERSION;']).stdout,docker:spawnSync('docker',['--version'],{encoding:'utf8'}).stdout.trim(),playwright:require('playwright/package.json').version};save('chain-versions.json',versions);
 // ---- S1 target pages, prepare
 const content0='<!-- wp:paragraph --><p>Old</p><!-- /wp:paragraph -->';
 const target=(await api('/wp/v2/pages','POST',{title:'Handoff chain target',status:'draft',content:content0})).id;
 const other=(await api('/wp/v2/pages','POST',{title:'Handoff chain other page',status:'draft',content:content0})).id;
 const prepareInput={scope:'section',target_text:'notice',post_id:target,sections:[{index:0,intent:'An accessible notice with expandable details'}],selected_patterns:[]};
 const prepared=await api('/taipb/v1/handoff/prepare','POST',prepareInput);
 check(prepared.catalogue_source==='sealed-effective-catalogue'&&prepared.requires_development===true&&prepared.workflow.pending===true,'prepare derives a development-required handoff from the effective sealed catalogue and records server state');
 const {workflow,...analysis}=prepared;save('chain-analysis.json',analysis);fs.writeFileSync(path.join(hostCh,'art/analysis.json'),JSON.stringify(analysis));
 let state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending&&!state.approved,'the pending record exists server-side and is unapproved');
 // control: omission cannot bypass the pending gate (an existing block, so only the gate can refuse it)
 const existingTree={blocks:[{block:'acf/section',children:[]}]};
 let r=await http('/taipb/v1/assemble','POST',{block_tree:existingTree,post_id:target},null);check(r.status===409&&/Development is pending/.test(JSON.stringify(r.body)),'omitting developer_result before development is refused by the server record');
 // ---- S2 REAL production build of the developed component, after the handoff exists
 const reuse=process.env.CHAIN_DEBUG_REUSE_BUILD==='1';save('chain-run-mode.json',{debug_reuse_build:reuse,evidence_run:!reuse,note:reuse?'DEBUG RUN: the build was NOT run after the handoff was prepared; this run is not evidence for D.':'full run: the build ran after the handoff was prepared'});
 let build={status:0,stdout:'',stderr:''};
 if(!reuse){build=spawnSync('python3',[path.join(plugin,'tests/isolated/build-development.py')],{encoding:'utf8',maxBuffer:64*1024*1024,timeout:900000,env:{...process.env,TIMBERLAND_ICON_SCAN:process.env.PHASE_CHAIN_SCAN}});
 save('chain-build.stdout',build.stdout||'');save('chain-build.stderr',build.stderr||'');assert.equal(build.status,0,(build.stdout||'')+(build.stderr||''));}

 const receipt=JSON.parse(fs.readFileSync(path.join(root,'evidence/build-network-control.json')));check(receipt.exit===0&&receipt.network==='none',reuse?'DEBUG ONLY: a previous run\'s build receipt is reused (not evidence)':'the real isolated production build ran after the handoff, offline, and exited 0');
 fs.copyFileSync(path.join(root,'evidence/build-network-control.json'),path.join(hostCh,'art/build-receipt.json'));fs.copyFileSync(path.join(root,'evidence/development-container-build.log'),path.join(hostCh,'art/build.log'));
 // ---- S3 stage the built component, register (manifest regeneration), capture the FRESH effective catalogue
 const child='wp-content/themes/natural-rose',parent='wp-content/themes/timberland-starter';
 for(const relative of [child+'/src/design-system/patterns/02-molecules/design-notice',child+'/src/design-system/patterns/03-organisms/collapse',child+'/src/templates/blocks/design-notice',child+'/src/acf-json/group_phase4_notice.json',child+'/dist',child+'/tests/icons',child+'/tests/safelist',parent+'/tests/icons',parent+'/tests/safelist',parent+'/src/manifests',parent+'/dist',parent+'/webpack.config.mjs',child+'/webpack.config.mjs']){
  const source=path.join(dev,relative),dest=path.join(web,relative);assert.ok(fs.existsSync(source),source);fs.cpSync(source,dest,{recursive:true,force:true});
 }
 fs.cpSync(path.join(dev,child,'dist'),path.join(hostCh,'art/dist'),{recursive:true,force:true});
 const seeded=await api('/phase4-fixture/v1/seed','POST',{});check(seeded.field_key_map.notice_label==='field_phase4_notice_label','the developed block is registered with its real ACF fields');
 const cap=log('chain-capture',dx(['php','/plugin/tools/handoff/capture-effective.php','--wp-load','/web/wp-load.php','--expected-root','/web','--job-id',job,'--key-file',KEY,'--post-id',String(target),'--out-dir',CH+'/fresh']));
 assert.equal(cap.status,0,cap.stderr);const fresh=JSON.parse(fs.readFileSync(path.join(hostCh,'fresh/catalogue.json')));
 check(fresh.fingerprint!==analysis.catalogue_fingerprint&&Object.keys(fresh).includes('fingerprint'),'the fresh effective catalogue differs from the one the handoff recorded');
 const CAND='block:acf/design-notice';
 const desc=log('chain-describe-build',dx(['php','/plugin/tools/handoff/describe-build.php','--artifact-root',CH+'/art','--outputs','dist','--build-log',CH+'/art/build.log','--receipt',CH+'/art/build-receipt.json','--analysis',CH+'/art/analysis.json','--catalogue',CH+'/fresh/catalogue.json','--candidate',CAND,'--output',CH+'/art/build-result.json']));
 assert.equal(desc.status,0,desc.stderr);const buildResult=JSON.parse(fs.readFileSync(path.join(hostCh,'art/build-result.json')));check(buildResult.outputs.length>0&&buildResult.exit_code===0,'build result is derived from the actual built files, log and receipt');
 // ---- S4 REAL checks against the exact tree, rendered on a scratch page through the same assemble path
 fs.writeFileSync(path.join(hostCh,'art/tree.json'),JSON.stringify(TREE));
 const treeSha=dx(['php','-r',"define('ABSPATH','/tmp/x/');require '/plugin/vendor/autoload.php';echo TimberlandAIPageBuilder\\HandoffWorkflow::tree_sha256(json_decode(file_get_contents('"+CH+"/art/tree.json'),true));"]).stdout.trim();check(/^[a-f0-9]{64}$/.test(treeSha),'tree identity computed by the real implementation');
 const scratch=(await api('/wp/v2/pages','POST',{title:'Handoff chain check scratch',status:'draft',content:content0})).id;
 const asmScratch=await api('/taipb/v1/assemble','POST',{block_tree:TREE,post_id:scratch});check(asmScratch.validation.valid===true,'the tree assembles to valid markup for a page with no pending handoff');
 await api('/wp/v2/pages/'+scratch,'POST',{content:asmScratch.markup,status:'publish'});
 const scratchState=await api('/phase4-fixture/v1/handoff-state&post_id='+scratch);check(scratchState.generation&&scratchState.generation.receipt===asmScratch.generation.id,'the scratch page save enrolled its receipt (queue entry for the real specs)');
 const {beginCheck}=await import('../../../framework/tests/visual/wp-queue.mjs');
 const inputs=()=>api('/phase2-fixture/v1/inputs');
 for(const id of [...Object.values(fixture.pages),seeded.id,scratch]){let before=await inputs();for(let warm=0;warm<4;warm++){const t=await beginCheck(base,auth,id),b0=await chromium.launch({headless:true,proxy:{server:base,bypass:'<-loopback>'},executablePath:process.env.PHASE2_BROWSER_EXECUTABLE}),c=await b0.newContext();await c.addCookies([t.cookie]);const p=await c.newPage();await p.goto(base+t.path);await p.waitForLoadState('networkidle');await b0.close();const after=await inputs();if(JSON.stringify(before)===JSON.stringify(after))break;assert.ok(warm<3,'render inputs converge');before=after;}}
 const themeConfig=require(path.resolve(__dirname,'../../../project-cache/wp-content/themes/natural-rose/tests/visual.config.js'));const config=path.join(out,'chain-visual.config.cjs');
 fs.writeFileSync(config,`const {createVisualConfig}=require(${JSON.stringify(path.join(framework,'tests/visual/config.js'))});module.exports=createVisualConfig(${JSON.stringify({baseUrl:base,targets:themeConfig.targets,loadOrder:themeConfig.loadOrder,baselineDir:path.join(out,'unused-baselines')})});`);
 const queue=spawnSync(process.execPath,[path.join(framework,'tests/visual/run-generated.mjs'),'--queue','--limit','10','--json'],{cwd:framework,encoding:'utf8',maxBuffer:16*1024*1024,timeout:600000,env:{...process.env,TIMBERLAND_VISUAL_CONFIG:config,WP_AUTH_USER:fixture.user,WP_AUTH_APP_PASSWORD:fixture.password,TAIPB_CHROMIUM_EXECUTABLE:process.env.PHASE2_BROWSER_EXECUTABLE,TAIPB_ISOLATED_PROXY:base,TAIPB_ISOLATED_EVIDENCE_DIR:path.join(out,'playwright')}});
 save('chain-queue.stdout',queue.stdout||'');save('chain-queue.stderr',queue.stderr||'');assert.equal(queue.status,0,(queue.stdout||'')+(queue.stderr||''));
 const row=JSON.parse(queue.stdout).results.find(x=>x.id===scratch);assert.ok(row&&row.ok&&row.rows.length===6&&row.rows.every(s=>s.ran>0&&s.failed===0),'the six real specs passed on the scratch page');
 const specs=Object.fromEntries(row.rows.map(s=>[s.spec,s]));check(Object.keys(specs).length===6,'six real specs executed on the exact assembled tree');
 // visual: real screenshots at three viewports; the component must be non-blank, not overflowing and byte-stable across two captures. This is NOT a design comparison.
 const shots=path.join(hostCh,'evidence/visual');fs.mkdirSync(shots,{recursive:true});const visual=[];
 const browser=await chromium.launch({headless:true,proxy:{server:base,bypass:'<-loopback>'},executablePath:process.env.PHASE2_BROWSER_EXECUTABLE});
 try{
  for(const [name,width] of [['mobile',375],['tablet',768],['desktop',1280]]){
   // Up to 6 captures. The page above the component has a known, pre-existing intermittent header layout flip (documented site finding), so a flip is
   // RECORDED (layout_flip_observed) rather than hidden; stability requires at least two captures with an identical box that pixel-agree within tolerance.
   const caps=[];for(let i=0;i<6;i++){const ctx=await browser.newContext({viewport:{width,height:900},deviceScaleFactor:1,reducedMotion:'reduce'});const page=await ctx.newPage();await page.goto(base+'/?page_id='+scratch);await page.waitForLoadState('networkidle');await page.evaluate(()=>document.fonts.ready);
    const comp=page.locator('[data-pattern="timberland/design-notice"]');await comp.waitFor();let box=await comp.boundingBox(),still=0;for(let k=0;k<40&&still<5;k++){await page.waitForTimeout(100);const next=await comp.boundingBox();still=JSON.stringify(next)===JSON.stringify(box)?still+1:0;box=next;}
    const overflow=await page.evaluate(()=>document.documentElement.scrollWidth>window.innerWidth);
    await page.evaluate(()=>window.scrollTo(0,0));await page.waitForTimeout(100);box=await comp.boundingBox();const x0=Math.floor(box.x),y0=Math.floor(box.y),clip={x:x0,y:y0,width:Math.ceil(box.x+box.width)-x0,height:Math.ceil(box.y+box.height)-y0};const png=await page.screenshot({clip,fullPage:true,animations:'disabled'});
    caps.push({png,box,overflow,layout_settled:still>=5});await ctx.close();
    if(caps.length>=2&&caps.some((c,i)=>i<caps.length-1&&JSON.stringify(c.box)===JSON.stringify(caps[caps.length-1].box)))break;}
   const last=caps[caps.length-1],partner=caps.slice(0,-1).find(c=>JSON.stringify(c.box)===JSON.stringify(last.box))||caps[0];
   const hashes=[partner,last].map(c=>crypto.createHash('sha256').update(c.png).digest('hex'));const file=path.join(shots,name+'.png');fs.writeFileSync(file,partner.png);fs.writeFileSync(path.join(shots,name+'-second.png'),last.png);
   caps.forEach((c,i)=>fs.writeFileSync(path.join(shots,name+'-attempt'+i+'.png'),c.png));
   const distinctBytes=new Set(partner.png).size;const diff=partner===last?{same_size:false,differing:Infinity,max_delta:255,fraction:1}:pngDiff(partner.png,last.png);
   visual.push({diff,attempts:caps.length,layout_flip_observed:new Set(caps.map(c=>JSON.stringify(c.box))).size>1,captures:caps.map(c=>({box:c.box,settled:c.layout_settled,overflow:c.overflow,sha256:crypto.createHash('sha256').update(c.png).digest('hex')})),viewport:name,width,box:partner.box,overflow:caps.some(c=>c.overflow),sha256:hashes[0],stable:partner!==last&&diff.same_size&&diff.max_delta<=8,byte_identical:hashes[0]===hashes[1],distinct_byte_values:distinctBytes});
  }
 }finally{await browser.close();}
 save('chain-visual.json',visual);fs.cpSync(shots,path.join(out,'chain-visual-evidence'),{recursive:true});fs.writeFileSync(path.join(shots,'metrics.json'),JSON.stringify({note:'Smoke check only: non-blank, no horizontal overflow, two captures of the settled layout agree to within 8/255 per channel (observed rasteriser noise: 1/255 on a few bytes at mobile, up to 5/255 over ~11% of bytes at desktop). It is not a comparison with a design reference.',visual},null,1));
 check(visual.every(v=>v.stable&&!v.overflow&&v.captures.every(c=>c.settled)&&v.box.width>0&&v.box.height>0&&v.distinct_byte_values>64),'component screenshots are non-blank, within the viewport and stable (bounded rasteriser tolerance) at three widths (smoke, not design approval)');
 // evidence files per kind, bound to exact bytes
 const writeEvidence=(kind,files)=>{const dir=path.join(hostCh,'evidence',kind);fs.mkdirSync(dir,{recursive:true});return files.map(([name,data])=>{fs.writeFileSync(path.join(dir,name),data);return {file:kind+'/'+name,sha256:crypto.createHash('sha256').update(data).digest('hex')};});};
 const specEvidence=(names)=>[['specs.json',JSON.stringify({page_id:scratch,path:row.path,markup_sha256:crypto.createHash('sha256').update(asmScratch.markup).digest('hex'),specs:names.map(n=>specs[n]),runner:'framework/tests/visual/run-generated.mjs --queue'},null,1)]];
 const kindEvidence={
  render:writeEvidence('render',[...specEvidence(['canary.spec.js','load-order.spec.js','css-complement.spec.js','generated-media.spec.js']),['component-render.html',await (await fetch(base+'/?page_id='+scratch)).text()]]),
  accessibility:writeEvidence('accessibility',specEvidence(['accessibility.spec.js'])),
  performance:writeEvidence('performance',specEvidence(['css-budget.spec.js'])),
  visual:['mobile','tablet','desktop'].flatMap(n=>[n+'.png',n+'-second.png']).map(n=>({file:'visual/'+n,sha256:sha(path.join(shots,n))})).concat([{file:'visual/metrics.json',sha256:sha(path.join(shots,'metrics.json'))}]),
 };
 const needed={render:['canary.spec.js','load-order.spec.js','css-complement.spec.js','generated-media.spec.js'],accessibility:['accessibility.spec.js'],performance:['css-budget.spec.js']};
 for(const kind of checkKinds){
  const status=(kind==='visual'?visual.every(v=>v.stable&&!v.overflow):needed[kind].every(n=>specs[n]&&specs[n].ran>0&&specs[n].failed===0))?'passed':'failed';
  fs.writeFileSync(path.join(hostCh,'art/check-'+kind+'.json'),JSON.stringify({version:'taipb-check-result/1',kind,status,subject:{build_sha256:buildResult.build_sha256,tree_sha256:treeSha,scope_sha256:analysis.content_fingerprint,analysis_sha256:analysis.analysis_sha256,catalogue_fingerprint:fresh.fingerprint,target_post_id:target,candidates:[CAND]},evidence:kindEvidence[kind]},null,1));
 }
 check(checkKinds.every(k=>JSON.parse(fs.readFileSync(path.join(hostCh,'art/check-'+k+'.json'))).status==='passed'),'all four check results come from executed tools and passed');
 // ---- S5 controls on the PRODUCER before the positive run (all run in the container against the provisioned root)
 let bad=log('chain-producer-wrong-job',dx(producerArgs().map((x,i,a)=>a[i-1]==='--job-id'?'p2-someotherjob0000':x)));check(bad.status===1&&/different job/.test(bad.stderr),'producer refuses a wrong job identity before loading WordPress');
 fs.mkdirSync(path.join(web,'fake-root'),{recursive:true});fs.writeFileSync(path.join(web,'fake-root/wp-load.php'),"<?php file_put_contents('/web/fake-root/MARKER','executed');define('ABSPATH','/web/fake-root/');");
 bad=log('chain-producer-fake-loader',dx(producerArgs().map((x,i,a)=>a[i-1]==='--wp-load'?'/web/fake-root/wp-load.php':a[i-1]==='--expected-root'?'/web/fake-root':x)));check(bad.status===1&&/not provisioned/.test(bad.stderr)&&!fs.existsSync(path.join(web,'fake-root/MARKER')),'an unprovisioned fake loader is refused before its side effect runs');
 state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);
 // ---- S6 the REAL producer, authenticated record persisted to the options table
 const prod=log('chain-producer',dx(producerArgs()));assert.equal(prod.status,0,prod.stderr);const summary=JSON.parse(prod.stdout);
 check(summary.status==='passed'&&summary.registered.includes(CAND)&&summary.tree_sha256===treeSha,'the real producer CLI wrote an authenticated passed record bound to the tree and candidate');
 const manifest={version:'taipb-developer-result/1',analysis_sha256:analysis.analysis_sha256,previous_catalogue_fingerprint:analysis.catalogue_fingerprint,fresh_catalogue_fingerprint:summary.fresh_catalogue_fingerprint,build_record_id:summary.record_id,registered:summary.registered,checks:summary.checks};save('chain-developer-result.json',manifest);
 // ---- S7 application controls, then the positive path
 r=await http('/taipb/v1/assemble','POST',{block_tree:TREE,post_id:target},null);check(r.status===409,'omitted developer_result is still refused after the record exists');
 r=await http('/taipb/v1/assemble','POST',{block_tree:TREE,post_id:target,developer_result:{...manifest,build_record_id:'chain-forged'}},null);check(r.status===409&&/trusted build record/.test(JSON.stringify(r.body)),'a manifest naming a record that does not exist is refused');
 r=await http('/taipb/v1/assemble','POST',{block_tree:{blocks:[{...NOTICE,data:{...NOTICE.data,notice_label:'Another tree'}}]},post_id:target,developer_result:manifest},null);check(r.status===409&&/different block tree/.test(JSON.stringify(r.body)),'a result for one tree cannot approve another');
 await api('/wp/v2/pages/'+target,'POST',{content:content0+'<!-- edited -->'});
 r=await http('/taipb/v1/assemble','POST',{block_tree:TREE,post_id:target,developer_result:manifest},null);check(r.status===409&&/stale|changed/.test(JSON.stringify(r.body)),'stale page content refuses a valid result');
 await api('/wp/v2/pages/'+target,'POST',{content:content0});state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);
 const approved=await http('/taipb/v1/assemble','POST',{block_tree:TREE,post_id:target,developer_result:manifest});assert.equal(approved.status,200);
 check(approved.body.validation.valid===true&&approved.body.markup===asmScratch.markup,'approved assemble yields the exact markup the real checks ran against');
 state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending&&state.approved,'offering approved markup retains the unresolved handoff');
 const receipt1=approved.body.generation.id;
 // revalidation on each use: omitted result passes while the dependency holds, refuses after the trusted record is removed, passes again once restored
 r=await http('/taipb/v1/assemble','POST',{block_tree:TREE,post_id:target},null);check(r.status===200,'with the dependencies intact, a later assemble without developer_result is permitted by the revalidated approval');const receipt2=r.body.generation.id,operationReceipts=[receipt1,receipt2];
 await api('/phase4-fixture/v1/records','POST',{op:'drop'});
 r=await http('/taipb/v1/assemble','POST',{block_tree:TREE,post_id:target},null);check(r.status===409&&/trusted build record/.test(JSON.stringify(r.body)),'removing the trusted record revokes the cached approval natively');
 await api('/phase4-fixture/v1/records','POST',{op:'restore'});
 // acknowledgement before any save, and a wrong-target acknowledgement, cannot complete it
 r=await http('/taipb/v1/generation/applied','POST',{post_id:target,receipt:receipt1},null);state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending,'an acknowledgement before the content is persisted does not complete the handoff');
 await api('/wp/v2/pages/'+other,'POST',{content:approved.body.markup});r=await http('/taipb/v1/generation/applied','POST',{post_id:other,receipt:receipt1},null);state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending&&!(await api('/phase4-fixture/v1/handoff-state&post_id='+other)).generation,'a wrong-target acknowledgement cannot complete it, even with the content saved on that page');
 // the supported save path, then completion
 await api('/wp/v2/pages/'+target,'POST',{content:approved.body.markup,status:'publish'});
 state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);save('chain-state-after-save.json',{state,receipt1});check(!state.pending&&state.generation&&operationReceipts.includes(state.generation.receipt),'verified persisted content completed the handoff and recorded the receipt');
 r=await http('/taipb/v1/generation/applied','POST',{post_id:target,receipt:receipt1},null);const replay=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(!replay.pending&&JSON.stringify(replay.generation)===JSON.stringify(state.generation),'replaying the acknowledgement changes nothing');
 r=await http('/taipb/v1/generation/applied','POST',{post_id:other,receipt:receipt1},null);check(!(await api('/phase4-fixture/v1/handoff-state&post_id='+other)).generation,'a replay against another page is rejected');
 // rendered output of the page the chain applied
 const html=await (await fetch(base+'/?page_id='+target)).text();save('chain-target-render.html',html);
 check(html.includes('data-pattern="timberland/design-notice"')&&html.includes('Show details'),'the persisted page renders the developed component with the intended field value');
 check(assertions>0,'native handoff chain complete: '+assertions+' assertions');
 console.log('CHAIN TOTAL: '+assertions+' passed, '+failures.length+' failed');
 if(failures.length){console.error('CHAIN FAILURES:\n- '+failures.join('\n- '));process.exit(1);}
})().catch(e=>{console.error(e&&e.stack||e);process.exit(1);});
