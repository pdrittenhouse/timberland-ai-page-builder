#!/usr/bin/env node
// Controls for the Node build supervision in build-budget.cjs. They run the REAL exported helper (runSupervised/runBuild/assertBuild/sweepOwned) with shortened,
// test-only budgets (outer 2 s, grace 1 s); the 1800/120/60 s production budget and the 900 s worker limit are not touched.
//   node tests/isolated/build-supervision-control.cjs --out <empty dir>      (exit 0 = every control held)
// A normal | B non-zero | C cooperative timeout | D SIGTERM ignored (hard stop) | E SIGTERM handler exits 0 | F partial output | G spawn failure
// H no surviving child / process group (and owned Docker resources removed, unrelated ones kept) | I every caller rejects timeout outcomes
process.env.TAIPB_BUILD_SUPERVISION_TEST='1';
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),{spawnSync}=require('node:child_process');
const b=require('./build-budget.cjs');
const outIndex=process.argv.indexOf('--out');if(outIndex<0)throw new Error('--out <empty dir> is required');
const out=path.resolve(process.argv[outIndex+1]);fs.mkdirSync(out,{recursive:true});if(fs.readdirSync(out).length)throw new Error('--out must be empty');
const OUTER=2000,GRACE=1000,ALLOWANCE=2500; // ALLOWANCE: scheduling slack for a loaded host (SIGKILL + pipe close + group poll)
const T={outerMs:OUTER,graceMs:GRACE};
const results=[];let failed=0;
const ok=(condition,message,detail)=>{results.push({control:message,passed:Boolean(condition),detail:detail===undefined?null:detail});console.log((condition?'CONTROL PASS: ':'CONTROL FAIL: ')+message);if(!condition){failed++;console.log('  detail: '+JSON.stringify(detail));}};
const node=(code,extra={})=>b.runSupervised(process.execPath,['-e',code],process.env,{test:T,maxBuffer:extra.maxBuffer,sweep:extra.sweep});
const gone=(pid)=>{try{process.kill(pid,0);return false;}catch(e){return e.code==='ESRCH';}};
const groupGone=(pgid)=>{try{process.kill(-pgid,0);return false;}catch(e){return e.code==='ESRCH';}};
const docker=(args)=>spawnSync('docker',args,{encoding:'utf8',timeout:60000});
const listContainers=()=>new Set(docker(['ps','-aq']).stdout.split(/\s+/).filter(Boolean));

(async()=>{
 // A: normal completion
 let r=await node("console.log('done-A');console.error('err-A')");
 ok(r.ok===true&&r.status===0&&!r.outer_timeout&&r.stdout.includes('done-A')&&r.stderr.includes('err-A')&&r.owned_resources===null,'A: a normal build completes ok with status 0, both streams retained, no sweep',{ok:r.ok,status:r.status});
 // B: non-zero child
 r=await node("console.log('before-B');process.exit(3)");
 ok(r.ok===false&&r.status===3&&r.child_exit_status===3&&!r.outer_timeout&&r.stdout.includes('before-B'),'B: a non-zero child exit is a failure and keeps its status',{ok:r.ok,status:r.status});
 // C: cooperative timeout (exits non-zero on SIGTERM)
 r=await node("console.log('partial-C');console.error('partial-C-err');process.on('SIGTERM',()=>process.exit(143));setInterval(()=>{},1000)");
 ok(r.ok===false&&r.outer_timeout===true&&r.status===124&&r.error==='ETIMEDOUT'&&!r.hard_killed&&r.elapsed_ms>=OUTER&&r.elapsed_ms<OUTER+ALLOWANCE,'C: a cooperative child is stopped by SIGTERM at the outer deadline and the run is a timeout failure, not hard-killed ('+Math.round(r.elapsed_ms)+' ms; outer '+OUTER+' ms)',{elapsed_ms:r.elapsed_ms,status:r.status,hard_killed:r.hard_killed,child_exit_status:r.child_exit_status});
 ok(r.stdout.includes('partial-C')&&r.stderr.includes('partial-C-err'),'F: partial stdout and stderr of a timed-out run are retained (cooperative case)',{stdout:r.stdout,stderr:r.stderr});
 // D: SIGTERM ignored -> SIGKILL of the group after the grace period
 let pidFile=path.join(out,'D-pids.json');
 r=await node("const fs=require('fs');process.on('SIGTERM',()=>{});const g=require('child_process').spawn(process.execPath,['-e',\"process.on('SIGTERM',()=>{});setInterval(()=>{},1000)\"],{stdio:'ignore'});fs.writeFileSync("+JSON.stringify(pidFile)+",JSON.stringify({leader:process.pid,grandchild:g.pid}));console.log('partial-D');setInterval(()=>{},1000)");
 const pids=JSON.parse(fs.readFileSync(pidFile,'utf8'));
 ok(r.ok===false&&r.outer_timeout===true&&r.hard_killed===true&&r.status===124&&r.child_exit_signal==='SIGKILL'&&r.elapsed_ms>=OUTER+GRACE&&r.elapsed_ms<OUTER+GRACE+ALLOWANCE,'D: a child (and grandchild) that ignore SIGTERM are hard-killed at outer + grace, within the scheduling allowance ('+Math.round(r.elapsed_ms)+' ms; outer '+OUTER+' + grace '+GRACE+' = '+(OUTER+GRACE)+' ms, bound '+(OUTER+GRACE+ALLOWANCE)+' ms)',{elapsed_ms:r.elapsed_ms,bound_ms:OUTER+GRACE+ALLOWANCE,hard_killed:r.hard_killed,signal:r.child_exit_signal});
 ok(gone(pids.leader)&&gone(pids.grandchild)&&groupGone(pids.leader),'H: after the hard stop neither the child, its grandchild nor the process group survives',pids);
 ok(r.stdout.includes('partial-D'),'F: partial output is retained after a hard kill',{stdout:r.stdout});
 // E: SIGTERM handler that exits 0 is still a timeout failure
 r=await node("console.log('partial-E');process.on('SIGTERM',()=>{console.log('cleanup-E');process.exit(0)});setInterval(()=>{},1000)");
 ok(r.ok===false&&r.outer_timeout===true&&r.child_exit_status===0&&r.status===124&&r.error==='ETIMEDOUT','E: a SIGTERM handler that exits 0 is STILL reported as a timeout failure (status 124, child exit 0 kept separately; '+Math.round(r.elapsed_ms)+' ms)',{ok:r.ok,status:r.status,child_exit_status:r.child_exit_status,error:r.error});
 ok(r.stdout.includes('partial-E')&&r.stdout.includes('cleanup-E'),'F: output written before and during the stop is retained (handler case)',{stdout:r.stdout});
 // G: spawn failure (both a missing command and an unreadable one)
 r=await b.runSupervised('/nonexistent/taipb-build-command',[],process.env,{test:T});
 ok(r.ok===false&&r.error==='ENOENT'&&r.spawn_error&&r.status!==0&&r.elapsed_ms<OUTER,'G: a spawn failure resolves promptly as a failure with the error code and message',{error:r.error,status:r.status,elapsed_ms:r.elapsed_ms});
 // output-size protection still holds
 r=await node("process.stdout.write('x'.repeat(200000));setInterval(()=>{},1000)",{maxBuffer:50000});
 ok(r.ok===false&&r.output_truncated===true&&r.error==='ENOBUFS'&&r.stdout.length<=50000,'the output-size limit still stops the build and keeps what was received',{truncated:r.output_truncated,length:r.stdout.length,error:r.error});
 // H: a wrapper that exits 0 but leaves a process behind is a failure and the leftover is killed
 pidFile=path.join(out,'H-leak.json');
 r=await node("const fs=require('fs');const g=require('child_process').spawn(process.execPath,['-e','setInterval(()=>{},1000)'],{stdio:'ignore'});fs.writeFileSync("+JSON.stringify(pidFile)+",JSON.stringify({grandchild:g.pid}));setTimeout(()=>process.exit(0),300)");
 const leak=JSON.parse(fs.readFileSync(pidFile,'utf8'));
 ok(r.ok===false&&r.leaked_group===true&&gone(leak.grandchild),'H: a build that exits 0 but leaves a process in its group is a failure and the leftover is killed',{ok:r.ok,leaked_group:r.leaked_group,status:r.status});
 // H (docker): an owned labelled container+network of a hard-killed run are removed and verified; unrelated resources are never touched
 const pins=JSON.parse(fs.readFileSync(path.resolve(__dirname,'../../../framework/src/tools/project-promotion/runtime-images.json'),'utf8'));const image=pins.build_node;
 const decoy='taipb-sup-decoy-'+process.pid,other='taipb-sup-othertoken-'+process.pid;
 const before=listContainers();
 let dockerOk=docker(['version','--format','{{.Server.Version}}']).status===0;
 ok(dockerOk,'docker is available for the owned-resource controls');
 if(dockerOk){
  try{
   assert.equal(docker(['run','-d','--name',decoy,'--label','unrelated=1','--entrypoint','node',image,'-e','setInterval(()=>{},1000)']).status,0);
   assert.equal(docker(['run','-d','--name',other,'--label',b.OWNER_LABEL+'=ffffffffffffffffffffffff','--entrypoint','node',image,'-e','setInterval(()=>{},1000)']).status,0);
   const mine='const {spawnSync}=require("child_process");const t=process.env.TAIPB_BUILD_OWNER_TOKEN,l="'+b.OWNER_LABEL+'="+t;process.on("SIGTERM",()=>{});'
    +'spawnSync("docker",["network","create","--label",l,"taipb-sup-net-"+t]);spawnSync("docker",["run","-d","--name","taipb-sup-owned-"+t,"--label",l,"--entrypoint","node","'+image+'","-e","setInterval(()=>{},1000)"]);console.log("owned-created");setInterval(()=>{},1000)';
   r=await node(mine);
   const token=r.owner_token,after=docker(['ps','-a','--format','{{.Names}}']).stdout.split(/\s+/);
   ok(r.hard_killed===true&&r.ok===false&&r.owned_resources&&r.owned_resources.checked===true&&r.owned_resources.unresolved.length===0&&r.owned_resources.removed.some((x)=>x.kind==='container')&&r.owned_resources.removed.some((x)=>x.kind==='network'),'H: the owned container and network of the hard-killed run were removed and the re-check found none left',r.owned_resources);
   ok(!after.includes('taipb-sup-owned-'+token)&&after.includes(decoy)&&after.includes(other),'H: only the owned container is gone; an unrelated decoy and a container labelled with ANOTHER token survive',{after:after.filter((n)=>n.startsWith('taipb-sup'))});
  }finally{docker(['rm','-f',decoy,other]);}
  const remaining=[...listContainers()].filter((id)=>!before.has(id));
  ok(remaining.length===0,'H: no container created by these controls remains',remaining);
 }
 // Unresolved resources are REPORTED, never assumed gone (injected docker runner: removal fails / docker unavailable)
 const fake=(script)=>(cmd,args)=>script(args);
 let rep=b.sweepOwned('aa',fake((a)=>a[0]==='ps'?{status:0,stdout:'c1\n'}:a[0]==='network'&&a[1]==='ls'?{status:0,stdout:''}:{status:1,stdout:'',stderr:'denied'}));
 ok(rep.unresolved.some((u)=>u.id==='c1')&&rep.checked===true,'a container that cannot be removed is reported as unresolved (not silently dropped)',rep);
 rep=b.sweepOwned('aa',fake(()=>({status:1,error:new Error('no docker')})));
 ok(rep.checked===false&&rep.unresolved.length===2,'when docker cannot be queried the report says absence is NOT established',rep);
 // I: every caller rejects timeouts: shared helper behaviour + each caller's source
 let threw=null;try{b.assertBuild(await node("process.on('SIGTERM',()=>process.exit(0));setInterval(()=>{},1000)"),'timeout-exit0');}catch(e){threw=e;}
 ok(threw&&/TIMEOUT/.test(threw.message)&&threw.buildResult.child_exit_status===0,'I: assertBuild rejects a timed-out run even though the child exited 0',{message:threw&&threw.message.slice(0,120)});
 threw=null;try{b.assertBuild(await node("process.exit(0)"),'fine');}catch(e){threw=e;}
 ok(threw===null,'I: assertBuild accepts only a completed run');
 const callers=['handoff-chain.cjs','review-browser.cjs','editing-browser.cjs','performance-entry.cjs'];
 const verdicts={};
 for(const name of callers){
  const src=fs.readFileSync(path.join(__dirname,name),'utf8');
  const calls=src.match(/await\s+require\('\.\/build-budget\.cjs'\)\.runBuild\(/g)||[];
  const raw=src.match(/(?<!await\s)require\('\.\/build-budget\.cjs'\)\.runBuild\(/g)||[];
  const asserts=src.match(/require\('\.\/build-budget\.cjs'\)\.assertBuild\(/g)||[];
  const statusOnly=/(?:built|build)\.status\s*,\s*0/.test(src);
  verdicts[name]={awaited_calls:calls.length,unawaited_calls:raw.length,assertBuild_calls:asserts.length,status_only_check:statusOnly};
  ok(calls.length>=1&&raw.length===0&&asserts.length>=calls.length&&!statusOnly,'I: '+name+' awaits runBuild and rejects through assertBuild (no bare status===0 acceptance)',verdicts[name]);
 }

 // Each caller's OWN build-handling statements (extracted from its source) are executed against a substitute build command under the shortened test budget:
 // a build that hangs and then exits 0 on SIGTERM must make the caller's code THROW; a build that completes must not.
 const AsyncFunction=Object.getPrototypeOf(async function(){}).constructor;
 const inert=new Proxy(function(){},{get:(t,k)=>k===Symbol.toPrimitive?()=>'':k==='then'?undefined:inert,apply:()=>inert,construct:()=>inert});
 const callerSnippet=async(name,scenario)=>{
  const src=fs.readFileSync(path.join(__dirname,name),'utf8');
  const m=/(?:(?:const|let)\s+)?(\w+)=await require\('\.\/build-budget\.cjs'\)\.runBuild\([\s\S]*?require\('\.\/build-budget\.cjs'\)\.assertBuild\(\1,'[^']*'\);/.exec(src);
  if(!m)return {extracted:false};
  const shim={...b,runBuild:(builder,env,options={})=>b.runBuild(builder,env,{...options,test:{outerMs:OUTER,graceMs:GRACE,command:process.execPath,args:['-e',scenario]}})};
  const known={require:(id)=>id==='./build-budget.cjs'?shim:require(id),path:{join:(...a)=>a.map(String).join('/'),resolve:(...a)=>a.map(String).join('/'),dirname:(x)=>String(x)},fs:{...fs,writeFileSync:()=>{},copyFileSync:()=>{},cpSync:()=>{},mkdirSync:()=>{}},save:()=>{},__dirname,assert};
  const scope=new Proxy({},{has:(t,k)=>typeof k==='string',get:(t,k)=>k===Symbol.unscopables?undefined:k in known?known[k]:k in globalThis?globalThis[k]:inert,set:(t,k,v)=>{known[k]=v;return true;}});
  try{await new AsyncFunction('scope','with(scope){'+m[0]+'}')(scope);return {extracted:true,threw:false};}
  catch(e){return {extracted:true,threw:true,message:String(e.message).split('\n')[0]};}
 };
 for(const name of callers){
  const hung=await callerSnippet(name,"process.on('SIGTERM',()=>process.exit(0));setInterval(()=>{},1000)");
  const fine=await callerSnippet(name,"console.log('built')");
  ok(hung.extracted&&hung.threw&&/TIMEOUT/.test(hung.message)&&fine.extracted&&!fine.threw,'I: '+name+' - its own build handling THROWS for a hung build whose SIGTERM handler exits 0, and does not throw for a completed build',{hung,fine});
 }
 // negative control: the old caller pattern is detected by the same check
 const old="const built=require('./build-budget.cjs').runBuild(x,y);assert.equal(built.status,0,built.stdout);";
 ok(!((old.match(/await\s+require\('\.\/build-budget\.cjs'\)\.runBuild\(/g)||[]).length>=1)&&/(?:built|build)\.status\s*,\s*0/.test(old),'I (negative control): the previous spawnSync-era caller pattern fails the same check');
 fs.writeFileSync(path.join(out,'build-supervision-control.json'),JSON.stringify({controls:results,passed:results.filter((x)=>x.passed).length,failed,budget_test:{outer_ms:OUTER,grace_ms:GRACE,allowance_ms:ALLOWANCE},production_budget:b.budget(),callers:verdicts,image:fs.existsSync?undefined:undefined},null,2)+'\n');
 console.log('BUILD SUPERVISION CONTROL TOTAL: '+results.filter((x)=>x.passed).length+' passed, '+failed+' failed');
 process.exit(failed?1:0);
})().catch((e)=>{console.error(e);process.exit(2);});
