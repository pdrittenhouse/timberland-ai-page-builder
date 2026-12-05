#!/usr/bin/env python3
"""Targeted private-checkout mutation controls. A generic test error is never success."""
import hashlib,json,os,pathlib,subprocess,tempfile,xml.etree.ElementTree as ET
plugin=pathlib.Path(__file__).resolve().parents[2];root=plugin.parent
if not root.is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve()) or not (root/'.phase2-isolated').is_file():raise SystemExit('Refuse mutation outside marked private temp checkout')
output=root/'evidence/mutations';output.mkdir(parents=True,exist_ok=True)
env={**os.environ,'TAIPB_TEST_FRAMEWORK_ROOT':str(root/'framework')}
def classified(xml,target):
 try:
  report=ET.parse(xml)
  errors=report.findall('.//error');fails=[case for case in report.findall('.//testcase') if case.find('failure') is not None]
  return not errors and len(fails)==1 and target in fails[0].get('name','')
 except (ET.ParseError,FileNotFoundError):return False

def run(label):
 xml=output/(label+'.xml');log=output/(label+'.log')
 result=subprocess.run(['php','vendor/bin/phpunit','tests/unit/Phase2ContractsTest.php','--do-not-cache-result','--log-junit',str(xml)],cwd=plugin,env=env,text=True,capture_output=True)
 log.write_text(result.stdout+result.stderr)
 return result,xml
baseline,xml=run('baseline')
if baseline.returncode:raise SystemExit('Clean controls must pass before mutation')
cases=[
 ('design-values','includes/DesignContext.php','. $json;', '. str_replace(\'"opacity":0\', \'"opacity":1\', $json);','test_design_values'),
 ('functional-selectors','includes/FieldContext.php',"['content', 'functional'], true)","['content'], true)",'test_selectors_and_explicit'),
 ('typed-media','includes/FidelityReport.php',"if (!in_array($type, ['image', 'gallery'], true))",'if (false)','test_typed_images'),
 ('allowed-blocks','includes/StructureContract.php',"|| !isset($manifest['blocks'][$node['block']])",'|| false','core-downgrade'),
]
results=[]
for label,name,before,after,target in cases:
 path=plugin/name;original=path.read_bytes();original_stat=path.stat();digest=hashlib.sha256(original).hexdigest()
 try:
  text=original.decode()
  if text.count(before)!=1:raise RuntimeError('Mutation anchor is not unique: '+label)
  path.write_text(text.replace(before,after))
  lint=subprocess.run(['php','-l',str(path)],capture_output=True)
  if lint.returncode:raise RuntimeError('Syntax corruption is not a mutation success')
  result,xml=run(label)
  if result.returncode==0 or not classified(xml,target):raise RuntimeError('Expected specific assertion failure was not observed: '+label)
  results.append({'control':label,'expected_assertion':target,'observed':True,'original_sha256':digest})
 finally:
  path.write_bytes(original)
  os.utime(path,ns=(original_stat.st_atime_ns,original_stat.st_mtime_ns))
  if path.read_bytes()!=original or hashlib.sha256(path.read_bytes()).hexdigest()!=digest:raise RuntimeError('Byte restoration failed')
 results[-1]['byte_for_byte_restored']=True
 results[-1]['mtime_restored']=path.stat().st_mtime_ns==original_stat.st_mtime_ns
 if not results[-1]['mtime_restored']:raise RuntimeError('Modification time restoration failed')
# Real syntax corruption must be refused at preflight, then restored exactly.
path=plugin/'includes/DesignContext.php';original=path.read_bytes();original_stat=path.stat()
try:
 path.write_bytes(original+b'\nfunction invalid( {\n')
 corrupt=subprocess.run(['php','-l',str(path)],capture_output=True)
 if corrupt.returncode==0:raise RuntimeError('Corruption was not detected')
finally:
 path.write_bytes(original)
 os.utime(path,ns=(original_stat.st_atime_ns,original_stat.st_mtime_ns))
 if path.read_bytes()!=original:raise RuntimeError('Corruption restoration failed')
wrong=output/'wrong-assertion.xml';wrong.write_text('<testsuites><testsuite><testcase name="unrelated"><failure>bad</failure></testcase></testsuite></testsuites>')
if classified(wrong,'test_design_values'):raise RuntimeError('Wrong failure was accepted')
final,xml=run('restored')
if final.returncode:raise SystemExit('Restored positive controls did not pass')
(output/'results.json').write_text(json.dumps({'controls':results,'corruption_refused':True,'wrong_assertion_refused':True,'positive_after_restore':True},indent=2)+'\n')
print('PASS: four targeted assertion failures, corruption/wrong-assertion rejection, exact restoration, restored positive controls')
