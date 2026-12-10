// Node callers of the contained development build use the SAME budget file as the Python callers (build-budget.json) and ENFORCE the same two deadlines themselves:
//   1. at the outer deadline (end_to_end_seconds + outer_slack_seconds) the builder's whole process group is sent SIGTERM (the builder removes its own labelled resources and
//      writes its timing file on it);
//   2. interrupt_grace_seconds later every process still in that group is sent SIGKILL.
// An operation that hit either deadline is ALWAYS a failure (ok:false, status 124) even when the child then exited 0: the actual child exit is kept separately.
// After a forced stop the resources labelled for THIS invocation are looked up and removed, then looked up again; anything still present is reported, never assumed gone.
const fs=require('node:fs'),path=require('node:path'),crypto=require('node:crypto'),{spawn,spawnSync}=require('node:child_process');
const OWNER_LABEL='timberland.private-build-control';
const budget=()=>{const b=JSON.parse(fs.readFileSync(path.join(__dirname,'build-budget.json'),'utf8'));for(const k of ['end_to_end_seconds','outer_slack_seconds','interrupt_grace_seconds'])if(!Number.isInteger(b[k])||b[k]<=0)throw new Error('build-budget.json: '+k+' must be a positive integer');return b;};
const outerMilliseconds=()=>{const b=budget();return (b.end_to_end_seconds+b.outer_slack_seconds)*1000;};
const graceMilliseconds=()=>budget().interrupt_grace_seconds*1000;
const DRAIN_MILLISECONDS=3000; // after SIGKILL of the group the pipes must close; a descendant that escaped the group and still holds them is abandoned and reported, never waited for
// Shortened budgets and a substitute command exist only for the supervision controls and only when this variable is set; production callers cannot reach them.
const testOnly=(options)=>{if(options.test===undefined)return null;if(process.env.TAIPB_BUILD_SUPERVISION_TEST!=='1')throw new Error('test-only supervision options require TAIPB_BUILD_SUPERVISION_TEST=1');return options.test;};

const alive=(pgid)=>{try{process.kill(-pgid,0);return true;}catch(e){return e.code==='EPERM';}};
const signalGroup=(pgid,signal)=>{try{process.kill(-pgid,signal);return true;}catch(e){return false;}}; // ESRCH: nothing left in the group (already-exited race)

/** Remove ONLY the containers/networks that carry this invocation's ownership label, then look again. Returns what was removed and what is still there. */
function sweepOwned(token,run=spawnSync){
 const label=OWNER_LABEL+'='+token,report={label,checked:false,removed:[],unresolved:[]};
 const list=(kind)=>{const args=kind==='container'?['ps','-aq','--filter','label='+label]:['network','ls','-q','--filter','label='+label];const r=run('docker',args,{encoding:'utf8',timeout:30000});if(r.error||r.status!==0)return null;return String(r.stdout).split(/\s+/).filter(Boolean);};
 for(const kind of ['container','network']){
  const ids=list(kind);
  if(ids===null){report.unresolved.push({kind,reason:'could not list owned '+kind+'s (docker unavailable or failed); their absence is NOT established'});continue;}
  for(const id of ids){const r=run('docker',kind==='container'?['rm','-f',id]:['network','rm',id],{encoding:'utf8',timeout:30000});if(!r.error&&r.status===0)report.removed.push({kind,id});}
  const left=list(kind);
  if(left===null)report.unresolved.push({kind,reason:'could not re-check owned '+kind+'s after removal'});else for(const id of left)report.unresolved.push({kind,id,reason:'still present after removal'});
 }
 report.checked=report.unresolved.every((u)=>!u.reason.startsWith('could not'));
 return report;
}

/**
 * Run a command under the shared budget. Resolves (never rejects) with:
 *   ok                 true only for: no timeout, no error, no signal, exit 0, output within bounds, no process left in the group
 *   status             the child's exit status, EXCEPT 124 for any run that hit the outer deadline or was stopped (never 0 for a failed operation); null when killed by a signal
 *   child_exit_status / child_exit_signal   what the child itself did
 *   outer_timeout, hard_killed, output_truncated, leaked_group, survivor, drain_abandoned, error (code string), spawn_error
 *   stdout, stderr     everything received, also for a stopped run
 *   elapsed_ms, outer_ms, grace_ms, owner_token, owned_resources (sweep report after a forced stop, else null)
 */
function runSupervised(command,args,env,options={}){
 const t=testOnly(options);
 const outerMs=t&&t.outerMs!==undefined?t.outerMs:outerMilliseconds(),graceMs=t&&t.graceMs!==undefined?t.graceMs:graceMilliseconds();
 const maxBuffer=options.maxBuffer||64*1024*1024,token=crypto.randomBytes(12).toString('hex');
 return new Promise((resolve)=>{
  const started=process.hrtime.bigint();
  const r={ok:false,status:null,signal:null,error:null,spawn_error:null,outer_timeout:false,hard_killed:false,output_truncated:false,leaked_group:false,survivor:false,drain_abandoned:false,child_exit_status:null,child_exit_signal:null,stdout:'',stderr:'',elapsed_ms:0,outer_ms:outerMs,grace_ms:graceMs,owner_token:token,owned_resources:null,host_staging_may_remain:false};
  let child=null,pgid=null,killedSent=false,stopping=false,exited=false,done=false,outerTimer=null,graceTimer=null,drainTimer=null,bytes=0;
  const finish=()=>{
   if(done)return;done=true;
   for(const timer of [outerTimer,graceTimer,drainTimer])if(timer)clearTimeout(timer);
   const complete=()=>{
    r.elapsed_ms=Number(process.hrtime.bigint()-started)/1e6;
    const forced=r.outer_timeout||r.hard_killed||r.output_truncated||r.leaked_group||r.drain_abandoned||r.survivor;
    if(forced&&options.sweep!==false&&pgid!==null){r.host_staging_may_remain=r.hard_killed||r.leaked_group||r.survivor;r.owned_resources=sweepOwned(token);if(r.owned_resources.unresolved.length&&!r.error)r.error='EOWNEDRESOURCES';}
    r.status=r.outer_timeout?124:(r.output_truncated||r.drain_abandoned||r.leaked_group||r.survivor)&&r.child_exit_status===0?125:r.child_exit_status;
    r.ok=!r.outer_timeout&&r.error===null&&r.signal===null&&r.child_exit_status===0&&!r.output_truncated&&!r.leaked_group&&!r.drain_abandoned&&!r.survivor&&r.spawn_error===null;
    resolve(r);
   };
   if(pgid===null)return complete();
   if(alive(pgid)&&!killedSent){r.leaked_group=true;sendKill();} // still running after the child closed and nobody stopped it: a leak
   const deadline=Date.now()+2000,poll=()=>{if(!alive(pgid))return complete();if(Date.now()>=deadline){r.survivor=true;r.error=r.error||'ESURVIVOR';return complete();}setTimeout(poll,20);};poll(); // SIGKILL is asynchronous: wait until the group is really gone
  };
  const sendKill=()=>{killedSent=true;signalGroup(pgid,'SIGKILL');};
  const stop=()=>{ // SIGTERM now, SIGKILL of whatever is left after the grace period
   if(stopping)return;stopping=true;
   signalGroup(pgid,'SIGTERM');
   graceTimer=setTimeout(()=>{r.hard_killed=alive(pgid);sendKill();drainTimer=setTimeout(()=>{r.drain_abandoned=true;try{child.stdout.destroy();child.stderr.destroy();}catch(e){}finish();},DRAIN_MILLISECONDS);},graceMs);
  };
  try{child=spawn(command,args,{env:{...env,TAIPB_BUILD_OWNER_TOKEN:token},detached:true,stdio:['ignore','pipe','pipe']});}
  catch(e){r.error=e.code||'ESPAWN';r.spawn_error=String(e.message||e);return finish();}
  child.on('error',(e)=>{r.error=r.error||e.code||'ESPAWN';r.spawn_error=String(e.message||e);if(child.pid===undefined)finish();});
  if(child.pid===undefined)return; // the 'error' event finishes the spawn failure
  pgid=child.pid;
  const take=(field)=>(chunk)=>{
   bytes+=chunk.length;
   if(bytes>maxBuffer){if(!r.output_truncated){r.output_truncated=true;r.error=r.error||'ENOBUFS';stop();}return;} // existing output-size protection: stop the builder, keep what was received
   r[field]+=chunk.toString('utf8');
  };
  child.stdout.on('data',take('stdout'));child.stderr.on('data',take('stderr'));
  child.on('exit',(code,signal)=>{exited=true;r.child_exit_status=code;r.child_exit_signal=signal;r.signal=signal;if(alive(pgid)){if(!stopping){r.leaked_group=true;sendKill();}}else if(graceTimer){clearTimeout(graceTimer);graceTimer=null;}});
  child.on('close',(code,signal)=>{if(r.child_exit_status===null&&!exited){r.child_exit_status=code;r.child_exit_signal=signal;r.signal=signal;}finish();});
  outerTimer=setTimeout(()=>{r.outer_timeout=true;r.error=r.error||'ETIMEDOUT';stop();},outerMs);
 });
}

/** The contained development build. Always await it and check `.ok` (assertBuild does). */
function runBuild(builder,env,options={}){const t=testOnly(options);return runSupervised(t&&t.command?t.command:'python3',t&&t.args?t.args:[builder],env,options);}

/** Throw unless the build completed inside the budget. Timeout, error, signal, truncation, leaks and a non-zero exit are all failures. */
function assertBuild(result,label='build'){
 if(result&&result.ok===true)return result;
 const why=!result?'no result':result.outer_timeout?'TIMEOUT after '+result.elapsed_ms+' ms (outer budget '+result.outer_ms+' ms; child exit '+result.child_exit_status+', signal '+result.child_exit_signal+', hard-killed '+result.hard_killed+')':result.error?'error '+result.error+(result.spawn_error?' ('+result.spawn_error+')':''):result.signal?'signal '+result.signal:result.leaked_group?'processes left in the build group':'exit '+result.child_exit_status;
 const error=new Error(label+' failed: '+why+'\n'+(result?String(result.stdout)+String(result.stderr):''));error.buildResult=result;throw error;
}
module.exports={budget,outerMilliseconds,graceMilliseconds,runBuild,runSupervised,assertBuild,sweepOwned,OWNER_LABEL};
