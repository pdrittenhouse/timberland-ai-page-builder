const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto'),{spawnSync}=require('node:child_process');
const {chromium}=require('playwright');
const base=process.env.PHASE2_BASE,out=process.env.PHASE2_OUTPUT,web=process.env.PHASE2_PROJECT_WEB,dev=process.env.PHASE4_DEVELOPMENT_PROJECT;
const fixture=JSON.parse(fs.readFileSync(process.env.PHASE2_FIXTURE));const auth=`Basic ${Buffer.from(`${fixture.user}:${fixture.password}`).toString('base64')}`;
const framework=path.resolve(__dirname,'../../../framework'),plugin=path.resolve(__dirname,'../..');let assertions=0;
function check(v,n){assert.ok(v,n);assertions++;console.log('PASS: '+n);}
async function api(route,method='GET',data){const r=await fetch(base+'/?rest_route='+route,{method,headers:{Authorization:auth,'Content-Type':'application/json'},...(data?{body:JSON.stringify(data)}:{})});const body=await r.json();assert.equal(r.status,200,JSON.stringify(body));return body;}
const save=(name,data)=>{const file=path.join(out,name);fs.writeFileSync(file,JSON.stringify(data,null,2)+'\n');return file;};
const hash=file=>crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
function run(bin,args){const at=args.indexOf('--catalogue');if(bin==='php'&&at>=0){const roots=path.join(out,'catalogue-roots.json');fs.writeFileSync(roots,JSON.stringify({wordpress:web,framework}));args=[...args,'--roots',roots,'--fresh-snapshot',args[at+1].replace(/-catalogue\.json$/,'-snapshot.json')];}const r=spawnSync(bin,args,{encoding:'utf8',maxBuffer:16*1024*1024});assert.equal(r.status,0,r.stdout+r.stderr);return r;}
function catalogue(snapshot,name){const input=save(name+'-snapshot.json',snapshot),output=path.join(out,name+'-catalogue.json');run(process.execPath,[path.join(framework,'src/tools/project-catalogue.mjs'),'--snapshot',input,'--root','wordpress='+web,'--root','framework='+framework,'--output',output]);return output;}
(async()=>{
 check(Boolean(dev)&&!dev.includes('/Local Sites/'),'development source is a separately provisioned private tree');
 const anonymous=await fetch(base+'/?rest_route=/taipb/v1/project/design-spec',{method:'POST',headers:{'Content-Type':'application/json'},body:'{}'});check([401,403].includes(anonymous.status),'anonymous design intake refused');
 const original=catalogue(await api('/taipb/v1/project/catalogue-snapshot'),'before');
 const baselineCatalogue=JSON.parse(fs.readFileSync(original));const buildPackage=JSON.parse(fs.readFileSync(path.join(dev,'wp-content/themes/timberland-starter/package.json')));check(buildPackage.timberland.childTheme===baselineCatalogue.project.child&&baselineCatalogue.project.parent==='timberland-starter','explicit build child matches the actual active disposable WordPress ancestry');
 const prepared=await api('/phase4-fixture/v1/prepare','POST',{});check(prepared.synthetic_fetches===1&&prepared.real_figma_calls===0,'synthetic Figma resource goes through the shared reader once; no real API calls');
 const design={scope:'component',source:'figma',regions:[{id:'notice',node:'100:1'}],inferences:[{id:'toggle','region_id':'notice',description:'Toggle details with pointer and keyboard using the existing collapse behaviour.',reason:'Explicit fixture requirement; not inferred as a measured interaction.'}],uncertainties:[{id:'font','region_id':'notice',description:'Exact typeface is unspecified.',reason:'The synthetic frame does not supply a font family.'}],deviations:[{id:'no-export','region_id':'notice',description:'Full image-to-render visual fidelity remains unverified.',reason:'This fixture supplies authored node facts rather than an actual Figma reference export.'}]};
 const spec=await api('/taipb/v1/project/design-spec','POST',{design,url:'https://www.figma.com/design/phase4Fixture/Test?node-id=100-1'});
 check(spec.source.cached===true&&spec.source.revision==='synthetic-r1'&&spec.source.file==='phase4Fixture','actual REST intake reuses resource identity and records available revision');
 check(spec.regions[0].facts.paddingLeft===16&&spec.regions[0].facts.children[0].characters==='Show details','selected component root and text survive normalization');
 const image=await api('/taipb/v1/project/design-spec','POST',{design:{scope:'section',source:'screenshot',regions:[{id:'image-region',reference_id:'reference',observations:{possibleFont:'unknown',radius:0}}]},attachments:[{id:'reference',attachment_id:fixture.attachment}]});
 check(image.regions[0].facts_evidence==='inferred-from-pixels'&&image.source.file===null&&image.references[0].width===64,'actual reference bytes are measured while screenshot observations remain inferred');save('screenshot-spec.json',image);
 const specFile=save('design-spec.json',spec);
 const keyFile=path.join(out,'reader-key.private');fs.writeFileSync(keyFile,(await api('/phase4-fixture/v1/reader-key')).key,{mode:0o600});
 const existing=['twig:@atoms/badge/_badge.tpl.twig','twig:@atoms/button/_button.tpl.twig','twig:@organisms/collapse/_collapse.tpl.twig'];
 const request={catalogue_sha256:hash(original),scope:'component',regions:[{id:'notice',surface:'developer',intent:'An accessible notice with expandable details',strategy:'create-new',rationale:'Compose the existing primitives; only the container, ACF configuration and scoped styles are missing.',considered:existing.map(id=>({id,reason:'Reuse its existing markup and behaviour.'})),selected:[],assets:[],interactions:['Pointer, Enter and Space toggle the owning details panel.'],development_tier:'child',gap:'A notice composition and its editor fields are absent.',acceptance_checks:['render','visual','accessibility','performance','functional','contract'].map(kind=>({kind,description:'Check the real notice consumer: '+kind}))}]};
 const matching=save('matching-request.json',request);
 const common={region_id:'notice',tier:'child',composes:existing,requirements:['Expose the settled inherited state through data-details-state for scoped styling.','Preserve inherited collapse behaviour.','Render actual ACF values and retain dynamic tone CSS after production purging.']};
 const work=save('development-work.json',{items:[{...common,kind:'pattern',name:'collapse',level:'03-organisms',extends_id:existing[2]},{...common,kind:'pattern',name:'design-notice',level:'02-molecules',depends_on:['child:pattern:collapse']},{...common,kind:'block',name:'design-notice',depends_on:['child:pattern:design-notice']}]});
 const review=save('external-review.json',{design_sha256:hash(specFile),catalogue_sha256:hash(original),matching_sha256:hash(matching),work_sha256:hash(work),reviewed_region_ids:['notice'],accepted_deviation_ids:['no-export']});
 const handoffFile=path.join(out,'development-handoff.json');
 run('php',[path.join(plugin,'tools/project/design.php'),'--framework-root',framework,'--spec',specFile,'--catalogue',original,'--matching',matching,'--work',work,'--review',review,'--reader-key-file',keyFile,'--output',handoffFile]);
 const handoff=JSON.parse(fs.readFileSync(handoffFile));check(handoff.authorization==='none'&&handoff.items.length===3&&handoff.items[0].upstream_entry_assets_to_preserve.length>0,'actual handoff binds reviewed dependencies and inherited entry assets without granting authority');
 check(handoff.accepted_deviations.length===1&&spec.accepted_deviations.length===0,'external review records the deviation without rewriting original facts');
 // Stage previously generator-created and production-built fixture work, not independent preview markup.
 const child='wp-content/themes/natural-rose',parent='wp-content/themes/timberland-starter';
 for(const relative of [child+'/src/design-system/patterns/02-molecules/design-notice',child+'/src/design-system/patterns/03-organisms/collapse',child+'/src/templates/blocks/design-notice',child+'/src/acf-json/group_phase4_notice.json',child+'/dist',child+'/tests/icons',child+'/tests/safelist',parent+'/tests/icons',parent+'/tests/safelist',parent+'/src/manifests',parent+'/dist',parent+'/webpack.config.mjs',child+'/webpack.config.mjs']){
  const source=path.join(dev,relative),dest=path.join(web,relative);assert.ok(fs.existsSync(source),source);fs.cpSync(source,dest,{recursive:true,force:true});
 }
 const seeded=await api('/phase4-fixture/v1/seed','POST',{});save('component-registration.json',seeded);
 check(seeded.field_key_map.notice_label==='field_phase4_notice_label'&&seeded.field_key_map.notice_tone==='field_phase4_notice_tone','new field keys come from the actual registered ACF definition');
 const fresh=catalogue(await api('/taipb/v1/project/catalogue-snapshot'),'after');const effective=JSON.parse(fs.readFileSync(fresh));
 const notice=effective.developer.patterns.find(p=>p.name==='design-notice'),collapse=effective.developer.patterns.find(p=>p.name==='collapse');
 check(effective.editor.blocks['acf/design-notice'].source.owner.tier==='child'&&notice.used_by.includes('block:acf/design-notice'),'new registered block and pattern are discoverable through the actual consumer graph');
 check(collapse.source.owner.tier==='child'&&collapse.behaviour.source_assets.length>0,'child override exposes its effective entrypoint for preservation review');
 const rematchedRequest={catalogue_sha256:hash(fresh),scope:'component',regions:[{...request.regions[0],surface:'editor',strategy:'configure',rationale:'The developed block is now registered with its real fields.',considered:[{id:'block:acf/design-notice',reason:'The actual post-development registry and ACF map provide this component.'}],selected:['block:acf/design-notice'],development_tier:undefined,gap:undefined}]};
 const rematchInput=save('rematching-request.json',rematchedRequest),rematchOutput=path.join(out,'rematching-plan.json');run('php',[path.join(plugin,'tools/project/plan.php'),'--catalogue',fresh,'--request',rematchInput,'--output',rematchOutput]);check(JSON.parse(fs.readFileSync(rematchOutput)).requires_development===false,'fresh rematching resolves the completed gap to a configurable registered block');
 // Production assembly can now retrieve the new block, rather than inventing its placement vocabulary.
 const result=run('php',[path.join(plugin,'tools/project/plan.php'),'--catalogue',fresh,'--query','design notice','--surface','editor']);check(JSON.parse(result.stdout).matches.some(r=>r.id==='block:acf/design-notice'),'post-regeneration editor lookup can select the developed block');
 const browser=await chromium.launch({headless:true,proxy:{server:base,bypass:'<-loopback>'},executablePath:process.env.PHASE2_BROWSER_EXECUTABLE});
 try{
  const page=await browser.newPage();await page.goto(base+seeded.path);await page.waitForLoadState('networkidle');
  const provenance=JSON.parse(await page.locator('#phase2-provenance').textContent());check(provenance.controller.endsWith('/themes/timberland-starter/page.php')&&provenance.blocks['acf/design-notice'].endsWith('/themes/natural-rose/src/templates/blocks/design-notice/design-notice.twig'),'real parent dispatch and child block-template provenance are preserved');
  const component=page.locator('[data-pattern="timberland/design-notice"]');await component.waitFor();const toggle=component.locator('button');const details=component.locator('.design-notice__details');
  check(await toggle.count()===1&&await toggle.textContent().then(v=>v.includes('Show details')),'actual Twig/ACF consumer renders the intended field value');
  await assert.rejects(()=>details.waitFor({state:'visible',timeout:150}));
  await details.evaluate(el=>{window.phase4CollapseEvents=[];for(const name of ['show.bs.collapse','shown.bs.collapse','hide.bs.collapse','hidden.bs.collapse'])el.addEventListener(name,()=>window.phase4CollapseEvents.push(name));});
  const settled=async expanded=>page.waitForFunction(({element,expanded})=>!element.classList.contains('collapsing')&&element.classList.contains('show')===expanded,{element:await details.elementHandle(),expanded});
  await toggle.click();await settled(true);await details.waitFor({state:'visible'});save('collapse-diagnostic.json',{aria:await toggle.getAttribute('aria-expanded'),state:await component.getAttribute('data-details-state'),classes:await component.getAttribute('class'),events:await page.evaluate(()=>window.phase4CollapseEvents),scripts:await page.locator('script[src]').evaluateAll(xs=>xs.map(x=>x.src))});check(await toggle.getAttribute('aria-expanded')==='true'&&await component.getAttribute('data-details-state')==='expanded','delegated upstream collapse click behaviour survives child entry replacement');
  await toggle.focus();await page.keyboard.press('Enter');await settled(false);await details.waitFor({state:'hidden'});check(await toggle.getAttribute('aria-expanded')==='false'&&await component.getAttribute('data-details-state')==='collapsed','Enter collapses the actual panel');
  await page.keyboard.press('Space');await settled(true);await details.waitFor({state:'visible'});check(await toggle.getAttribute('aria-expanded')==='true','Space expands the actual panel');
  const events=await page.evaluate(()=>window.phase4CollapseEvents);save('component-collapse-events.json',events);check(JSON.stringify(events)===JSON.stringify(['show.bs.collapse','shown.bs.collapse','hide.bs.collapse','hidden.bs.collapse','show.bs.collapse','shown.bs.collapse']),'actual inherited transition lifecycle completes in the expected order');
  const styles=await component.evaluate(el=>({padding:getComputedStyle(el).paddingLeft,border:getComputedStyle(el).borderTopColor,gap:getComputedStyle(el).getPropertyValue('--notice-gap').trim()}));save('component-computed-styles.json',styles);
  check(styles.padding==='16px'&&styles.border==='rgb(148, 98, 0)'&&styles.gap==='0.5rem','production CSS, custom property and field-composed tone class survive the actual build and purge');
  check(await page.evaluate(async()=>{await document.fonts.ready;return [...document.fonts].every(f=>f.status!=='error');}),'font resources report no failed faces');
  fs.writeFileSync(path.join(out,'component-render.html'),await page.content());
  const {beginCheck}=await import('../../../framework/tests/visual/wp-queue.mjs');
  const inputs=()=>api('/phase2-fixture/v1/inputs');
  for(const id of [...Object.values(fixture.pages),seeded.id]){
   let before=await inputs();
   for(let warm=0;warm<4;warm++){
    const ticket=await beginCheck(base,auth,id),context=await browser.newContext();await context.addCookies([ticket.cookie]);const tab=await context.newPage();const response=await tab.goto(base+ticket.path);assert.equal(response.status(),200);await tab.waitForLoadState('networkidle');await context.close();const after=await inputs();
    if(JSON.stringify(before)===JSON.stringify(after))break;assert.ok(warm<3,'actual render resources must converge');before=after;
   }
  }
  const themeConfig=require(path.resolve(__dirname,'../../../project-cache/wp-content/themes/natural-rose/tests/visual.config.js'));const config=path.join(out,'development-visual.config.cjs');
  fs.writeFileSync(config,`const {createVisualConfig}=require(${JSON.stringify(path.join(framework,'tests/visual/config.js'))});module.exports=createVisualConfig(${JSON.stringify({baseUrl:base,targets:themeConfig.targets,loadOrder:themeConfig.loadOrder,baselineDir:path.join(out,'unused-baselines')})});`);
  const before=await inputs();const queue=spawnSync(process.execPath,[path.join(framework,'tests/visual/run-generated.mjs'),'--queue','--limit','10','--json'],{cwd:framework,encoding:'utf8',maxBuffer:16*1024*1024,timeout:600000,env:{...process.env,TIMBERLAND_VISUAL_CONFIG:config,WP_AUTH_USER:fixture.user,WP_AUTH_APP_PASSWORD:fixture.password,TAIPB_CHROMIUM_EXECUTABLE:process.env.PHASE2_BROWSER_EXECUTABLE,TAIPB_ISOLATED_PROXY:base,TAIPB_ISOLATED_EVIDENCE_DIR:path.join(out,'playwright')}});
  fs.writeFileSync(path.join(out,'development-queue.stdout'),queue.stdout||'');fs.writeFileSync(path.join(out,'development-queue.stderr'),queue.stderr||'');assert.equal(queue.status,0,queue.stdout+queue.stderr);const report=JSON.parse(queue.stdout);
  check(report.pending===3&&report.results.some(row=>row.id===seeded.id)&&report.results.every(row=>row.ok&&row.rows.length===6&&row.rows.every(s=>s.ran>0&&s.failed===0)),'real new component and two existing pages pass all six required specs, including accessibility and the unchanged CSS budget');
  const after=await inputs();check(JSON.stringify(before)===JSON.stringify(after),'accepted queue keeps actual measured inputs unchanged');save('development-inputs.json',{before,after});
 }finally{await browser.close();}
 save('development-acceptance.json',{ok:true,assertions,real_site_changes:false,paid_model_calls:0,visual_design_fidelity:'not-claimed: synthetic frame facts; no actual Figma export supplied'});
 console.log('PASS: '+assertions+' isolated design/development assertions');
})().catch(error=>{console.error(error);process.exitCode=1;});
