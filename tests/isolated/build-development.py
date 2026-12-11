"""Build synthetic development fixtures only inside the isolated build container."""
import sys
if sys.version_info<(3,9):raise SystemExit("Python 3.9 or newer is required")
import pathlib,json,os,subprocess,tempfile,importlib.util
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
import project_descriptor as pdesc
try:desc=pdesc.from_args(type("A",(),{"project_descriptor":None})())
except pdesc.DescriptorError as error:raise SystemExit("Project descriptor refused ["+error.code+"]: "+str(error))
p=pathlib.Path(__file__).resolve().parents[3]
if not p.is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve())or not(p/'.phase10-isolated').is_file():raise SystemExit('Private marked workspace required')
if desc.workspace!=p.resolve():raise SystemExit('The project descriptor workspace must be the runner workspace')
project=desc.outputs['development_project'];child=project/'wp-content/themes'/desc.child;framework=desc.roots['framework'];parent=child.parent/desc.parent;evidence=desc.outputs['evidence']
scan_path=pathlib.Path(os.environ.get('TIMBERLAND_ICON_SCAN',''))
if not scan_path.is_file():raise SystemExit('A native disposable IconScan JSON file is required')
scan=json.loads(scan_path.read_text())
if not isinstance(scan,dict)or not isinstance(scan.get('icons'),dict)or set(scan['icons'])!={'fa','ph','bi','sprite'}or not isinstance(scan.get('counts'),dict):raise SystemExit('Expected native IconScan output, not a CSS SafelistScan')
driver=project/'.isolated-development-driver.cjs'
driver.write_text("const {spawnSync}=require('node:child_process'),fs=require('fs');const child='/build/project/wp-content/themes/'+"+json.dumps(desc.child)+",parent='/build/project/wp-content/themes/'+"+json.dumps(desc.parent)+",fw='/build/framework';const scan=JSON.parse(fs.readFileSync(process.env.TIMBERLAND_ICON_SCAN,'utf8'));for(const target of [child,parent]){fs.mkdirSync(target+'/tests/icons',{recursive:true});fs.writeFileSync(target+'/tests/icons/stored-values.json',JSON.stringify(scan)+'\\n')}const commands=[['fixture-pattern-schema','node',[fw+'/src/tools/gen-pattern-schemas.mjs','--root',child],child],['fixture-block-schema','node',[fw+'/src/tools/gen-block-schemas.mjs','--root',child,'--acf',fw+'/src/acf-json','--acf','/build/project/wp-content/plugins/'+"+json.dumps(desc.image_block_plugin)+"+'/src/acf-json','--acf',parent+'/src/acf-json'],child],['fixture-parent-build','npm',['run','build:prod'],parent],['fixture-prod-build','npm',['run','build:prod'],child]];fs.mkdirSync('/build/build-logs',{recursive:true});for(const [label,bin,args,cwd]of commands){const t0=Date.now(),r=spawnSync(bin,args,{cwd,env:process.env,encoding:'utf8',maxBuffer:32*1024*1024});fs.writeFileSync('/build/build-logs/'+label+'.log',(r.stdout||'')+(r.stderr||''));console.log(label,r.status,(Date.now()-t0)+'ms');if(r.status!==0){console.error((r.stdout||'')+(r.stderr||''));process.exit(r.status||1)}}")
spec=importlib.util.spec_from_file_location('isolated_build',framework/'src/tools/isolated-build.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
import sys
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
import build_budget
budget=build_budget.load()
build_budget.adopt_owner_token(module)
try:
 receipt=module.run_build(project,framework,project,['node','.isolated-development-driver.cjs'],environment={'TIMBERLAND_ICON_SCAN':os.environ['TIMBERLAND_ICON_SCAN'],'TIMBERLAND_ACTIVE_STYLESHEET':desc.child},output=evidence/'development-container-build.log',harness_logs=evidence,budget_seconds=budget['end_to_end_seconds'])
 (evidence/'build-network-control.json').write_text(json.dumps(receipt,indent=2)+'\n');print(json.dumps(receipt))
except module.BuildTimeout as error:
 print('BUILD TIMEOUT (phase %s, %.1fs elapsed, limit %ss): the build is a FAILURE; timings in evidence/development-container-build.log.timings.json'%(error.phase,error.elapsed,error.limit),file=sys.stderr);print(str(error)[-4000:],file=sys.stderr);raise SystemExit(124)
except module.BuildInterrupted as error:
 print('BUILD INTERRUPTED: '+str(error)[-4000:],file=sys.stderr);raise SystemExit(143)
finally:driver.unlink(missing_ok=True)
