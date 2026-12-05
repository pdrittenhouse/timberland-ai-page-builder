#!/usr/bin/env python3
"""Phase 3 assertion controls, permitted only in a marked private temp checkout."""
import hashlib,json,os,pathlib,subprocess,tempfile,xml.etree.ElementTree as ET
plugin=pathlib.Path(__file__).resolve().parents[2];root=plugin.parent
if not root.is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve()) or not (root/'.phase3-isolated').is_file():raise SystemExit('Refuse mutation outside the marked private Phase 3 checkout')
out=root/'evidence/catalogue-mutations';out.mkdir(parents=True,exist_ok=True)
env={**os.environ,'TAIPB_TEST_FRAMEWORK_ROOT':str(root/'framework')}
def run(kind,label):
 xml=out/(label+'.xml')
 if kind=='php':args=['php','vendor/bin/phpunit','tests/unit/MatchingPlanTest.php','--do-not-cache-result','--log-junit',str(xml)];cwd=plugin
 else:args=['node','--test','--test-reporter=junit','src/tools/lib/project-catalogue.test.mjs'];cwd=root/'framework'
 r=subprocess.run(args,cwd=cwd,env=env,text=True,capture_output=True)
 (out/(label+'.log')).write_text(r.stdout+r.stderr)
 if kind=='node':xml.write_text(r.stdout)
 return r,xml

def exact_failure(xml,target):
 try:
  doc=ET.parse(xml);cases=doc.findall('.//testcase');failed=[c for c in cases if c.find('failure') is not None]
  return not doc.findall('.//error') and len(failed)==1 and failed[0].get('name')==target
 except (ET.ParseError,FileNotFoundError):return False
for kind in ['php','node']:
 r,_=run(kind,kind+'-baseline')
 if r.returncode:raise RuntimeError('Clean controls must pass: '+kind)
cases=[('checks','php',plugin/'includes/MatchingPlan.php','if(array_diff($required,$kinds))','if(false)','test_invalid_decisions_fail_closed with data set #7'),
 ('source-hash','node',root/'framework/src/tools/lib/project-catalogue.mjs',"if (crypto.createHash('sha256').update(bytes).digest('hex') !== ref.sha256)",'if (false)','source tampering, traversal, missing mappings and symlink escapes are refused')]
cases.append(('catalogue-content','node',root/'framework/src/tools/project-catalogue.mjs','if(digest(prior)!==digest(result))','if(prior.fingerprint!==result.fingerprint)','CLI freshness compares actual catalogue content rather than a self-reported fingerprint'))
results=[]
for label,kind,p,before,after,target in cases:
 original=p.read_bytes();stat=p.stat();digest=hashlib.sha256(original).hexdigest()
 try:
  text=original.decode()
  if text.count(before)!=1:raise RuntimeError('Non-unique mutation anchor: '+label)
  p.write_text(text.replace(before,after))
  lint=['php','-l',str(p)] if kind=='php' else ['node','--check',str(p)]
  if subprocess.run(lint,capture_output=True).returncode:raise RuntimeError('Syntax corruption is not success')
  r,xml=run(kind,label)
  if r.returncode==0 or not exact_failure(xml,target):raise RuntimeError('Exact assertion not observed: '+label)
 finally:
  p.write_bytes(original);os.utime(p,ns=(stat.st_atime_ns,stat.st_mtime_ns))
  if p.read_bytes()!=original or p.stat().st_mtime_ns!=stat.st_mtime_ns:raise RuntimeError('Exact source/mtime restoration failed')
 results.append({'control':label,'expected_test':target,'exact_failure':True,'sha256_before':digest,'sha256_after':hashlib.sha256(p.read_bytes()).hexdigest(),'bytes_restored':True,'mtime_restored':True})
# Corruption must be rejected independently; an unrelated failure must not satisfy the parser.
p=plugin/'includes/MatchingPlan.php';original=p.read_bytes();stat=p.stat()
try:
 p.write_bytes(original+b'\nfunction invalid( {\n')
 if subprocess.run(['php','-l',str(p)],capture_output=True).returncode==0:raise RuntimeError('Corruption was accepted')
finally:
 p.write_bytes(original);os.utime(p,ns=(stat.st_atime_ns,stat.st_mtime_ns))
 if p.read_bytes()!=original or p.stat().st_mtime_ns!=stat.st_mtime_ns:raise RuntimeError('Corruption restoration failed')
wrong=out/'wrong.xml';wrong.write_text('<testsuites><testsuite><testcase name="unrelated"><failure>bad</failure></testcase></testsuite></testsuites>')
if exact_failure(wrong,cases[0][-1]):raise RuntimeError('Unrelated failure accepted')
for kind in ['php','node']:
 r,_=run(kind,kind+'-restored')
 if r.returncode:raise RuntimeError('Restored positive controls failed: '+kind)
(out/'results.json').write_text(json.dumps({'controls':results,'corruption_refused':True,'unrelated_failure_refused':True,'restored_positive_checks':True},indent=2)+'\n')
print('PASS: exact required-check/source-hash assertion failures; corruption and unrelated failures refused; bytes/mtime restored; positive checks pass')
