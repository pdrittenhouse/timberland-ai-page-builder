#!/usr/bin/env python3
"""Exact assertion controls for Phase 4. Refuse shared checkouts and never count syntax/runtime errors as success."""
import pathlib,tempfile,subprocess,os,hashlib,json,xml.etree.ElementTree as ET
plugin=pathlib.Path(__file__).resolve().parents[2];root=plugin.parent
if not root.resolve().is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve())or not(root/'.phase4-isolated').is_file():raise SystemExit('Marked private Phase 4 workspace required')
out=root/'evidence/development-mutations';out.mkdir(parents=True,exist_ok=True);env={**os.environ,'TAIPB_TEST_FRAMEWORK_ROOT':str(root/'framework')}
def run(label,method=None):
 xml=out/(label+'.xml');args=['php','vendor/bin/phpunit','tests/unit/DesignDevelopmentTest.php','--do-not-cache-result','--log-junit',str(xml)]
 if method:args+=['--filter',method]
 r=subprocess.run(args,cwd=plugin,env=env,capture_output=True,text=True);(out/(label+'.log')).write_text(r.stdout+r.stderr);return r,xml
def exact(xml,name):
 try:
  tree=ET.parse(xml);bad=[c for c in tree.findall('.//testcase')if c.find('failure')is not None]
  return not tree.findall('.//error')and len(bad)==1 and bad[0].get('name')==name
 except(ET.ParseError,FileNotFoundError):return False
r,_=run('baseline');assert r.returncode==0
cases=[('measured-zero',root/'framework/src/FigmaStructure.php','$out=array_intersect_key($node,array_flip($keys));',"$out=array_intersect_key($node,array_flip($keys));if(array_key_exists('opacity',$out))$out['opacity']=1;",'test_selected_component_keeps_root_fractional_zero_false_text_crop_and_revision','test_selected_component_keeps_root_fractional_zero_false_text_crop_and_revision'),
 ('pixel-classification',plugin/'includes/DesignSpecification.php',"||($region['facts_evidence']??'')!==($image?'inferred-from-pixels':'measured-figma')",'||false','test_persisted_pixels_cannot_be_promoted_to_measured_facts','test_persisted_pixels_cannot_be_promoted_to_measured_facts'),
 ('review-binding',plugin/'includes/DevelopmentHandoff.php',"||($review['design_sha256']??'')!==$specHash",'||false','test_handoff_refuses_stale_review_scope_escalation_and_uncovered_gaps','test_handoff_refuses_stale_review_scope_escalation_and_uncovered_gaps with data set #0'),
 ('resource-reuse',plugin/'includes/FigmaReading.php','if(!$refresh)','if(false)','test_review_and_design_share_one_fetched_resource_but_not_projection_identity','test_review_and_design_share_one_fetched_resource_but_not_projection_identity')]
results=[]
for label,file,before,after,method,name in cases:
 original=file.read_bytes();stat=file.stat();digest=hashlib.sha256(original).hexdigest()
 try:
  text=original.decode();assert text.count(before)==1,label;file.write_text(text.replace(before,after))
  assert subprocess.run(['php','-l',str(file)],capture_output=True).returncode==0
  result,xml=run(label,method);assert result.returncode!=0 and exact(xml,name),'Wrong failure: '+label
 finally:
  file.write_bytes(original);os.utime(file,ns=(stat.st_atime_ns,stat.st_mtime_ns))
  assert file.read_bytes()==original and file.stat().st_mtime_ns==stat.st_mtime_ns
 results.append({'control':label,'expected_test':name,'exact_failure':True,'sha256_before':digest,'sha256_after':hashlib.sha256(file.read_bytes()).hexdigest(),'bytes_restored':True,'mtime_restored':True})
file=plugin/'includes/DesignSpecification.php';original=file.read_bytes();stat=file.stat()
try:
 file.write_bytes(original+b'\nfunction invalid( {\n');assert subprocess.run(['php','-l',str(file)],capture_output=True).returncode!=0
finally:
 file.write_bytes(original);os.utime(file,ns=(stat.st_atime_ns,stat.st_mtime_ns));assert file.read_bytes()==original and file.stat().st_mtime_ns==stat.st_mtime_ns
wrong=out/'unrelated.xml';wrong.write_text('<testsuites><testsuite><testcase name="unrelated"><failure>bad</failure></testcase></testsuite></testsuites>');assert not exact(wrong,cases[0][-1])
r,_=run('restored');assert r.returncode==0
(out/'results.json').write_text(json.dumps({'controls':results,'corruption_refused':True,'unrelated_failure_refused':True,'restored_positive_checks':True},indent=2)+'\n')
print('PASS: four exact assertion failures; corruption/unrelated failures refused; bytes and mtime restored; positive suite passes')
