"""Build synthetic development fixtures only inside the isolated build container."""
import sys
if sys.version_info<(3,9):raise SystemExit("Python 3.9 or newer is required")
import pathlib,json,os,subprocess,tempfile,importlib.util
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
import project_descriptor as pdesc
try:desc=pdesc.from_args(type("A",(),{"project_descriptor":None,"project_workspace":None})())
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
from project_build_plan import driver_source
driver.write_text(driver_source(desc))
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
