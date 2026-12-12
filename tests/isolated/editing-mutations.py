#!/usr/bin/env python3
"""Exact assertion controls, only in a marked temporary Phase 5 source copy."""
import pathlib,tempfile,subprocess,os,hashlib,json,xml.etree.ElementTree as ET
plugin=pathlib.Path(__file__).resolve().parents[2];root=plugin.parent
if not root.resolve().is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve())or not(root/'.phase5-isolated').is_file():raise SystemExit('Marked private Phase 5 workspace required')
out=root/'evidence/editing-mutations';out.mkdir(exist_ok=True);env={**os.environ,'TAIPB_TEST_FRAMEWORK_ROOT':str(root/'framework')}
def run(label,method=None):
 xml=out/(label+'.xml');args=['php','vendor/bin/phpunit','tests/unit/ScopedEditingTest.php','--do-not-cache-result','--log-junit',str(xml)]
 if method:args+=['--filter',method]
 r=subprocess.run(args,cwd=plugin,env=env,capture_output=True,text=True);(out/(label+'.log')).write_text(r.stdout+r.stderr);return r,xml
def exact(xml,name):
 try:
  tree=ET.parse(xml);bad=[c for c in tree.findall('.//testcase')if c.find('failure')is not None]
  return not tree.findall('.//error')and len(bad)==1 and bad[0].get('name')==name
 except(ET.ParseError,FileNotFoundError):return False
r,_=run('baseline');assert r.returncode==0
cases=[('stale-target',plugin/'includes/ScopedContent.php',"($operation['expected_tree_sha256']??'')!==$row['tree_sha256']",'false','test_target_guards_fail_closed','test_target_guards_fail_closed with data set #1'),
 ('retained-identity',plugin/'includes/ScopedContent.php',"$insert[0]['attrs']['metadata'][self::ID]=$target['attrs']['metadata'][self::ID];","$insert[0]['attrs']['metadata'][self::ID]=str_repeat('f',32);",'test_nested_edit_preserves_sibling_trees_wrapper_strings_and_identity','test_nested_edit_preserves_sibling_trees_wrapper_strings_and_identity'),
 ('registered-type',plugin/'includes/ConfigurationValue.php','if(!$validator->isValid())','if(false)','test_registered_types_preserve_empty_false_and_zero.*#3','test_registered_types_preserve_empty_false_and_zero with data set #3'),
 ('conditional-visibility',plugin/'includes/ConfigurationValue.php','if(!$rules)return true;','if(true)return true;','test_conditional_dependencies_and_unknown_operators_do_not_guess','test_conditional_dependencies_and_unknown_operators_do_not_guess')]
results=[]
for label,file,before,after,method,name in cases:
 original=file.read_bytes();stat=file.stat();digest=hashlib.sha256(original).hexdigest()
 try:
  text=original.decode();assert text.count(before)==1,label;file.write_text(text.replace(before,after));assert subprocess.run(['php','-l',str(file)],capture_output=True).returncode==0
  result,xml=run(label,method);assert result.returncode!=0 and exact(xml,name),'Wrong failure: '+label
 finally:
  file.write_bytes(original);os.utime(file,ns=(stat.st_atime_ns,stat.st_mtime_ns));assert file.read_bytes()==original and file.stat().st_mtime_ns==stat.st_mtime_ns
 results.append({'control':label,'expected_test':name,'exact_failure':True,'sha256_before':digest,'sha256_after':hashlib.sha256(file.read_bytes()).hexdigest(),'bytes_restored':True,'mtime_restored':True})
file=plugin/'includes/ScopedContent.php';original=file.read_bytes();stat=file.stat()
try:
 file.write_bytes(original+b'\nfunction invalid( {\n');lint=subprocess.run(['php','-l',str(file)],capture_output=True,text=True);assert lint.returncode!=0;(out/'corruption-lint.log').write_text(lint.stdout+lint.stderr)
finally:
 file.write_bytes(original);os.utime(file,ns=(stat.st_atime_ns,stat.st_mtime_ns));assert file.read_bytes()==original and file.stat().st_mtime_ns==stat.st_mtime_ns
wrong=out/'unrelated.xml';wrong.write_text('<testsuites><testsuite><testcase name="unrelated"><failure>bad</failure></testcase></testsuite></testsuites>');assert not exact(wrong,cases[0][-1])
r,_=run('restored');assert r.returncode==0
(out/'results.json').write_text(json.dumps({'controls':results,'corruption_refused':True,'unrelated_failure_refused':True,'restored_positive_checks':True},indent=2)+'\n');print('PASS: four exact assertion controls; corruption/unrelated failures refused; bytes/mtime restored; positive tests pass')
