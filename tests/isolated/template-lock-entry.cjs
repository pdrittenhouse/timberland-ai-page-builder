// Developer-declared InnerBlocks lock control (disposable WordPress, real scoped-edit REST route, real acf/button and acf/table).
// No browser and no model call: plain HTTP against the runner's loopback proxy with the disposable administrator.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const base=process.env.PHASE2_BASE,out=process.env.PHASE2_OUTPUT;
const fixture=JSON.parse(fs.readFileSync(process.env.PHASE2_FIXTURE));const auth=`Basic ${Buffer.from(`${fixture.user}:${fixture.password}`).toString('base64')}`;
let assertions=0;const survey=[];
function check(v,n){assert.ok(v,n);assertions++;console.log('PASS: '+n);}
async function raw(route,body,headers={}){const r=await fetch(base+'/?rest_route='+route,{method:'POST',headers:{Authorization:auth,'Content-Type':'application/json',...headers},body:JSON.stringify(body)});let d;const t=await r.text();try{d=JSON.parse(t);}catch(e){d={unparsable:t.slice(0,400)};}return {status:r.status,data:d};}
async function request(route,body,expected=200){const r=await raw(route,body);assert.equal(r.status,expected,route+' '+JSON.stringify(r.data).slice(0,600));return r.data;}
const api=(op,body,status=200)=>request('/taipb/v1/project/edits/'+op,body,status);
const inspect=id=>request('/tlock-fixture/v1/inspect',{post_id:id});
const context=id=>api('context',{post_id:id,resource_ids:[]});
const LOCK=/Human block lock/;
const button=label=>({block:'acf/button',data:{hide_label:false},children:[{block:'acf/button-text',data:{button_text:label}}]});
const cell=t=>({block:'acf/table-cell',data:{}});
const section=b=>({block:b,children:[{block:'acf/table-row',children:[cell(),cell()]}]});
const table=()=>({block:'acf/table',data:{},children:[section('acf/table-head'),section('acf/table-body'),section('acf/table-foot')]});
async function makePage(title,blocks){const c=await context(0);const p=await api('prepare',{context_id:c.context_id,changes:[],content:{op:'replace-page',block_tree:{blocks}},create:{post_type:'page',title,logical_id:'tl-'+title.replace(/\W+/g,'-').toLowerCase()}});const a=await api('apply',{plan_id:p.plan_id});await request('/tlock-fixture/v1/track',{post_id:a.post_id});return a.post_id;}
const attrsOf=(content,name)=>{const m=content.match(new RegExp('<!-- wp:'+name.replace('/','\\/')+' (\\{.*?\\}) (/)?-->','s'));return m?JSON.parse(m[1]):{};};
// One probe: prepare (and, if prepare is not refused, apply) one operation against a fresh page, then record what is stored.
async function probe(id,label,page,pick,op,tree,expectation){
 const before=await inspect(page);const c=await context(page);const t=pick(c.targets);if(!t)throw new Error('target missing for '+label);
 const body={context_id:c.context_id,changes:[],content:{op,target_id:t.id,expected_tree_sha256:t.tree_sha256,...(tree?{block_tree:tree}:{})}};
 const prep=await raw('/taipb/v1/project/edits/prepare',body);let applied=null;
 if(prep.status===200)applied=await raw('/taipb/v1/project/edits/apply',{plan_id:prep.data.plan_id});
 const after=await inspect(page);
 const row={id,label,op,target:t.block,prepare_status:prep.status,message:prep.status===200?null:prep.data.message,apply_status:applied?applied.status:null,stored_changed:before.sha256!==after.sha256,revisions_before:before.revisions,revisions_after:after.revisions,expectation};
 survey.push(row);return row;
}
(async()=>{
 const reg=await request('/tlock-fixture/v1/registry',{});fs.writeFileSync(path.join(out,'registry.json'),JSON.stringify(reg,null,2)+'\n');
 for(const n of['acf/button','acf/table','acf/button-text','acf/table-head'])check(reg[n].registered,'the real block type '+n+' is registered in the disposable WordPress');
 for(const n of['acf/button','acf/table'])check(reg[n].supports&&reg[n].supports.timberlandInnerBlocks&&reg[n].supports.timberlandInnerBlocks.templateLock==='all','the registered '+n+' block type exposes the canonical declaration supports.timberlandInnerBlocks.templateLock=all');
 // Pages created through the real assembler and apply route: the saved markup is what a person or agent would later edit.
 const btnPage=await makePage('Button lock',[button('Go')]);const tblPage=await makePage('Table lock',[table()]);
 const bc=(await inspect(btnPage)).content,tc=(await inspect(tblPage)).content;fs.writeFileSync(path.join(out,'stored-button.html'),bc);fs.writeFileSync(path.join(out,'stored-table.html'),tc);
 check(/<!-- wp:acf\/button /.test(bc)&&/<!-- wp:acf\/button-text /.test(bc)&&/<!-- wp:acf\/table /.test(tc)&&/<!-- wp:acf\/table-head /.test(tc),'the stored pages contain the real acf/button, acf/button-text, acf/table and acf/table-head blocks');
 check(!('templateLock' in attrsOf(bc,'acf/button'))&&!('templateLock' in attrsOf(tc,'acf/table')),'the saved markup carries NO templateLock attribute: any lock on these blocks exists only as a developer declaration');
 const ctxB=await context(btnPage),ctxT=await context(tblPage);
 const byName=(c,n)=>c.targets.filter(t=>t.block===n);
 const note={blocks:[{block:'acf/button-text',data:{button_text:'Extra'}}]};
 const probes=[
  ['button-append','append a child into acf/button',btnPage,ts=>ts.find(t=>t.block==='acf/button'),'append',note,'refused'],
  ['button-insert-after','insert a sibling after the acf/button-text child',btnPage,ts=>ts.find(t=>t.block==='acf/button-text'),'insert-after',note,'refused'],
  ['button-insert-before','insert a sibling before the acf/button-text child',btnPage,ts=>ts.find(t=>t.block==='acf/button-text'),'insert-before',note,'refused'],
  ['button-replace-child','replace the acf/button-text child (removal of a locked child)',btnPage,ts=>ts.find(t=>t.block==='acf/button-text'),'replace',{blocks:[{block:'core/paragraph',content:'x'}]},'refused'],
  ['table-append','append a section into acf/table',tblPage,ts=>ts.find(t=>t.block==='acf/table'),'append',{blocks:[section('acf/table-body')]},'refused'],
  ['table-insert-after','insert a section after acf/table-head',tblPage,ts=>ts.find(t=>t.block==='acf/table-head'),'insert-after',{blocks:[section('acf/table-body')]},'refused'],
  ['table-replace-section','replace acf/table-body (removal of a locked section)',tblPage,ts=>ts.find(t=>t.block==='acf/table-body'),'replace',{blocks:[section('acf/table-head')]},'refused'],
  ['table-reorder-by-replace','replace acf/table with its sections reordered (foot, body, head)',tblPage,ts=>ts.find(t=>t.block==='acf/table'),'replace',{blocks:[{block:'acf/table',data:{},children:[section('acf/table-foot'),section('acf/table-body'),section('acf/table-head')]}]},'refused'],
  ['button-replace-restructured','replace acf/button with a second child added',btnPage,ts=>ts.find(t=>t.block==='acf/button'),'replace',{blocks:[{block:'acf/button',data:{hide_label:false},children:[{block:'acf/button-text',data:{button_text:'A'}},{block:'acf/button-text',data:{button_text:'B'}}]}]},'refused'],
 ];
 // Every probe runs against a FRESH page so an accepted bypass cannot change what the next probe sees.
 const results=[];
 for(const [id,label,page,pick,op,tree,exp] of probes){
  const fresh=page===btnPage?await makePage('Fresh '+id,[button('Go')]):await makePage('Fresh '+id,[table()]);
  results.push(await probe(id,label,fresh,pick,op,tree,exp));
 }
 fs.writeFileSync(path.join(out,'template-lock-survey.json'),JSON.stringify(survey,null,2)+'\n');
 for(const r of results){console.log(JSON.stringify(r));}
 // Nested declared locks (the reproduction for same-type replacement): a declared-lock container whose descendant is ANOTHER declared-lock block, and an unlocked container that holds one.
 const nestedTable=(label,extraText)=>({block:'acf/table',data:{},children:[section('acf/table-head'),{block:'acf/table-body',children:[{block:'acf/table-row',children:[{block:'acf/table-cell',data:{},children:[extraText?{block:'acf/button',data:{hide_label:false},children:[{block:'acf/button-text',data:{button_text:label}},{block:'acf/button-text',data:{button_text:extraText}}]}:button(label)]},cell()]}]},section('acf/table-foot')]});
 const group=b=>({block:'acf/button-group',data:{},children:[b]});
 const nested=[
  ['nested-table-button-gains-child','replace acf/table (declared) whose nested acf/button (declared) gains a second child',()=>[nestedTable('Go')],ts=>ts.find(t=>t.block==='acf/table'),{blocks:[nestedTable('Go','Second')]}],
  ['nested-table-button-loses-child','replace acf/table (declared) whose nested acf/button loses its only child',()=>[nestedTable('Go')],ts=>ts.find(t=>t.block==='acf/table'),{blocks:[{...nestedTable('Go'),children:nestedTable('Go').children.map(c=>c.block==='acf/table-body'?{block:'acf/table-body',children:[{block:'acf/table-row',children:[{block:'acf/table-cell',data:{},children:[{block:'acf/button',data:{hide_label:false},children:[]}]},cell()]}]}:c)}]}],
  ['nested-group-button-gains-child','replace an UNLOCKED acf/button-group whose nested declared acf/button gains a second child',()=>[group(button('Go'))],ts=>ts.find(t=>t.block==='acf/button-group'),{blocks:[group({block:'acf/button',data:{hide_label:false},children:[{block:'acf/button-text',data:{button_text:'Go'}},{block:'acf/button-text',data:{button_text:'Second'}}]})]}],
 ];
 for(const [id,label,mk,pick,tree] of nested){const fresh=await makePage('Fresh '+id,mk());results.push(await probe(id,label,fresh,pick,'replace',tree,'refused'));}
 // The same nested pages still accept a same-structure replacement that only changes content, and the change is stored.
 const nestedOk=await makePage('Nested allowed',[nestedTable('Go')]);let nc=await context(nestedOk);const nt=nc.targets.find(t=>t.block==='acf/table');
 await api('prepare',{context_id:nc.context_id,changes:[],content:{op:'replace',target_id:nt.id,expected_tree_sha256:nt.tree_sha256,block_tree:{blocks:[nestedTable('Renamed label')]}}}).then(async pr=>{await api('apply',{plan_id:pr.plan_id});});
 const nestedStored=(await inspect(nestedOk)).content;fs.writeFileSync(path.join(out,'stored-nested-table.html'),nestedStored);
 check(/Renamed label/.test(nestedStored)&&(nestedStored.match(/<!-- wp:acf\/button-text /g)||[]).length===1&&/<!-- wp:acf\/table /.test(nestedStored),'ALLOWED: replacing the declared acf/table with the SAME nested structure and new content is accepted and stored');
 // Allowed edits: data-only updates and a same-structure replacement are still accepted, and are applied to the stored markup.
 const okPage=await makePage('Allowed edits',[button('Go'),table()]);
 let c=await context(okPage);const btn=byName(c,'acf/button')[0],bt=byName(c,'acf/button-text')[0],tb=byName(c,'acf/table')[0];
 let p=await api('prepare',{context_id:c.context_id,changes:[],content:{op:'update',target_id:bt.id,expected_tree_sha256:bt.tree_sha256,block_tree:{blocks:[{block:'acf/button-text',data:{button_text:'Changed label'}}]}}});await api('apply',{plan_id:p.plan_id});
 let s=(await inspect(okPage)).content;check(/Changed label/.test(s),'ALLOWED: a data-only update of the locked acf/button-text child is accepted and stored');
 c=await context(okPage);const tb2=byName(c,'acf/table')[0];p=await api('prepare',{context_id:c.context_id,changes:[],content:{op:'update',target_id:tb2.id,expected_tree_sha256:tb2.tree_sha256,block_tree:{blocks:[{block:'acf/table',data:{table_striped:true}}]}}});await api('apply',{plan_id:p.plan_id});
 s=(await inspect(okPage)).content;check(/"table_striped"\s*:\s*true/.test(JSON.stringify(attrsOf(s,'acf/table')))||/table_striped/.test(s),'ALLOWED: a data-only update of the declared-locked acf/table is accepted and stored');
 check((s.match(/<!-- wp:acf\/table-head /g)||[]).length===1&&(s.match(/<!-- wp:acf\/table-body /g)||[]).length===1&&(s.match(/<!-- wp:acf\/table-foot /g)||[]).length===1,'ALLOWED: the table keeps its three sections after the data-only update');
 c=await context(okPage);const b3=byName(c,'acf/button')[0];p=await api('prepare',{context_id:c.context_id,changes:[],content:{op:'replace',target_id:b3.id,expected_tree_sha256:b3.tree_sha256,block_tree:{blocks:[button('Rebuilt')]}}});await api('apply',{plan_id:p.plan_id});
 s=(await inspect(okPage)).content;check(/Rebuilt/.test(s)&&(s.match(/<!-- wp:acf\/button-text /g)||[]).length===1,'ALLOWED: replacing the acf/button with the same child structure is accepted and stored');
 // A saved attribute cannot loosen what the developer declared.
 const looseId=await makePage('Loosened',[button('Go')]);await request('/tlock-fixture/v1/set-attrs',{post_id:looseId,block:'acf/button',attrs:{templateLock:false}});
 const loose=await probe('button-append-saved-false','append into acf/button whose saved markup says templateLock:false',looseId,ts=>ts.find(t=>t.block==='acf/button'),'append',note,'refused');results.push(loose);
 // Saved human lock semantics stay as before on an ordinary core container.
 const grp=await makePage('Saved lock',[{block:'acf/section',children:[{block:'acf/row',children:[{block:'acf/column',data:{col_width:1,col_width_0_breakpoint:'lg',col_width_0_width:'12'},children:[]}]}]}]);await request('/tlock-fixture/v1/set-attrs',{post_id:grp,block:'acf/section',attrs:{templateLock:'all'}});
 const gl=await probe('saved-section-append','append into an acf/section with a SAVED templateLock all (existing semantics)',grp,ts=>ts.find(t=>t.block==='acf/section'),'append',{blocks:[{block:'acf/row'}]},'refused');results.push(gl);
 fs.writeFileSync(path.join(out,'template-lock-survey.json'),JSON.stringify(survey,null,2)+'\n');
 // The assertions the controls depend on. A bypass fails here with the offending operation named.
 const failures=[];
 for(const r of results){const ok=r.prepare_status===409&&LOCK.test(r.message||'')&&!r.stored_changed&&r.revisions_before===r.revisions_after;if(ok)check(true,`REFUSED with the lock-specific error and stored bytes and revisions unchanged: ${r.label}`);else failures.push(r);}
 if(failures.length){console.log('FAILED (lock not enforced): '+failures.map(f=>f.id+' prepare='+f.prepare_status+' apply='+f.apply_status+' stored_changed='+f.stored_changed).join('; '));}
 assert.equal(failures.length,0,'every declared-lock violation must be refused; bypassed: '+failures.map(f=>f.id).join(', '));
 console.log('PASS: '+assertions+' template-lock assertions');
})().catch(e=>{console.error(e&&e.stack||e);process.exit(1);});
