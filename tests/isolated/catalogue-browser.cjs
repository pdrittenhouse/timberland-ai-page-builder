const PJ=require('./project-descriptor.cjs');
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),assert=require('node:assert/strict'),{spawnSync}=require('node:child_process');
const base=process.env.PHASE2_BASE,web=process.env.PHASE2_PROJECT_WEB,out=process.env.PHASE2_OUTPUT;
const fixture=JSON.parse(fs.readFileSync(process.env.PHASE2_FIXTURE));const auth=`Basic ${Buffer.from(`${fixture.user}:${fixture.password}`).toString('base64')}`;
const framework=path.resolve(__dirname,'../../../framework'),plugin=path.resolve(__dirname,'../..');
let assertions=0;function check(value,message){assert.ok(value,message);assertions++;console.log('PASS: '+message);}
async function api(route,method='GET',data){const r=await fetch(base+'/?rest_route='+route,{method,headers:{Authorization:auth,'Content-Type':'application/json'},...(data?{body:JSON.stringify(data)}:{})});const body=await r.json();assert.equal(r.status,200,JSON.stringify(body));return body;}
function command(binary,args,ok=true){const at=args.indexOf('--catalogue');if(binary==='php'&&at>=0){const roots=path.join(out,'catalogue-roots.json');fs.writeFileSync(roots,JSON.stringify({wordpress:web,framework}));args=[...args,'--roots',roots,'--fresh-snapshot',args[at+1].replace(/-catalogue\.json$/,'-snapshot.json')];}const r=spawnSync(binary,args,{encoding:'utf8',maxBuffer:16*1024*1024});if(ok)assert.equal(r.status,0,r.stderr+r.stdout);else assert.notEqual(r.status,0,'negative control must fail');return r;}
function build(snapshot,label,checkFile){const input=path.join(out,label+'-snapshot.json'),file=path.join(out,label+'-catalogue.json');fs.writeFileSync(input,JSON.stringify(snapshot,null,2));const args=[path.join(framework,'src/tools/project-catalogue.mjs'),'--snapshot',input,'--root','wordpress='+web,'--root','framework='+framework,...(checkFile?['--check',checkFile]:['--output',file])];return{file,result:command(process.execPath,args,!checkFile),args};}
const write=(relative,content)=>{const file=path.join(web,relative);fs.mkdirSync(path.dirname(file),{recursive:true});fs.writeFileSync(file,content);return file;};
(async()=>{
 const anon=await fetch(base+'/?rest_route=/taipb/v1/project/catalogue-snapshot');check(anon.status===401||anon.status===403,'anonymous catalogue export refused');
 const initial=await api('/taipb/v1/project/catalogue-snapshot');const first=build(initial,'baseline');const original=JSON.parse(fs.readFileSync(first.file));
 check(Object.keys(original.editor.blocks).length>=48,'actual registered editor blocks captured');
 check(original.developer.patterns.length>=57,'effective developer corpus captured');
 const badge=()=>api('/phase3-fixture/v1/render');
 let rendered=await badge();fs.appendFileSync(path.join(out,'render-provenance.jsonl'),JSON.stringify(rendered)+'\n');check(rendered.source.startsWith(PJ.layout_selected==='physical'?'/web/wp-content/themes/'+PJ.parent+'/'+PJ.vendor_path+'/':'/framework/'),'baseline badge resolves actual framework template ('+PJ.layout_selected+' layout)');
 const inactive=write('wp-content/plugins/phase3-inactive/plugin.php','<?php /* Plugin Name: Inactive fixture */ add_action("init",static function(){register_block_type("phase3/inactive",["title"=>"Inactive"]);});');
 write('wp-content/plugins/phase3-inactive/src/design-system/patterns/01-atoms/inactive/_inactive.tpl.twig','INACTIVE');
 write('wp-content/plugins/phase3-active/plugin.php',`<?php /* Plugin Name: Active catalogue fixture */
 add_filter('timberland/loader/plugin_paths',static function($paths){$paths['atoms']=__DIR__.'/src/design-system/patterns/01-atoms';return $paths;},100);
 add_action('init',static function(){register_block_pattern('core/phase3-active',['title'=>'Active plugin image composition','source'=>'plugin','content'=>'<!-- wp:acf/image {"name":"acf/image","data":{}} /-->']);});`);
 write('wp-content/plugins/phase3-active/src/design-system/patterns/01-atoms/badge/_badge.tpl.twig','PLUGIN {{ badge_content }}');
 const created=await api('/phase3-fixture/v1/activate','POST',{});
 rendered=await badge();fs.appendFileSync(path.join(out,'render-provenance.jsonl'),JSON.stringify(rendered)+'\n');check(rendered.source.includes('/plugins/phase3-active/')&&rendered.html.trim()==='PLUGIN fixture','actual active plugin template wins over framework');
 write('wp-content/themes/'+PJ.parent+'/src/design-system/patterns/01-atoms/badge/_badge.tpl.twig','PARENT {{ badge_content }}');
 rendered=await badge();fs.appendFileSync(path.join(out,'render-provenance.jsonl'),JSON.stringify(rendered)+'\n');check(rendered.source.includes('/themes/'+PJ.parent+'/')&&rendered.html.trim()==='PARENT fixture','actual parent template wins over active plugin');
 write('wp-content/themes/'+PJ.child+'/src/design-system/patterns/01-atoms/badge/_badge.tpl.twig','CHILD {{ badge_content }}');
 rendered=await badge();fs.appendFileSync(path.join(out,'render-provenance.jsonl'),JSON.stringify(rendered)+'\n');check(rendered.source.includes('/themes/'+PJ.child+'/')&&rendered.html.trim()==='CHILD fixture','actual child template wins over parent');
 write('wp-content/themes/'+PJ.child+'/.claude/pattern-index.json',JSON.stringify({patterns:[{template:'src/design-system/patterns/01-atoms/badge/_badge.tpl.twig',guidance:'Child-specific badge contract.'}]}));
 write('wp-content/themes/'+PJ.child+'/src/design-system/patterns/01-atoms/phase3-pill/_phase3-pill.tpl.twig',`{#\n * - pill_label [string] - Visible label.\n #}\n{% include '@atoms/badge/_badge.tpl.twig' with {badge_content:pill_label} %}`);
 write('wp-content/themes/'+PJ.child+'/src/templates/blocks/phase3-pill/block.json',JSON.stringify({apiVersion:3,name:'acf/phase3-pill',title:'Phase 3 Pill',category:'timberland',supports:{jsx:false,inserter:true},acf:{mode:'preview',renderCallback:'Timberland\\Framework\\Blocks::render'}}));
 write('wp-content/themes/'+PJ.child+'/src/templates/blocks/phase3-pill/phase3-pill.twig',`{% include '@atoms/phase3-pill/_phase3-pill.tpl.twig' with {pill_label:'New registered pill'} %}`);
 await api('/taipb/v1/manifest/regenerate','POST',{});
 const fresh=await api('/taipb/v1/project/catalogue-snapshot');
 check(!fresh.editor.blocks['phase3/inactive'],'inactive plugin disk files do not invent registration');
 check(!fresh.developer.patterns.some(p=>p.virtual.includes('/inactive/')),'inactive plugin patterns absent from actual loader');
 check(Boolean(fresh.editor.blocks['acf/phase3-pill']),'new child block discovered after supported registration/regeneration');
 const pillRender=await api('/phase3-fixture/v1/render-pill');check(pillRender.html.includes('CHILD New registered pill'),'newly registered block renders through its actual ACF consumer and effective child pattern');
 check(fresh.editor.synced_patterns.some(p=>p.post_id===created.synced)&&!fresh.editor.synced_patterns.some(p=>p.post_id===created.unsynced),'synced content is distinct from unsynced wp_block posts');
 check(fresh.editor.registered_patterns.find(p=>p.name==='core/phase3-active').provenance==='plugin','pattern provenance comes from registry, not core namespace');
 const stale=build(fresh,'stale-control',first.file);check(stale.result.stderr.includes('stale'),'old catalogue rejected against fresh registry/loader snapshot');
 const final=build(fresh,'effective');const catalogue=JSON.parse(fs.readFileSync(final.file));
 const entry=catalogue.developer.patterns.find(p=>p.id==='twig:@atoms/badge/_badge.tpl.twig');
 check(entry.source.owner.tier==='child'&&entry.candidates.length===4,'all four real template tiers retained with child winner');
 check(entry.guidance.text==='Child-specific badge contract.','child guidance overrides just that component');
 check(catalogue.developer.patterns.find(p=>p.name==='grid~2-col').guidance.text!==null,'unrelated inherited guidance survives partial child index');
 check(entry.schema===null&&entry.schema_candidates.length>0,'missing effective-owner schema is explicit; baseline schema remains inspectable');
 const pill=catalogue.developer.patterns.find(p=>p.name==='phase3-pill');
 check(pill.composes.includes(entry.id)&&pill.used_by.includes('block:acf/phase3-pill'),'new pattern and actual block consumer join effective composition graph');
 const documentHash=crypto.createHash('sha256').update(fs.readFileSync(final.file)).digest('hex');
 const retrieve=(args)=>JSON.parse(command('php',[path.join(plugin,'tools/project/plan.php'),'--catalogue',final.file,...args]).stdout);
 const editor=retrieve(['--query','','--surface','editor','--limit','1']);
 check(editor.matches.length===1&&editor.next_offset===1&&!editor.absence_established,'offline editor browse is bounded and never establishes absence');
 const developer=retrieve(['--query','','--surface','developer','--limit','24']);
 check(developer.matches.length>0&&developer.matches.every(row=>row.id.startsWith('twig:')),'developer retrieval stays separate from editor vocabulary');
 check(retrieve(['--detail',pill.id]).composes.includes(entry.id),'on-demand detail exposes effective composition');
 const badLimit=command('php',[path.join(plugin,'tools/project/plan.php'),'--catalogue',final.file,'--query','','--limit','25'],false);
 check(badLimit.stderr.includes('Invalid bounded catalogue query'),'invalid retrieval bound refused by actual offline CLI');

 const checks=['render','visual','accessibility','performance','contract'].map(kind=>({kind,description:`Verify ${kind} for this exact region and reference.`}));
 const reusable={id:'existing-image',surface:'editor',intent:'Use the available image block',strategy:'configure',rationale:'Its existing image fields express the reference.',considered:[{id:'block:acf/image',reason:'Registered image block supports the required asset.'}],selected:['block:acf/image'],assets:['Map the confirmed image attachment.'],interactions:[],acceptance_checks:checks};
 const novel={id:'new-component',surface:'editor',intent:'A new pill/image comparison component',strategy:'create-new',rationale:'Existing components were reviewed; new interaction needs development.',considered:[{id:'block:acf/image',reason:'No comparison interaction.'},{id:pill.id,reason:'Reuse the pill primitive for its label.'}],selected:[],development_tier:'child',gap:'A keyboard-operated comparison interaction and its editor configuration are absent.',assets:['Approved comparison images'],interactions:['Keyboard-operated comparison control'],acceptance_checks:[...checks,{kind:'functional',description:'Operate comparison with keyboard and pointer.'}]};
 for(const [label,regions]of [['reusable',[reusable]],['development',[reusable,novel]]]){
  const request=path.join(out,label+'-request.json'),output=path.join(out,label+'-plan.json');fs.writeFileSync(request,JSON.stringify({catalogue_sha256:documentHash,scope:'section',regions}));
  command('php',[path.join(plugin,'tools/project/plan.php'),'--catalogue',final.file,'--request',request,'--output',output]);
  const plan=JSON.parse(fs.readFileSync(output));check(plan.authorization==='none'&&plan.requires_development===(label==='development'),'actual '+label+' matching plan has correct advisory handoff');
 }
 // On-disk source mutation must invalidate a build even when a caller reuses its old snapshot.
 const changed=path.join(web,'wp-content/themes/'+PJ.child+'/src/design-system/patterns/01-atoms/badge/_badge.tpl.twig'),bytes=fs.readFileSync(changed);
 try{fs.appendFileSync(changed,' changed');const control=spawnSync(process.execPath,final.args,{encoding:'utf8'});check(control.status!==0&&control.stderr.includes('Source changed'),'changed source refuses stale snapshot');}finally{fs.writeFileSync(changed,bytes);}
 fs.writeFileSync(path.join(out,'catalogue-acceptance.json'),JSON.stringify({ok:true,assertions,real_site_changes:false,paid_model_calls:0},null,2));
 console.log('PASS: '+assertions+' actual project catalogue and matching assertions');
})().catch(e=>{console.error(e);process.exitCode=1;});
