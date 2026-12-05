const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const base = process.env.PHASE2_BASE;
const fixture = JSON.parse(fs.readFileSync(process.env.PHASE2_FIXTURE, 'utf8'));
const output = process.env.PHASE2_OUTPUT;
const auth = `Basic ${Buffer.from(`${fixture.user}:${fixture.password}`).toString('base64')}`;
(async () => {
  const { beginCheck } = await import('../../../framework/tests/visual/wp-queue.mjs');
  const browser = await chromium.launch({ headless: true, proxy: { server: base, bypass: '<-loopback>' }, executablePath: process.env.PHASE2_BROWSER_EXECUTABLE });
  try {
    for (const [mode, id] of Object.entries(process.env.PHASE2_PROJECT_EDITOR_ONLY ? {} : fixture.pages)) {
      const anonymous=await browser.newContext();const hidden=await anonymous.newPage();
      await hidden.goto(`${base}/?page_id=${id}`);
      assert.equal(await hidden.locator('img[src*="fixture"]').count(),0,'unpublished project content stays hidden anonymously');await anonymous.close();
      const run = await beginCheck(base, auth, id);
      const unauthorized=await fetch(base+run.path);assert.equal(unauthorized.status,403,'preview needs its scoped cookie');
      const context = await browser.newContext(); await context.addCookies([run.cookie]);
      const page = await context.newPage();
      const response = await page.goto(base + run.path);
      fs.writeFileSync(path.join(output, `project-${mode}.html`), await page.content());
      assert.equal(response.status(), 200);
      assert.ok(await page.locator('img[src*="fixture"]').count() > 0, 'real image block must emit its intended image');
      const provenance=await page.locator('#phase2-provenance').textContent();
      const owners=JSON.parse(provenance);
      assert.match(owners.controller,/themes\/timberland-starter\/page\.php$/);
      assert.match(owners.blocks['acf/image'],/plugins\/timberland-extended\/src\/templates\/blocks\/image\/image\.twig$/);
      console.log(`PASS: actual ${mode} Twig/ACF rendering and page/plugin template provenance`);
      await context.close();

    }
    // Exercise the actual sidebar, Gutenberg store, REST save, and acknowledgement path.
    const editorContext=await browser.newContext();await editorContext.addCookies(fixture.cookies);
    const editor=await editorContext.newPage();
    const editorErrors=[];editor.on('console',message=>{if(message.type()==='error'){editorErrors.push(message.text());fs.writeFileSync(path.join(output,'editor-errors.json'),JSON.stringify(editorErrors,null,2));}});editor.on('pageerror',error=>{editorErrors.push(String(error));fs.writeFileSync(path.join(output,'editor-errors.json'),JSON.stringify(editorErrors,null,2));});
    await editor.goto(`${base}/wp-admin/post.php?post=${fixture.editor}&action=edit`);
    await editor.waitForFunction(()=>window.wp?.data?.select('core/editor')?.getCurrentPostId(),null,{timeout:60000});
    const closeWelcome=editor.getByRole('button',{name:'Close',exact:true});
    if(await closeWelcome.count())await closeWelcome.first().click();
    const status=async()=>{const r=await fetch(base+'/?rest_route=/phase2-fixture/v1/status',{headers:{Authorization:auth}});assert.equal(r.status,200);return r.json();};
    assert.equal((await status()).generated,false);
    await editor.evaluate(async({tree,plan})=>{
      const data=await wp.apiFetch({path:'/taipb/v1/assemble',method:'POST',data:{block_tree:tree,decomposition:plan}});
      if(!data.generation?.id)throw new Error('Missing real generation receipt');
      window.phase2OfferedMarkup=data.markup;
      wp.data.dispatch('timberland-ai-page-builder').setGenerationMeta(data);
      wp.data.dispatch('timberland-ai-page-builder').setResult(data.markup,data.validation,data.api_response || null,data.fidelity || null);
      wp.data.dispatch('core/edit-post').openGeneralSidebar('timberland-ai-page-builder/timberland-ai-page-builder');
    },{tree:fixture.tree,plan:fixture.plan});
    fs.writeFileSync(path.join(output,'editor-before-insert.json'),JSON.stringify(await editor.evaluate(()=>({sidebar:wp.data.select('core/edit-post').getActiveGeneralSidebarName(),markup:wp.data.select('timberland-ai-page-builder').getGeneratedMarkup(),plugins:wp.plugins.getPlugins().map(p=>p.name),text:document.body.innerText})),null,2));
    await editor.getByRole('button',{name:'Append to page',exact:true}).click();
    assert.equal((await status()).generated,false,'insertion alone cannot enroll');
    const controls=path.join(process.env.PHASE2_PROJECT_WEB,'phase2-control');
    fs.writeFileSync(path.join(controls,'deny-save'),'intentional');
    try {
      await editor.evaluate(()=>wp.data.dispatch('core/editor').savePost());
      await editor.waitForFunction(()=>wp.data.select('core/editor').didPostSaveRequestFail());
      assert.equal((await status()).generated,false,'refused save cannot enroll');
    }finally{fs.rmSync(path.join(controls,'deny-save'),{force:true});}
    fs.writeFileSync(path.join(controls,'deny-ack'),'intentional');
    try {
      await editor.evaluate(()=>wp.data.dispatch('core/editor').savePost());
      await editor.getByRole('button',{name:'Retry verification enrollment',exact:true}).waitFor({timeout:30000});
      const saved=await status();fs.writeFileSync(path.join(output,'editor-saved-content.json'),JSON.stringify({offered:await editor.evaluate(()=>window.phase2OfferedMarkup),saved:saved.content,schemas:await editor.evaluate(()=>wp.blocks.getBlockTypes().filter(b=>['acf/section','acf/row','acf/column','acf/image'].includes(b.name)).map(b=>({name:b.name,attributes:b.attributes})))},null,2));assert.ok(saved.content.includes('wp:acf/image'));assert.equal(saved.generated,false,'failed acknowledgement remains unenrolled');
      await editor.waitForTimeout(2500);
      assert.equal(await editor.getByRole('button',{name:'Retry verification enrollment',exact:true}).count(),1,'failure stays visible after insertion notice clears');
    }finally{fs.rmSync(path.join(controls,'deny-ack'),{force:true});}
    await editor.getByRole('button',{name:'Retry verification enrollment',exact:true}).click();
    for(let i=0;i<30&&!(await status()).generated;i++)await editor.waitForTimeout(200);
    assert.equal((await status()).generated,true,'actual retry enrolls the saved generated fragment');
    await editorContext.close();
    console.log('PASS: actual editor insertion, refused save, saved acknowledgement refusal, persistent retry, and enrollment');
    if(process.env.PHASE2_PROJECT_EDITOR_ONLY)return;
    const inputs=async()=>{const r=await fetch(base+'/?rest_route=/phase2-fixture/v1/inputs',{headers:{Authorization:auth}});assert.equal(r.status,200);return r.json();};
    // Settle lazy-built resources for ALL required pages before taking any acceptance ticket.
    for(const id of [...Object.values(fixture.pages),fixture.editor]){
      let before=await inputs();
      for(let warm=0;warm<3;warm++){
        const ticket=await beginCheck(base,auth,id);const context=await browser.newContext();await context.addCookies([ticket.cookie]);
        const tab=await context.newPage();const response=await tab.goto(base+ticket.path);await tab.waitForLoadState('networkidle');
        assert.equal(response.status(),200);assert.ok(await tab.locator('img[src*="fixture"]').count()>0);await context.close();
        const after=await inputs();fs.writeFileSync(path.join(output,`measurement-${id}-${warm}.json`),JSON.stringify({before,after},null,2));
        if(JSON.stringify(before)===JSON.stringify(after))break;
        assert.ok(warm<2,'project render inputs must converge before acceptance');before=after;
      }
    }
    const themeConfig = require(path.resolve(__dirname, '../../../project-cache/wp-content/themes/natural-rose/tests/visual.config.js'));
    const framework = path.resolve(__dirname, '../../../framework');
    const config = path.join(output, 'project-visual.config.cjs');
    fs.writeFileSync(config, `const {createVisualConfig}=require(${JSON.stringify(path.join(framework,'tests/visual/config.js'))});module.exports=createVisualConfig(${JSON.stringify({baseUrl:base,targets:themeConfig.targets,loadOrder:themeConfig.loadOrder,baselineDir:path.join(output,'unused-baselines')})});`);
    const checkStatus=async id=>{const r=await fetch(base+'/?rest_route=/taipb/v1/checks/status&post_id='+id,{headers:{Authorization:auth}});assert.equal(r.status,200);return r.json();};
    const assetSnapshot=()=>{
      const root=process.env.PHASE2_PROJECT_WEB,records={};
      const walk=(relative)=>{const file=path.join(root,relative);if(!fs.existsSync(file))return;const stat=fs.lstatSync(file);if(stat.isSymbolicLink())return;
        if(stat.isDirectory()){for(const name of fs.readdirSync(file))walk(path.join(relative,name));}
        else records[relative]={sha256:require('node:crypto').createHash('sha256').update(fs.readFileSync(file)).digest('hex'),mtime:stat.mtimeMs,size:stat.size};};
      for(const dir of ['wp-content/uploads','wp-content/themes/timberland-starter/dist','wp-content/themes/natural-rose/dist'])walk(dir);return records;
    };
    const beforeQueue={inputs:await inputs(),assets:assetSnapshot()};
    const result=spawnSync(process.execPath,[path.join(framework,'tests/visual/run-generated.mjs'),'--queue','--limit','10','--json'],{
      cwd:framework,encoding:'utf8',timeout:600000,maxBuffer:16*1024*1024,
      env:{...process.env,TIMBERLAND_VISUAL_CONFIG:config,WP_AUTH_USER:fixture.user,WP_AUTH_APP_PASSWORD:fixture.password,
        TAIPB_CHROMIUM_EXECUTABLE:process.env.PHASE2_BROWSER_EXECUTABLE,TAIPB_ISOLATED_PROXY:base,TAIPB_ISOLATED_EVIDENCE_DIR:path.join(output,'playwright')},
    });
    fs.writeFileSync(path.join(output,'project-queue.stdout'),result.stdout||'');
    fs.writeFileSync(path.join(output,'project-queue.stderr'),result.stderr||'');
    const afterQueue={inputs:await inputs(),assets:assetSnapshot()};fs.writeFileSync(path.join(output,'queue-resource-state.json'),JSON.stringify({before:beforeQueue,after:afterQueue},null,2));
    assert.equal(result.status,0,'actual queue runner must pass: '+(result.stdout||'').slice(-4000)+(result.stderr||''));
    const queue=JSON.parse(result.stdout);assert.equal(queue.pending,3,'all structured/direct/editor pages must be tested');
    assert.deepEqual(queue.results.map(r=>r.id).sort((a,b)=>a-b),[...Object.values(fixture.pages),fixture.editor].sort((a,b)=>a-b));
    for(const row of queue.results){assert.equal(row.ok,true);assert.equal(row.rows.length,6);assert.ok(row.rows.every(spec=>spec.ran>0&&spec.failed===0));}
    for(const id of [...Object.values(fixture.pages),fixture.editor]){
      const r=await fetch(base+'/?rest_route=/taipb/v1/checks/status&post_id='+id,{headers:{Authorization:auth}});assert.equal(r.status,200);const state=await r.json();assert.equal(state.pending,false,JSON.stringify(state));
    }
    console.log('PASS: actual six-spec queue runner and persisted current reports for all three required pages');
    const report={exit_code:0,ok:true,covered_nothing:[],specs:['canary.spec.js','css-complement.spec.js','accessibility.spec.js','load-order.spec.js','css-budget.spec.js','generated-media.spec.js'].map(spec=>({spec,ran:1,failed:0}))};
    const staleEvidence=[];
    const resources=[
      ['source',path.join(process.env.PHASE2_PROJECT_WEB,'wp-content/themes/timberland-starter/functions.php'),'\n// isolated freshness probe\n'],
      ['build',path.join(process.env.PHASE2_PROJECT_WEB,'wp-content/themes/natural-rose/dist/styles.css'),'\n/* isolated freshness probe */\n'],
      ['media',path.join(process.env.PHASE2_PROJECT_WEB,...new URL((await (await fetch(base+'/?rest_route=/wp/v2/media/'+fixture.attachment,{headers:{Authorization:auth}})).json()).source_url).pathname.split('/').filter(Boolean)),'isolated-trailing-image-data'],
      ['reference',path.join(process.env.PHASE2_PROJECT_REFERENCES,'design.json'),'\n '],
    ];
    for(const [category,file,change]of resources){
      const original=fs.readFileSync(file),stat=fs.statSync(file),before=await inputs();const ticket=await beginCheck(base,auth,fixture.pages.structured);
      try{
        fs.appendFileSync(file,change);const after=await inputs();assert.notEqual(before[category],after[category]);assert.equal((await checkStatus(fixture.pages.structured)).pending,true);
        const response=await fetch(base+'/?rest_route=/taipb/v1/checks/report',{method:'POST',headers:{Authorization:auth,'Content-Type':'application/json'},body:JSON.stringify({post_id:fixture.pages.structured,run_id:ticket.run_id,report:{...report,run_id:ticket.run_id}})});
        const body=await response.text();assert.equal(response.status,409,body);assert.match(body,/state changed during the run/);
        staleEvidence.push({category,changed:true,stale_report_refused:true});
      }finally{fs.writeFileSync(file,original);fs.utimesSync(file,stat.atime,stat.mtime);assert.deepEqual(fs.readFileSync(file),original);}
      assert.deepEqual(await inputs(),before,'every measured input restored byte-for-byte');assert.equal((await checkStatus(fixture.pages.structured)).pending,false);
    }
    const settings=await (await fetch(base+'/?rest_route=/wp/v2/settings',{headers:{Authorization:auth}})).json();
    const before=await inputs(),ticket=await beginCheck(base,auth,fixture.pages.structured);
    const setTitle=async title=>{const r=await fetch(base+'/?rest_route=/wp/v2/settings',{method:'POST',headers:{Authorization:auth,'Content-Type':'application/json'},body:JSON.stringify({title})});assert.equal(r.status,200);};
    try{
      await setTitle('Changed synthetic project title');assert.notEqual(before.configuration,(await inputs()).configuration);assert.equal((await checkStatus(fixture.pages.structured)).pending,true);
      const r=await fetch(base+'/?rest_route=/taipb/v1/checks/report',{method:'POST',headers:{Authorization:auth,'Content-Type':'application/json'},body:JSON.stringify({post_id:fixture.pages.structured,run_id:ticket.run_id,report:{...report,run_id:ticket.run_id}})});
      assert.equal(r.status,409);assert.match(await r.text(),/state changed during the run/);staleEvidence.push({category:'configuration',changed:true,stale_report_refused:true});
    }finally{await setTitle(settings.title);}
    assert.deepEqual(await inputs(),before,'configuration restored');assert.equal((await checkStatus(fixture.pages.structured)).pending,false);
    fs.writeFileSync(path.join(output,'project-freshness-controls.json'),JSON.stringify({probe_only_reports:true,controls:staleEvidence},null,2));
    console.log('PASS: actual collector rejects stale source/build/media/reference/configuration reports and restores each resource');

  } finally { await browser.close(); }
})().catch((error) => { console.error(error); process.exitCode = 1; });
