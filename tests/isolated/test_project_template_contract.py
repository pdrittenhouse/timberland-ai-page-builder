"""DB-free tests of the real PHP source-tier contract and the generated build plan."""
import json, os, pathlib, subprocess, tempfile, types, unittest
from project_build_plan import development_plan, driver_source
HERE = pathlib.Path(__file__).resolve().parent
class TemplateContract(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.addCleanup(self.tmp.cleanup);self.root=pathlib.Path(self.tmp.name)
        self.project={'parent':'sample-parent','child':'sample-child','plugins':[],'image_block_plugin':None}
    def template(self,root):
        p=root/'src/templates/blocks/image/image.twig';p.parent.mkdir(parents=True,exist_ok=True);p.write_text('synthetic source template');return p
    def resolve(self,framework=None):
        code="require $argv[1];echo taipb_project_image_template(json_decode($argv[2],true),$argv[3],$argv[4]);"
        return subprocess.run(['php','-r',code,str(HERE/'project-template-contract.php'),json.dumps(self.project),str(self.root/'web'),str(framework or self.root/'framework')],capture_output=True,text=True)
    def test_no_plugin_framework_development_and_physical(self):
        for framework in [self.root/'framework',self.root/'web/wp-content/themes/sample-parent/vendor/example/framework']:
            with self.subTest(framework=str(framework)):
                expected=self.template(framework);r=self.resolve(framework);self.assertEqual(r.returncode,0,r.stderr);self.assertEqual(r.stdout,str(expected.resolve()))
    def test_source_tier_precedence_and_declared_plugin(self):
        self.template(self.root/'framework');self.project.update(plugins=['sample-extension'],image_block_plugin='sample-extension')
        for root in [self.root/'web/wp-content/plugins/sample-extension',self.root/'web/wp-content/themes/sample-parent',self.root/'web/wp-content/themes/sample-child']:
            expected=self.template(root);r=self.resolve();self.assertEqual(r.returncode,0,r.stderr);self.assertEqual(r.stdout,str(expected.resolve()))
    def test_missing_template_and_undeclared_plugin_fail(self):
        self.assertNotEqual(self.resolve().returncode,0)
        self.template(self.root/'framework');self.project['image_block_plugin']='undeclared';self.assertNotEqual(self.resolve().returncode,0)
    def test_build_inputs_are_exact_and_optional(self):
        d=types.SimpleNamespace(parent='sample-parent',child='sample-child',image_block_plugin=None,plugins=[])
        a=development_plan(d)[1][2];self.assertNotIn('/null/',json.dumps(a));self.assertEqual(a.count('--acf'),2)
        d.plugins=['sample-extension'];d.image_block_plugin='sample-extension';a=development_plan(d)[1][2];self.assertEqual(a.count('--acf'),3);self.assertIn('/build/project/wp-content/plugins/sample-extension/src/acf-json',a)
        d.image_block_plugin='other'
        with self.assertRaisesRegex(ValueError,'not declared'):development_plan(d)
    def test_real_driver_writes_parseable_scans_and_stops_on_failure(self):
        d=types.SimpleNamespace(parent='sample-parent',child='sample-child',image_block_plugin=None,plugins=[])
        js=self.root/'driver.cjs';js.write_text(driver_source(d))
        runner="""const vm=require('vm'),fs=require('fs'),assert=require('node:assert/strict');let calls=0,writes=[];const fail=process.argv[2]==='fail';const fakeFS={readFileSync:()=>'{"icons":{}}',mkdirSync:()=>{},writeFileSync:(p,t)=>writes.push([p,t])};let stopped=false;try{vm.runInNewContext(fs.readFileSync(process.argv[1],'utf8'),{require:n=>n==='fs'?fakeFS:{spawnSync:()=>({status:fail?2:0,stdout:'',stderr:'',get x(){return null}})},process:{env:{},exit:code=>{stopped=true;assert.equal(code,2);throw Error('expected-stop')}},console:{log:()=>{calls++},error:()=>{}}});}catch(e){assert.equal(e.message,'expected-stop')}assert.equal(stopped,fail);const scans=writes.filter(x=>x[0].endsWith('stored-values.json'));assert.equal(scans.length,2);for(const x of scans)assert.deepEqual(JSON.parse(x[1]),{icons:{}});assert.equal(calls,fail?1:4);"""
        for mode in ['ok','fail']:
            r=subprocess.run(['node','-e',runner,str(js),mode],capture_output=True,text=True);self.assertEqual(r.returncode,0,r.stdout+r.stderr)
if __name__=='__main__':unittest.main()
