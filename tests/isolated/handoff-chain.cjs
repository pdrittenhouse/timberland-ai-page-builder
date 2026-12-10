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
const producerArgs=(extra=[],sfx='')=>['php','/plugin/tools/handoff/produce-build-record.php','--synthetic-only','--record-id',sfx?'chain-swap':'chain-1','--key-file',KEY,'--analysis',CH+'/art/analysis'+sfx+'.json','--tree',CH+'/art/tree.json','--build-result',CH+'/art/build-result'+sfx+'.json','--artifact-root',CH+'/art','--build-log',CH+'/art/build.log','--evidence-root',CH+'/evidence','--catalogue',CH+'/fresh'+sfx+'/catalogue.json','--snapshot',CH+'/fresh'+sfx+'/snapshot.json','--roots',CH+'/fresh'+sfx+'/roots.json',...checkKinds.flatMap(k=>['--check',CH+'/art/check-'+k+sfx+'.json']),'--wp-load','/web/wp-load.php','--expected-root','/web','--job-id',job,...extra];
const checkKinds=['render','accessibility','visual','performance'];
const NOTICE={block:'acf/design-notice',data:{notice_label:'Show details',notice_details:'Synthetic acceptance detail text',notice_tone:'amber'}};
const TREE={blocks:[NOTICE]};
const TREE2={blocks:[{block:'acf/design-notice',data:{...NOTICE.data,notice_label:'Show more details',notice_tone:'emerald'}}]};
const {pngDiff}=require('./png-diff.cjs');
(async()=>{
 check(Boolean(dev)&&!dev.includes('/Local Sites/'),'development source is a separately provisioned private tree');
 for(const d of ['art','evidence','fresh','fresh-swap'])fs.mkdirSync(path.join(hostCh,d),{recursive:true});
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
 // A second page with its own notice handoff, used only for the replaced/cancelled-handoff controls (S9). Its analysis is derived by the same prepare path.
 const swap=(await api('/wp/v2/pages','POST',{title:'Handoff chain swap target',status:'draft',content:content0})).id;
 const preparedSwap=await api('/taipb/v1/handoff/prepare','POST',{...prepareInput,post_id:swap});
 const {workflow:workflowSwap,...analysisSwap}=preparedSwap;fs.writeFileSync(path.join(hostCh,'art/analysis-swap.json'),JSON.stringify(analysisSwap));
 check(preparedSwap.workflow.pending===true&&preparedSwap.requires_development===true&&preparedSwap.workflow.id!==prepared.workflow.id,'the second page has its own pending development handoff');
 // control: omission cannot bypass the pending gate (an existing block, so only the gate can refuse it)
 const existingTree={blocks:[{block:'acf/section',children:[]}]};
 let r=await http('/taipb/v1/assemble','POST',{block_tree:existingTree,post_id:target},null);check(r.status===409&&/Development is pending/.test(JSON.stringify(r.body)),'omitting developer_result before development is refused by the server record');
 // ---- S2 REAL production build of the developed component, after the handoff exists
 const reuse=process.env.CHAIN_DEBUG_REUSE_BUILD==='1';save('chain-run-mode.json',{debug_reuse_build:reuse,evidence_run:!reuse,note:reuse?'DEBUG RUN: the build was NOT run after the handoff was prepared; this run is not evidence for D.':'full run: the build ran after the handoff was prepared'});
 let build={status:0,stdout:'',stderr:''};
 if(!reuse){build=await require('./build-budget.cjs').runBuild(path.join(plugin,'tests/isolated/build-development.py'),{...process.env,TIMBERLAND_ICON_SCAN:process.env.PHASE_CHAIN_SCAN},{maxBuffer:64*1024*1024});
 save('chain-build.stdout',build.stdout||'');save('chain-build.stderr',build.stderr||'');require('./build-budget.cjs').assertBuild(build,'chain build');}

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
 const capSwap=log('chain-capture-swap',dx(['php','/plugin/tools/handoff/capture-effective.php','--wp-load','/web/wp-load.php','--expected-root','/web','--job-id',job,'--key-file',KEY,'--post-id',String(swap),'--out-dir',CH+'/fresh-swap']));assert.equal(capSwap.status,0,capSwap.stderr);
 const freshSwap=JSON.parse(fs.readFileSync(path.join(hostCh,'fresh-swap/catalogue.json')));
 const descSwap=log('chain-describe-build-swap',dx(['php','/plugin/tools/handoff/describe-build.php','--artifact-root',CH+'/art','--outputs','dist','--build-log',CH+'/art/build.log','--receipt',CH+'/art/build-receipt.json','--analysis',CH+'/art/analysis-swap.json','--catalogue',CH+'/fresh-swap/catalogue.json','--candidate',CAND,'--output',CH+'/art/build-result-swap.json']));assert.equal(descSwap.status,0,descSwap.stderr);
 const buildResultSwap=JSON.parse(fs.readFileSync(path.join(hostCh,'art/build-result-swap.json')));
 // ---- S4 REAL checks against the exact tree, rendered on a scratch page through the same assemble path
const realChecks=async(TR,sfx)=>{
 fs.writeFileSync(path.join(hostCh,'art/tree'+sfx+'.json'),JSON.stringify(TR));
 const treeSha=dx(['php','-r',"define('ABSPATH','/tmp/x/');require '/plugin/vendor/autoload.php';echo TimberlandAIPageBuilder\\HandoffWorkflow::tree_sha256(json_decode(file_get_contents('"+CH+"/art/tree"+sfx+".json'),true));"]).stdout.trim();check(/^[a-f0-9]{64}$/.test(treeSha),'tree identity computed by the real implementation');
 const scratch=(await api('/wp/v2/pages','POST',{title:'Handoff chain check scratch'+sfx,status:'draft',content:content0})).id;
 const asmScratch=await api('/taipb/v1/assemble','POST',{block_tree:TR,post_id:scratch});check(asmScratch.validation.valid===true,'the tree assembles to valid markup for a page with no pending handoff');
 await api('/wp/v2/pages/'+scratch,'POST',{content:asmScratch.markup,status:'publish'});
 const scratchState=await api('/phase4-fixture/v1/handoff-state&post_id='+scratch);check(scratchState.generation&&scratchState.generation.receipt===asmScratch.generation.id,'the scratch page save enrolled its receipt (queue entry for the real specs)');
 const {beginCheck}=await import('../../../framework/tests/visual/wp-queue.mjs');
 const inputs=()=>api('/phase2-fixture/v1/inputs');
 for(const id of (sfx?[scratch]:[...Object.values(fixture.pages),seeded.id,scratch])){let before=await inputs();for(let warm=0;warm<4;warm++){const t=await beginCheck(base,auth,id),b0=await chromium.launch({headless:true,proxy:{server:base,bypass:'<-loopback>'},executablePath:process.env.PHASE2_BROWSER_EXECUTABLE}),c=await b0.newContext();await c.addCookies([t.cookie]);const p=await c.newPage();await p.goto(base+t.path);await p.waitForLoadState('networkidle');await b0.close();const after=await inputs();if(JSON.stringify(before)===JSON.stringify(after))break;assert.ok(warm<3,'render inputs converge');before=after;}}
 const themeConfig=require(path.resolve(__dirname,'../../../project-cache/wp-content/themes/natural-rose/tests/visual.config.js'));const config=path.join(out,'chain-visual'+sfx+'.config.cjs');
 fs.writeFileSync(config,`const {createVisualConfig}=require(${JSON.stringify(path.join(framework,'tests/visual/config.js'))});module.exports=createVisualConfig(${JSON.stringify({baseUrl:base,targets:themeConfig.targets,loadOrder:themeConfig.loadOrder,baselineDir:path.join(out,'unused-baselines')})});`);
 const queue=spawnSync(process.execPath,[path.join(framework,'tests/visual/run-generated.mjs'),'--queue','--limit','10','--json'],{cwd:framework,encoding:'utf8',maxBuffer:16*1024*1024,timeout:600000,env:{...process.env,TIMBERLAND_VISUAL_CONFIG:config,WP_AUTH_USER:fixture.user,WP_AUTH_APP_PASSWORD:fixture.password,TAIPB_CHROMIUM_EXECUTABLE:process.env.PHASE2_BROWSER_EXECUTABLE,TAIPB_ISOLATED_PROXY:base,TAIPB_ISOLATED_EVIDENCE_DIR:path.join(out,'playwright')}});
 save('chain-queue'+sfx+'.stdout',queue.stdout||'');save('chain-queue'+sfx+'.stderr',queue.stderr||'');assert.equal(queue.status,0,(queue.stdout||'')+(queue.stderr||''));
 const row=JSON.parse(queue.stdout).results.find(x=>x.id===scratch);assert.ok(row&&row.ok&&row.rows.length===6&&row.rows.every(s=>s.ran>0&&s.failed===0),'the six real specs passed on the scratch page');
 const specs=Object.fromEntries(row.rows.map(s=>[s.spec,s]));check(Object.keys(specs).length===6,'six real specs executed on the exact assembled tree');
 // visual: real screenshots at three viewports; the component must be non-blank, not overflowing and byte-stable across two captures. This is NOT a design comparison.
 const shots=path.join(hostCh,'evidence'+sfx+'/visual');fs.mkdirSync(shots,{recursive:true});const visual=[];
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
 save('chain-visual'+sfx+'.json',visual);fs.cpSync(shots,path.join(out,'chain-visual-evidence'+sfx),{recursive:true});fs.writeFileSync(path.join(shots,'metrics.json'),JSON.stringify({note:'Smoke check only: non-blank, no horizontal overflow, two captures of the settled layout agree to within 8/255 per channel (observed rasteriser noise: 1/255 on a few bytes at mobile, up to 5/255 over ~11% of bytes at desktop). It is not a comparison with a design reference.',visual},null,1));
 check(visual.every(v=>v.stable&&!v.overflow&&v.captures.every(c=>c.settled)&&v.box.width>0&&v.box.height>0&&v.distinct_byte_values>64),'component screenshots are non-blank, within the viewport and stable (bounded rasteriser tolerance) at three widths (smoke, not design approval)');
 // evidence files per kind, bound to exact bytes
 const writeEvidence=(kind,files)=>{const dir=path.join(hostCh,'evidence'+sfx,kind);fs.mkdirSync(dir,{recursive:true});return files.map(([name,data])=>{fs.writeFileSync(path.join(dir,name),data);return {file:kind+'/'+name,sha256:crypto.createHash('sha256').update(data).digest('hex')};});};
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
  fs.writeFileSync(path.join(hostCh,'art/check-'+kind+sfx+'.json'),JSON.stringify({version:'taipb-check-result/1',kind,status,subject:{build_sha256:buildResult.build_sha256,tree_sha256:treeSha,scope_sha256:analysis.content_fingerprint,analysis_sha256:analysis.analysis_sha256,catalogue_fingerprint:fresh.fingerprint,target_post_id:target,candidates:[CAND]},evidence:kindEvidence[kind]},null,1));
 }
 check(checkKinds.every(k=>JSON.parse(fs.readFileSync(path.join(hostCh,'art/check-'+k+'.json'))).status==='passed'),'all four check results come from executed tools and passed');
return {treeSha,asmScratch};};
const {treeSha,asmScratch}=await realChecks(TREE,'');
const t2=await realChecks(TREE2,'-t2'); // the SAME real checks, executed against a different tree (a second, distinct approvable offer for the replaced-handoff controls)
 // The same executed checks, bound to the swap page's own analysis (the evidence is about the tree and the build; only the subject binding names the page).
 for(const kind of checkKinds){const c=JSON.parse(fs.readFileSync(path.join(hostCh,'art/check-'+kind+'.json')));c.subject={...c.subject,build_sha256:buildResultSwap.build_sha256,scope_sha256:analysisSwap.content_fingerprint,analysis_sha256:analysisSwap.analysis_sha256,catalogue_fingerprint:freshSwap.fingerprint,target_post_id:swap};fs.writeFileSync(path.join(hostCh,'art/check-'+kind+'-swap.json'),JSON.stringify(c,null,1));}
 // ---- S5 controls on the PRODUCER before the positive run (all run in the container against the provisioned root)
 let bad=log('chain-producer-wrong-job',dx(producerArgs().map((x,i,a)=>a[i-1]==='--job-id'?'p2-someotherjob0000':x)));check(bad.status===1&&/different job/.test(bad.stderr),'producer refuses a wrong job identity before loading WordPress');
 fs.mkdirSync(path.join(web,'fake-root'),{recursive:true});fs.writeFileSync(path.join(web,'fake-root/wp-load.php'),"<?php file_put_contents('/web/fake-root/MARKER','executed');define('ABSPATH','/web/fake-root/');");
 bad=log('chain-producer-fake-loader',dx(producerArgs().map((x,i,a)=>a[i-1]==='--wp-load'?'/web/fake-root/wp-load.php':a[i-1]==='--expected-root'?'/web/fake-root':x)));check(bad.status===1&&/not provisioned/.test(bad.stderr)&&!fs.existsSync(path.join(web,'fake-root/MARKER')),'an unprovisioned fake loader is refused before its side effect runs');
 state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);
 // ---- S6 the REAL producer, authenticated record persisted to the options table
 const prod=log('chain-producer',dx(producerArgs()));assert.equal(prod.status,0,prod.stderr);const summary=JSON.parse(prod.stdout);
 check(summary.status==='passed'&&summary.registered.includes(CAND)&&summary.tree_sha256===treeSha,'the real producer CLI wrote an authenticated passed record bound to the tree and candidate');
 const manifest={version:'taipb-developer-result/1',analysis_sha256:analysis.analysis_sha256,previous_catalogue_fingerprint:analysis.catalogue_fingerprint,fresh_catalogue_fingerprint:summary.fresh_catalogue_fingerprint,build_record_id:summary.record_id,registered:summary.registered,checks:summary.checks};save('chain-developer-result.json',manifest);
 const prodSwap=log('chain-producer-swap',dx(producerArgs([],'-swap')));assert.equal(prodSwap.status,0,prodSwap.stderr);const summarySwap=JSON.parse(prodSwap.stdout);
 const manifestSwap={version:'taipb-developer-result/1',analysis_sha256:analysisSwap.analysis_sha256,previous_catalogue_fingerprint:analysisSwap.catalogue_fingerprint,fresh_catalogue_fingerprint:summarySwap.fresh_catalogue_fingerprint,build_record_id:summarySwap.record_id,registered:summarySwap.registered,checks:summarySwap.checks};
 check(summarySwap.status==='passed'&&summarySwap.tree_sha256===treeSha,'the real producer also wrote an authenticated passed record for the second page');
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
 // ---- S8 the save boundary: a plugin-generated save is checked against the stored content BEFORE it is written (all saves below are real REST saves of the page)
 const raw=async id=>(await api('/wp/v2/pages/'+id+'&context=edit')).content.raw;
 const race=async mode=>api('/phase4-fixture/v1/race','POST',{mode});
 const generated=approved.body.markup,saveGenerated=()=>http('/wp/v2/pages/'+target,'POST',{content:generated,status:'publish'},null);
 const refusedWith=(res,pattern)=>res.status===409&&res.body.code==='taipb_stale_generated_save'&&pattern.test(res.body.message||'');
 check((await raw(target))===content0,'S8 baseline: the stored page is exactly the content the handoff was approved for');
 // B: a human edit after the offer, then the stale generated save from another editor session
 const human=content0+'<!-- human edit after the offer -->';
 await api('/wp/v2/pages/'+target,'POST',{content:human});
 check((await raw(target))===human,'F: a direct human WordPress edit while a handoff is pending is allowed and persists');
 r=await saveGenerated();
 check(refusedWith(r,/stale/),'B: the stale generated save is refused (409) before the write');
 check((await raw(target))===human&&(await api('/wp/v2/pages/'+target)).status==='draft','B: the human content is byte-identical afterwards and the page was not published');
 state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending&&state.approved&&!state.generation&&state.live_receipts.includes(receipt1)&&state.live_receipts.includes(receipt2),'B: the handoff stays unresolved and the receipts are not consumed by the refusal');
 r=await http('/taipb/v1/generation/applied','POST',{post_id:target,receipt:receipt1},null);state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(r.status===409&&state.pending&&!state.generation,'B: acknowledging the refused save cannot complete the handoff');
 // retry: the human reverts; the same receipts are still usable, so the page can again be the approved baseline
 await api('/wp/v2/pages/'+target,'POST',{content:content0});
 // C1: a human write lands AFTER the guard's unlocked pre-check and BEFORE its row lock (second database connection, deterministic seam)
 await race('before-lock');
 r=await saveGenerated();
 const racedResult=(await api('/phase4-fixture/v1/race-result')).result;
 check(racedResult&&racedResult.wrote===true,'C: the concurrent human write really happened inside the check/write window');
 check(refusedWith(r,/stale/),'C: the guarded save refuses because the content under the row lock is no longer the approved baseline');
 check((await raw(target))===content0+'<!-- raced human edit -->','C: no lost update: the concurrent human content is what is stored');
 state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending&&!state.generation,'C: the handoff is not completed by the refused save');
 await race('off');await api('/wp/v2/pages/'+target,'POST',{content:content0});
 // E: a dependency revoked between the offer and the save refuses the write; restoring it makes the SAME receipt usable again
 await api('/phase4-fixture/v1/records','POST',{op:'drop'});
 r=await saveGenerated();
 check(refusedWith(r,/trusted build record/)&&(await raw(target))===content0,'E: with the trusted record removed the generated save is refused and the page is untouched');
 state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending&&!state.generation&&state.live_receipts.includes(receipt1),'E: the handoff stays pending and the receipt is not consumed');
 await api('/phase4-fixture/v1/records','POST',{op:'restore'});
 // acknowledgement before any save, and a wrong-target acknowledgement, cannot complete it
 r=await http('/taipb/v1/generation/applied','POST',{post_id:target,receipt:receipt1},null);state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending,'an acknowledgement before the content is persisted does not complete the handoff');
 await api('/wp/v2/pages/'+other,'POST',{content:approved.body.markup});r=await http('/taipb/v1/generation/applied','POST',{post_id:other,receipt:receipt1},null);state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(state.pending&&!(await api('/phase4-fixture/v1/handoff-state&post_id='+other)).generation,'a wrong-target acknowledgement cannot complete it, even with the content saved on that page');
 // ---- S8b the transaction lifecycle of a guarded save: REAL SQL faults on REAL saves (the fixture rewrites the COMMIT / the post UPDATE statement into invalid SQL)
 const fault=async mode=>api('/phase4-fixture/v1/tx-fault','POST',{mode});
 const contentSha=c=>crypto.createHash('sha256').update(c).digest('hex');
 const intact=async(label)=>{const st=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check((await raw(target))===content0&&(await api('/wp/v2/pages/'+target)).status==='draft'&&st.pending&&st.approved&&!st.generation&&st.live_receipts.includes(receipt1),label+': page bytes unchanged and unpublished; handoff still pending and approved; no enrollment; the receipt is not consumed');};
 await fault('commit-false');r=await saveGenerated();const observed=(await api('/phase4-fixture/v1/tx-observed')).result;await fault('off');
 check(r.status===500&&r.body.code==='taipb_guarded_save_failed'&&r.body.data&&r.body.data.outcome==='not-saved'&&/NOT saved/.test(r.body.message||''),'C: a COMMIT that really returns false is reported as a FAILED save (HTTP 500 taipb_guarded_save_failed), never as success');
 await intact('C commit failure');
 check(observed&&observed.post_content_sha256===contentSha(content0)&&observed.generation_state_present===false&&observed.pending&&observed.approved&&observed.live_receipts.includes(receipt1),'C: inside the failing request itself the object caches were reconciled: the post, its generation state and the handoff are the rolled-back ones, not the uncommitted write');
 await fault('update-fail');r=await saveGenerated();await fault('off');
 check(r.status===500&&r.body.code!=='taipb_stale_generated_save'&&r.body.code!=='taipb_guarded_save_failed','C: a real SQL write failure after the row lock fails the request');
 const lockStart=Date.now();await api('/wp/v2/pages/'+target,'POST',{content:content0+'<!-- probe after the failed write -->'});check(Date.now()-lockStart<20000,'C: the failed request released the row lock (a human write lands at once)');
 await api('/wp/v2/pages/'+target,'POST',{content:content0});await intact('C SQL write failure');
 for(const mode of ['throw','commit-false']){
  r=await api('/phase4-fixture/v1/tx-outer','POST',{post_id:target,markup:generated,mode});
  check(r.inside&&r.inside.content_sha256_inside===contentSha(generated)&&r.inside.generation_state_inside===true,'C ('+mode+'): inside the owner transaction the guarded save joined it and completed its enrollment');
  check(mode==='throw'?/owner failure/.test(r.error||''):/Cannot commit edit/.test(r.error||''),'C ('+mode+'): the owner transaction failed ('+mode+') and said so');
  check(r.after.post_content_sha256===contentSha(content0)&&r.after.generation_state_present===false&&r.after.pending&&r.after.approved,'C ('+mode+'): after the owner rolled back, this request sees the rolled-back page, no enrollment and the pending approved handoff (caches reconciled)');
  await intact('C owner '+mode);
 }
 // the supported save path, then completion; a second connection probes the row lock from inside the check/write window
 await race('after-check');
 r=await saveGenerated();check(r.status===200,'A: the legitimate generated save through the REST save path succeeds');
 const lockProbe=(await api('/phase4-fixture/v1/race-result')).result;await race('off');
 check(lockProbe&&lockProbe.blocked===true&&lockProbe.errno===1205,'C: while the guarded save held the row, a concurrent writer could not write (InnoDB lock wait timeout)');
 check((await raw(target))===generated,'A: the generated markup persisted exactly');
 state=await api('/phase4-fixture/v1/handoff-state&post_id='+target);save('chain-state-after-save.json',{state,receipt1});check(!state.pending&&state.generation&&operationReceipts.includes(state.generation.receipt),'verified persisted content completed the handoff and recorded the receipt');
 check(state.generation.guarded_save&&state.generation.guarded_save.source_sha256===crypto.createHash('sha256').update(content0).digest('hex')&&state.generation.guarded_save.content_sha256===crypto.createHash('sha256').update(generated).digest('hex'),'A: completion rests on evidence of the guarded save (the content stored under the lock immediately before the write, and the content persisted)');
 r=await http('/taipb/v1/generation/applied','POST',{post_id:target,receipt:receipt1},null);const replay=await api('/phase4-fixture/v1/handoff-state&post_id='+target);check(!replay.pending&&JSON.stringify(replay.generation)===JSON.stringify(state.generation),'replaying the acknowledgement changes nothing');
 r=await http('/taipb/v1/generation/applied','POST',{post_id:other,receipt:receipt1},null);check(!(await api('/phase4-fixture/v1/handoff-state&post_id='+other)).generation,'a replay against another page is rejected');
 // ---- S9 replaced / cancelled handoffs: an OBSOLETE offer must not overwrite an intervening human edit (real REST saves)
 const asmSwap=await http('/taipb/v1/assemble','POST',{block_tree:TREE,post_id:swap,developer_result:manifestSwap});
 check(asmSwap.status===200&&asmSwap.body.markup===generated,'S9: the second page\'s handoff is approved through the real gate and offers the identical markup');
 const oldReceipt=asmSwap.body.generation.id,oldMarkup=asmSwap.body.markup,oldHandoff=(await api('/phase4-fixture/v1/handoff-state&post_id='+swap)).handoff_id;
 const replacement=await api('/taipb/v1/handoff/prepare','POST',{scope:'section',target_text:'globe',post_id:swap,sections:[{index:0,intent:'Holographic globe visualiser'}],selected_patterns:[]});
 check(replacement.workflow.pending===true&&replacement.workflow.id!==oldHandoff,'S9: a replacement handoff for the same page was prepared');
 const humanSwap=content0+'<!-- human edit after the replacement handoff was prepared -->';
 await api('/wp/v2/pages/'+swap,'POST',{content:humanSwap});
 r=await http('/wp/v2/pages/'+swap,'POST',{content:oldMarkup,status:'publish'},null);
 check(r.status===409&&r.body.code==='taipb_stale_generated_save'&&/no longer the pending one/.test(r.body.message||''),'A: the OLD offered markup saved after the replacement is refused (409) before the write');
 check((await raw(swap))===humanSwap&&(await api('/wp/v2/pages/'+swap)).status==='draft','A: the human content is byte-identical afterwards and the page was not published');
 let swapState=await api('/phase4-fixture/v1/handoff-state&post_id='+swap);check(swapState.pending&&!swapState.approved&&!swapState.generation&&swapState.handoff_id===replacement.workflow.id,'A: the replacement handoff is still pending and unapproved; nothing was enrolled');
 r=await http('/taipb/v1/generation/applied','POST',{post_id:swap,receipt:oldReceipt},null);swapState=await api('/phase4-fixture/v1/handoff-state&post_id='+swap);
 check(r.status===409&&swapState.pending&&!swapState.approved&&!swapState.generation,'B: acknowledging the obsolete receipt cannot enroll or complete the replacement handoff');
 await api('/wp/v2/pages/'+swap,'POST',{content:content0});r=await http('/wp/v2/pages/'+swap,'POST',{content:oldMarkup,status:'publish'},null);
 check(r.status===409&&r.body.code==='taipb_stale_generated_save'&&(await raw(swap))===content0,'A: without any intervening edit the obsolete offer is refused too (it has no approval of its own)');
 const manual=content0+'<!-- ordinary manual edit while the replacement is pending -->';await api('/wp/v2/pages/'+swap,'POST',{content:manual});
 check((await raw(swap))===manual,'F: an ordinary manual edit under a replaced handoff is not refused');
 const cancelled=await http('/taipb/v1/handoff/cancel','POST',{post_id:swap,nonce:replacement.workflow.cancel_nonce,reason:'S9 native control'});check(cancelled.status===200&&cancelled.body.cancelled===true,'S9: the replacement handoff was cancelled explicitly');
 const humanAfterCancel=content0+'<!-- human edit after the cancel -->';await api('/wp/v2/pages/'+swap,'POST',{content:humanAfterCancel});
 r=await http('/wp/v2/pages/'+swap,'POST',{content:oldMarkup,status:'publish'},null);
 check(r.status===409&&r.body.code==='taipb_stale_generated_save'&&(await raw(swap))===humanAfterCancel&&(await api('/wp/v2/pages/'+swap)).status==='draft','A (cancelled): the old offer is refused after an explicit cancel too, and the human bytes survive');

 // ---- S10 the complete replaced-handoff lifecycle with TWO DISTINCT, really approved offers, expiry and nested saves (real REST saves, real hooks, real InnoDB).
 // A page's pending handoff can only be REPLACED by a prepare that finds a gap, so the developed component is hidden from the disposable site's registries for the duration of each prepare
 // (its files are moved aside and back; nothing else changes). Each approval then goes through the real capture, build description, REAL checks (t2: executed against a second tree) and the real producer.
 const NOTICE_DIRS=[child+'/src/templates/blocks/design-notice',child+'/src/design-system/patterns/02-molecules/design-notice'],hiddenDir=path.join(web,'hidden-notice');
 const hideNotice=()=>{fs.mkdirSync(hiddenDir,{recursive:true});NOTICE_DIRS.forEach((rel,i)=>fs.renameSync(path.join(web,rel),path.join(hiddenDir,String(i))));};
 const showNotice=()=>{NOTICE_DIRS.forEach((rel,i)=>fs.renameSync(path.join(hiddenDir,String(i)),path.join(web,rel)));};
 const producerFor=(tag,trSfx)=>['php','/plugin/tools/handoff/produce-build-record.php','--synthetic-only','--record-id','chain-'+tag,'--key-file',KEY,'--analysis',CH+'/art/analysis-'+tag+'.json','--tree',CH+'/art/tree'+trSfx+'.json','--build-result',CH+'/art/build-result-'+tag+'.json','--artifact-root',CH+'/art','--build-log',CH+'/art/build.log','--evidence-root',CH+'/evidence'+trSfx,'--catalogue',CH+'/fresh-'+tag+'/catalogue.json','--snapshot',CH+'/fresh-'+tag+'/snapshot.json','--roots',CH+'/fresh-'+tag+'/roots.json',...checkKinds.flatMap(k=>['--check',CH+'/art/check-'+k+'-'+tag+'.json']),'--wp-load','/web/wp-load.php','--expected-root','/web','--job-id',job];
 const bindPage=async(pageId,tag,trSfx)=>{
  hideNotice();let prep;try{prep=await api('/taipb/v1/handoff/prepare','POST',{...prepareInput,post_id:pageId});}finally{showNotice();}
  const {workflow:wf,...an}=prep;fs.mkdirSync(path.join(hostCh,'fresh-'+tag),{recursive:true});fs.writeFileSync(path.join(hostCh,'art/analysis-'+tag+'.json'),JSON.stringify(an));
  const cp=log('chain-capture-'+tag,dx(['php','/plugin/tools/handoff/capture-effective.php','--wp-load','/web/wp-load.php','--expected-root','/web','--job-id',job,'--key-file',KEY,'--post-id',String(pageId),'--out-dir',CH+'/fresh-'+tag]));assert.equal(cp.status,0,cp.stderr);
  const fr=JSON.parse(fs.readFileSync(path.join(hostCh,'fresh-'+tag+'/catalogue.json')));
  const ds=log('chain-describe-build-'+tag,dx(['php','/plugin/tools/handoff/describe-build.php','--artifact-root',CH+'/art','--outputs','dist','--build-log',CH+'/art/build.log','--receipt',CH+'/art/build-receipt.json','--analysis',CH+'/art/analysis-'+tag+'.json','--catalogue',CH+'/fresh-'+tag+'/catalogue.json','--candidate',CAND,'--output',CH+'/art/build-result-'+tag+'.json']));assert.equal(ds.status,0,ds.stderr);
  const br=JSON.parse(fs.readFileSync(path.join(hostCh,'art/build-result-'+tag+'.json')));
  for(const kind of checkKinds){const ck=JSON.parse(fs.readFileSync(path.join(hostCh,'art/check-'+kind+trSfx+'.json')));ck.subject={...ck.subject,build_sha256:br.build_sha256,scope_sha256:an.content_fingerprint,analysis_sha256:an.analysis_sha256,catalogue_fingerprint:fr.fingerprint,target_post_id:pageId};fs.writeFileSync(path.join(hostCh,'art/check-'+kind+'-'+tag+'.json'),JSON.stringify(ck,null,1));}
  const pr=log('chain-producer-'+tag,dx(producerFor(tag,trSfx)));assert.equal(pr.status,0,pr.stderr);const sm=JSON.parse(pr.stdout);
  return {workflow:prep.workflow,manifest:{version:'taipb-developer-result/1',analysis_sha256:an.analysis_sha256,previous_catalogue_fingerprint:an.catalogue_fingerprint,fresh_catalogue_fingerprint:sm.fresh_catalogue_fingerprint,build_record_id:sm.record_id,registered:sm.registered,checks:sm.checks}};
 };
 const offer=async(pageId,tree,manifest)=>{const x=await http('/taipb/v1/assemble','POST',{block_tree:tree,post_id:pageId,developer_result:manifest},null);assert.equal(x.status,200,JSON.stringify(x.body).slice(0,500));return {markup:x.body.markup,receipt:x.body.generation.id};};
 const pageState=id=>api('/phase4-fixture/v1/handoff-state&post_id='+id);
 const draft=async(title)=>(await api('/wp/v2/pages','POST',{title,status:'draft',content:content0})).id;
 const publishSave=(id,content)=>http('/wp/v2/pages/'+id,'POST',{content,status:'publish'},null);
 const refused=(x,re)=>x.status===409&&x.body.code==='taipb_stale_generated_save'&&re.test(x.body.message||'');
 const untouched=async(id,bytes,label)=>{const st=await pageState(id);check((await raw(id))===bytes&&(await api('/wp/v2/pages/'+id)).status==='draft'&&st.pending&&st.approved&&!st.generation,label+': page bytes identical and unpublished; the handoff is still pending and approved, nothing was completed or enrolled');};

 // S10.1 two distinct approved offers on one page: A (handoff 1, TREE) is replaced by handoff 2 whose approved offer B (TREE2) is the live one
 const P1=await draft('S10 mixed offers'),h1=await bindPage(P1,'m1','');const A1=await offer(P1,TREE,h1.manifest);
 check(A1.markup===approved.body.markup,'S10: the first handoff of the page is approved through the real gate and offers the markup the real checks ran against');
 const h2=await bindPage(P1,'m2','-t2');check(h2.workflow.pending===true&&h2.workflow.id!==h1.workflow.id,'S10: a replacement handoff was prepared for the same page (new id, approval dropped)');
 const B1=await offer(P1,TREE2,h2.manifest);check(B1.markup!==A1.markup&&B1.markup===t2.asmScratch.markup,'S10: the replacement is approved for a DIFFERENT tree and offers different markup (the exact markup its own real checks ran against)');
 let st=await pageState(P1);check(st.pending&&st.approved&&st.handoff_id===h2.workflow.id&&st.live_receipts.includes(B1.receipt)&&st.live_receipts.includes(A1.receipt),'S10: the replacement handoff is pending and approved; both receipts exist');
 // A alone, on the baseline and over a human edit
 r=await publishSave(P1,A1.markup);check(refused(r,/no longer the pending one/),'S2A: the replaced handoff\'s old offer alone is refused (409) before the write');await untouched(P1,content0,'S2A');
 const humanP1=content0+'<!-- human edit under the replacement -->';await api('/wp/v2/pages/'+P1,'POST',{content:humanP1});
 r=await publishSave(P1,A1.markup);check(refused(r,/no longer the pending one/),'A: over an intervening human edit the old offer is refused and the human bytes survive');check((await raw(P1))===humanP1,'A: byte-identical human content');
 // live B + newly introduced obsolete A: never authorised by the live receipt that happens to share the save
 const grp=inner=>'<!-- wp:group --><div class="wp-block-group">'+inner+'</div><!-- /wp:group -->';
 for(const [label,content] of [['B then A',B1.markup+A1.markup],['A then B',A1.markup+B1.markup],['A nested in a group block',B1.markup+grp(A1.markup)],['B nested, A after',grp(B1.markup)+A1.markup]]){
  await api('/wp/v2/pages/'+P1,'POST',{content:content0});
  r=await publishSave(P1,content);check(refused(r,/no longer the pending one/),'S2B: live B plus newly introduced obsolete A ('+label+') is refused before any write');await untouched(P1,content0,'S2B ('+label+')');
  st=await pageState(P1);check(st.live_receipts.includes(B1.receipt),'S2B ('+label+'): the live receipt was not consumed by the refusal');
 }
 await api('/wp/v2/pages/'+P1,'POST',{content:humanP1});r=await publishSave(P1,humanP1+B1.markup+A1.markup);check(refused(r,/no longer the pending one/)&&(await raw(P1))===humanP1,'S2B: with an intervening human edit too, the mixed save is refused and the human bytes survive');
 await api('/wp/v2/pages/'+P1,'POST',{content:content0});
 // expiry: the live receipt's hour is up while the handoff is still pending
 const exp=await api('/phase4-fixture/v1/expire-receipt','POST',{receipt:B1.receipt});check(exp.expired===true,'S4: the live receipt\'s transient is gone (an hour passed)');
 r=await publishSave(P1,B1.markup);check(refused(r,/has expired while development is still pending/),'S4: the expired offer is still recognised while the handoff is pending: refused, it is not an unchecked manual save');await untouched(P1,content0,'S4');
 r=await http('/taipb/v1/generation/applied','POST',{post_id:P1,receipt:B1.receipt},null);st=await pageState(P1);check(r.status===409&&st.pending&&!st.generation,'S4: acknowledging the expired receipt enrolls and completes nothing');
 // a fresh, legitimate offer for the same approval saves and completes the REPLACEMENT handoff only (fresh approval, A5)
 const B2=await offer(P1,TREE2,h2.manifest);check(B2.receipt!==B1.receipt&&B2.markup===B1.markup,'S4: a fresh offer from the still-valid approval has a new receipt and the same markup');
 r=await publishSave(P1,B2.markup);st=await pageState(P1);
 check(r.status===200&&(await raw(P1))===B2.markup,'A5: the freshly approved replacement offer saves exactly');
 check(!st.pending&&st.generation&&st.generation.receipt===B2.receipt&&st.generation.guarded_save.content_sha256===crypto.createHash('sha256').update(B2.markup).digest('hex'),'A5: the replacement handoff completed from the guarded-save evidence of the NEW receipt');
 check(!st.live_receipts.includes(B1.receipt)&&!st.live_receipts.includes(B2.receipt),'A5: the consumed receipts are gone');
 r=await publishSave(P1,B2.markup+A1.markup);check(refused(r,/no longer the pending one/)&&(await raw(P1))===B2.markup,'S2: after the replacement completed, the replaced offer is still refused (completion authorises nothing for it)');
 await api('/wp/v2/pages/'+P1,'POST',{content:B2.markup+'<!-- manual edit after completion -->'});check((await raw(P1))===B2.markup+'<!-- manual edit after completion -->','F: ordinary manual edits remain unaffected');

 // S10.2 identical old and new markup: the CURRENT authorization governs, the obsolete receipt alone never does
 const P2=await draft('S10 identical offers'),i1=await bindPage(P2,'i1','');const IA=await offer(P2,TREE,i1.manifest);
 const i2=await bindPage(P2,'i2','');check(i2.workflow.id!==i1.workflow.id,'S10: identical-markup case: the handoff was replaced');
 r=await publishSave(P2,IA.markup);check(refused(r,/no longer the pending one/),'D: before the replacement is approved the identical markup has no current authorization (the obsolete receipt alone is refused)');await api('/phase4-fixture/v1/handoff-state&post_id='+P2);
 const IB=await offer(P2,TREE,i2.manifest);check(IB.markup===IA.markup&&IB.receipt!==IA.receipt,'D: the replacement offers the identical markup under a new receipt');
 const humanP2=content0+'<!-- human -->';await api('/wp/v2/pages/'+P2,'POST',{content:humanP2});
 r=await publishSave(P2,IB.markup);check(refused(r,/stale/)&&(await raw(P2))===humanP2,'D: a human edit still wins against the CURRENT authorization; the obsolete receipt cannot be used to bypass it');
 await api('/wp/v2/pages/'+P2,'POST',{content:content0});r=await publishSave(P2,IB.markup+'<!-- note -->');st=await pageState(P2);
 check(r.status===200&&(await raw(P2))===IB.markup+'<!-- note -->'&&!st.pending&&st.generation.receipt===IB.receipt,'D: on the approved baseline the identical markup (with an unrelated manual note) saves and completes the NEW handoff with the CURRENT receipt');
 check(!st.live_receipts.includes(IA.receipt)&&!st.live_receipts.includes(IB.receipt),'D: the obsolete receipt of identical markup was retired, not consumed as an application');

 // S10.3 nested saves through real hooks: a save_post handler performs real wp_update_post() calls from INSIDE the guarded save
 const P3=await draft('S10 nested obsolete'),n1=await bindPage(P3,'n1','');const NA=await offer(P3,TREE,n1.manifest);const n2=await bindPage(P3,'n2','-t2');const NB=await offer(P3,TREE2,n2.manifest);
 const revisionsBefore=(await api('/phase4-fixture/v1/post-info&post_id='+P3)).revisions,otherBefore=await raw(other);
 await api('/phase4-fixture/v1/nested-arm','POST',{trigger:P3,updates:[{id:other,content:'<!-- wp:paragraph --><p>edited by a save_post handler</p><!-- /wp:paragraph -->'},{id:P3,content:NA.markup}]});
 r=await publishSave(P3,NB.markup);await api('/phase4-fixture/v1/nested-disarm','POST',{});const nested=(await api('/phase4-fixture/v1/nested-result')).result;st=await pageState(P3);
 check(r.status===200&&(await raw(P3))===NB.markup,'S3: the outer guarded save succeeds and the page holds exactly its content (the nested obsolete save wrote nothing)');
 check(Array.isArray(nested)&&nested.length===2&&nested[0].code==='ok'&&nested[1].code==='empty_content','S3: the nested save of a DIFFERENT page passed untouched; the nested save of the SAME page that would introduce the obsolete offer was refused by its own check (an active guarded save is no authority)');
 check((await raw(other))!==otherBefore&&/edited by a save_post handler/.test(await raw(other)),'S3: the different-target nested save persisted');
 check(!st.pending&&st.generation&&st.generation.receipt===NB.receipt,'S3: the outer operation still completed the replacement from its OWN evidence');
 const info=await api('/phase4-fixture/v1/post-info&post_id='+P3);check(info.revisions===revisionsBefore+1,'S3: WordPress revision behaviour is preserved (exactly one revision was added by the outer save)');

 const P4=await draft('S10 nested change'),u1=await bindPage(P4,'u1','');await offer(P4,TREE,u1.manifest);const u2=await bindPage(P4,'u2','-t2');const UB=await offer(P4,TREE2,u2.manifest);
 const handlerContent='<!-- replaced by a save_post handler -->';
 await api('/phase4-fixture/v1/nested-arm','POST',{trigger:P4,updates:[{id:P4,content:handlerContent}]});
 r=await publishSave(P4,UB.markup);await api('/phase4-fixture/v1/nested-disarm','POST',{});st=await pageState(P4);
 check(r.status===500&&r.body.code==='taipb_guarded_save_failed'&&r.body.data&&r.body.data.outcome==='uncertain','S3: when a nested save of the same page changes its content after the guarded write the outcome is reported as UNCERTAIN (HTTP 500), never as a clean save');
 check((await raw(P4))===handlerContent&&st.pending&&st.approved&&!st.generation&&st.live_receipts.includes(UB.receipt),'S3: nothing was completed or enrolled from content that was changed after the write, and the receipt was not consumed');
 r=await publishSave(P4,UB.markup);check(refused(r,/stale/)&&(await raw(P4))===handlerContent,'S3: the uncertain outcome is never replayed: the page is not the approved baseline, so the retry refuses as stale');
 await api('/wp/v2/pages/'+P4,'POST',{content:content0});r=await publishSave(P4,UB.markup);st=await pageState(P4);check(r.status===200&&!st.pending&&st.generation.receipt===UB.receipt,'S3: after the human restores the baseline the same receipt saves and completes exactly once');
 // S11 cross-editor: two REAL users (separate authenticated requests). Editor B has no pending handoff; editor A's receipt expired while A's handoff is still pending.
 const second=await api('/phase4-fixture/v1/second-editor','POST',{});check(second.id>0&&second.id!==second.admin_id,'S11: a second real WordPress user exists (distinct id from the first)');
 const authB='Basic '+Buffer.from(second.user+':'+second.password).toString('base64');
 const asB=async(route,method='GET',data)=>{const x=await fetch(base+'/?rest_route='+route,{method,headers:{Authorization:authB,'Content-Type':'application/json'},...(data?{body:JSON.stringify(data)}:{})});return {status:x.status,body:await x.json()};};
 const who=await asB('/wp/v2/users/me');check(who.status===200&&who.body.id===second.id&&who.body.id!==(await api('/wp/v2/users/me')).id,'S11: the two request identities are really different users (/users/me differs)');
 const P5=await draft('S11 cross editor'),c1=await bindPage(P5,'c1','');const CA=await offer(P5,TREE,c1.manifest);
 let led=await api('/phase4-fixture/v1/ledger&post_id='+P5);check(led.entries.length===1&&led.entries[0].receipt===CA.receipt&&led.entries[0].user_id===(await api('/wp/v2/users/me')).id,'S11: editor A\'s offer is recorded durably under A\'s user id');
 check((await api('/phase4-fixture/v1/expire-receipt','POST',{receipt:CA.receipt})).expired===true,'S11: A\'s receipt transient expired (an hour passed) while A\'s handoff is still pending');
 const humanB=content0+'<!-- editor B, unrelated human edit -->';
 let rb=await asB('/wp/v2/pages/'+P5,'POST',{content:humanB});check(rb.status===200&&(await raw(P5))===humanB,'S11: editor B\'s ordinary edit (B has no handoff) is allowed and persisted');
 led=await api('/phase4-fixture/v1/ledger&post_id='+P5);check(led.entries.some(e=>e.receipt===CA.receipt&&!e.transient_live),'S11: B\'s save did NOT prune A\'s durable record: A\'s handoff is pending, so A\'s expired offer is still recognised');
 r=await publishSave(P5,CA.markup);check(refused(r,/has expired while development is still pending/)&&(await raw(P5))===humanB,'S11: A saving the stale offered markup is refused and B\'s bytes are preserved');
 rb=await asB('/wp/v2/pages/'+P5,'POST',{content:humanB+'<!-- B again -->'});check(rb.status===200&&(await raw(P5))===humanB+'<!-- B again -->','S11: B\'s next ordinary edit remains allowed after A\'s refusal');
 st=await pageState(P5);check(st.pending&&!st.generation,'S11: A\'s handoff is still pending and nothing was enrolled or completed by either user\'s save');
 // A cancels: only now has A nothing left to be checked against, and B's next save prunes exactly A's expired record
 const cancelA=await http('/taipb/v1/handoff/cancel','POST',{post_id:P5,nonce:c1.workflow.cancel_nonce,reason:'S11 native control'});check(cancelA.status===200&&cancelA.body.cancelled===true,'S11: A cancelled the handoff explicitly');
 rb=await asB('/wp/v2/pages/'+P5,'POST',{content:humanB+'<!-- B after cancel -->'});led=await api('/phase4-fixture/v1/ledger&post_id='+P5);
 check(rb.status===200&&led.entries.every(e=>e.receipt!==CA.receipt),'S11: after A cancelled, B\'s save prunes A\'s expired record (nothing pending for A) and only that record');
 // S12 ambiguous owner record: A's handoff record becomes present-but-malformed; B's ordinary save must NOT erase A's durable recognition, and the classification must say 'unknown'.
 const adminId=second.admin_id;
 for(const mode of ['malform-target','malform-option']){
  const P6=await draft('S12 ambiguous owner '+mode),c2=await bindPage(P6,'c2-'+mode,'');const CB=await offer(P6,TREE,c2.manifest);
  check((await api('/phase4-fixture/v1/expire-receipt','POST',{receipt:CB.receipt})).expired===true,'S12 ('+mode+'): A\'s receipt transient expired while A\'s handoff exists');
  const bad=await api('/phase4-fixture/v1/owner-state','POST',{user_id:adminId,post_id:P6,mode});
  check(bad.owner_state==='unknown'&&bad.current_user_unchanged===adminId,'S12 ('+mode+'): the production reader classifies the malformed owner state as unknown (stored type '+bad.stored_type+') without changing the current user');
  const humanC=content0+'<!-- editor B, ambiguous-owner edit '+mode+' -->';
  const rc=await asB('/wp/v2/pages/'+P6,'POST',{content:humanC});check(rc.status===200&&(await raw(P6))===humanC,'S12 ('+mode+'): editor B\'s ordinary edit is allowed and persisted');
  led=await api('/phase4-fixture/v1/ledger&post_id='+P6);check(led.entries.some(e=>e.receipt===CB.receipt&&!e.transient_live),'S12 ('+mode+'): B\'s save did NOT erase the record of the owner whose state is ambiguous');
  const good=await api('/phase4-fixture/v1/owner-state','POST',{user_id:adminId,post_id:P6,mode:'restore'});
  check(good.owner_state==='present','S12 ('+mode+'): after the owner state is restored it classifies as present again');
  const cancelB=await http('/taipb/v1/handoff/cancel','POST',{post_id:P6,nonce:c2.workflow.cancel_nonce,reason:'S12 native control'});check(cancelB.status===200&&cancelB.body.cancelled===true,'S12 ('+mode+'): the owner cancels explicitly');
  const gone=await api('/phase4-fixture/v1/owner-state','POST',{user_id:adminId,post_id:P6,mode:'read'});check(gone.owner_state==='absent','S12 ('+mode+'): with the handoff cancelled the owner state is provably absent');
  const rd=await asB('/wp/v2/pages/'+P6,'POST',{content:humanC+'<!-- after cancel -->'});led=await api('/phase4-fixture/v1/ledger&post_id='+P6);
  check(rd.status===200&&led.entries.every(e=>e.receipt!==CB.receipt),'S12 ('+mode+'): after the cancellation B\'s save prunes the expired record (the existing pruning is unchanged)');
 }
 save('chain-cross-editor.json',{second_user:{id:second.id,login:second.user},ledger_after:led});
 // rendered output of the page the chain applied
 const html=await (await fetch(base+'/?page_id='+target)).text();save('chain-target-render.html',html);
 check(html.includes('data-pattern="timberland/design-notice"')&&html.includes('Show details'),'the persisted page renders the developed component with the intended field value');
 check(assertions>0,'native handoff chain complete: '+assertions+' assertions');
 console.log('CHAIN TOTAL: '+assertions+' passed, '+failures.length+' failed');
 if(failures.length){console.error('CHAIN FAILURES:\n- '+failures.join('\n- '));process.exit(1);}
})().catch(e=>{console.error(e&&e.stack||e);process.exit(1);});
