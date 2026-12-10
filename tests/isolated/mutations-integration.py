#!/usr/bin/env python3
import hashlib,json,os,pathlib,subprocess,tempfile
plugin=pathlib.Path(__file__).resolve().parents[2];root=plugin.parent
if not root.is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve()) or not (root/'.phase2-isolated').is_file():raise SystemExit('Refuse mutation outside marked private temp checkout')
output=root/'evidence/integration-mutations';output.mkdir(parents=True,exist_ok=True)
cases=[
 ('freshness','includes/VerificationRun.php',"if (!hash_equals($run['fingerprint'], self::fingerprint($id)))",'if (false)','mid-run content change rejected'),
 ('save-enrollment','includes/GenerationReceipt.php',"        $id = bin2hex(random_bytes(24));", "        if ($post_id) { CheckQueue::mark_generated($post_id); }\n        $id = bin2hex(random_bytes(24));",'direct generation alone does not enroll'),
]
results=[]
for label,name,before,after,assertion in cases:
 path=plugin/name;original=path.read_bytes();original_stat=path.stat();digest=hashlib.sha256(original).hexdigest()
 try:
  text=original.decode()
  if text.count(before)!=1:raise RuntimeError('Mutation anchor must be unique')
  path.write_text(text.replace(before,after))
  if subprocess.run(['php','-l',str(path)],capture_output=True).returncode:raise RuntimeError('Syntax corruption is not a mutation success')
  run=subprocess.run(['python3','tests/isolated/run.py','--core-cache','../wordpress','--output',str(output/label)],cwd=plugin,env=os.environ.copy(),capture_output=True,text=True,timeout=120)
  (output/(label+'.log')).write_text(run.stdout+run.stderr)
  marker='ASSERTION_FAILED:'+assertion
  if run.returncode==0 or (run.stdout+run.stderr).count(marker)!=1:raise RuntimeError('Did not observe the exact intended assertion: '+label)
 finally:
  path.write_bytes(original)
  os.utime(path,ns=(original_stat.st_atime_ns,original_stat.st_mtime_ns))
  if path.read_bytes()!=original or hashlib.sha256(path.read_bytes()).hexdigest()!=digest:raise RuntimeError('Byte restoration failed')
 results.append({'control':label,'expected_assertion':assertion,'observed':True,'original_sha256':digest,'byte_for_byte_restored':True})
(output/'results.json').write_text(json.dumps({'controls':results,'requires_final_restored_matrix':True},indent=2)+'\n')
print('PASS: freshness and save-enrollment mutations failed at their exact assertions; all bytes restored')
