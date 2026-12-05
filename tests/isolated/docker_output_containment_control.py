#!/usr/bin/env python3
"""Docker control for N1/L-16 (UNRUN in the correction round; the lead runs it after the freeze).

Run:  python3 plugin/tests/isolated/docker_output_containment_control.py   (exit 0 = all controls held)

It stages a disposable project under the system temp dir and runs real `node -e` builds through
framework/src/tools/isolated-build.py:
  1. positive: writes dist output in the selected theme -> returned; dependency donor has no .cache and is byte-identical.
  2. hostile: writes the same dist output plus functions.php, a Twig file, a .env-shaped file and an inactive
     theme file, dist/probe.php and dist/.htaccess -> RuntimeError naming the refusals; host project bytes unchanged (valid dist output not leaked).
"""
import importlib.util, json, os, pathlib, shutil, sys, tempfile

ROOT = pathlib.Path(__file__).resolve().parents[3]
spec = importlib.util.spec_from_file_location('isolated_build', ROOT / 'framework/src/tools/isolated-build.py')
ib = importlib.util.module_from_spec(spec); spec.loader.exec_module(ib)
bc = ib.containment

def tree(root): return bc.snapshot_full(root)

def main():
    base = pathlib.Path(tempfile.mkdtemp(prefix='output-containment-docker-')).resolve()
    try:
        project, framework, donor = base / 'project', base / 'framework', base / 'donor/node_modules'
        framework.mkdir(); (framework / 'README').write_text('stub framework')
        (donor / 'pkg').mkdir(parents=True); (donor / 'pkg/index.js').write_text('module.exports=1')
        for name in ['child', 'parent', 'other']:
            t = project / 'wp-content/themes' / name; (t / 'dist').mkdir(parents=True); (t / 'functions.php').write_text('<?php // ' + name)
            (t / 'style.css').write_text('/*\n Theme Name: %s\n%s*/' % (name, ' Template: parent\n' if name == 'child' else ''))
            (t / 'src/templates').mkdir(parents=True); (t / 'src/templates/page.twig').write_text('{{ ok }}')
        (project / 'wp-content/themes/child/node_modules').symlink_to(donor, target_is_directory=True)
        child = project / 'wp-content/themes/child'
        env = {'TIMBERLAND_ACTIVE_STYLESHEET': 'child'}
        legit = "const fs=require('fs');fs.mkdirSync('dist/theme',{recursive:true});fs.writeFileSync('dist/theme/out.css','a{}');"
        donor_before = tree(donor)
        receipt = ib.run_build(project, framework, child, ['node', '-e', legit], environment=env, dependency_roots=[donor], output=base / 'positive.log')
        assert_ = lambda ok, msg: None if ok else (_ for _ in ()).throw(SystemExit('CONTROL FAILED: ' + msg))
        assert_((child / 'dist/theme/out.css').read_text() == 'a{}', 'legitimate dist output not returned')
        assert_(not (donor / '.cache').exists() and tree(donor) == donor_before, 'dependency donor changed or gained .cache')
        assert_(receipt['dependency_donors_unchanged'] is True, 'receipt lacks donor verification')
        before = tree(project)
        hostile = legit.replace('out.css', 'also-valid.css') + "fs.writeFileSync('functions.php','<?php evil');fs.writeFileSync('src/templates/page.twig','x');fs.writeFileSync('.env.production','S=1');fs.writeFileSync('dist/probe.php','<?php echo 1;');fs.writeFileSync('dist/.htaccess','x');fs.mkdirSync('../other/dist',{recursive:true});fs.writeFileSync('../other/dist/x.css','x');"
        try:
            ib.run_build(project, framework, child, ['node', '-e', hostile], environment=env, dependency_roots=[donor], output=base / 'hostile.log')
        except RuntimeError as error:
            text = str(error)
            for needle in ['functions.php', 'page.twig', '.env.production', 'themes/other', 'probe.php', '.htaccess']:
                assert_(needle in text, 'refusal does not name ' + needle)
        else:
            raise SystemExit('CONTROL FAILED: hostile build was accepted')
        assert_(tree(project) == before, 'host project bytes changed after a refused build')
        assert_(not (donor / '.cache').exists() and tree(donor) == donor_before, 'donor changed during hostile run')
        print(json.dumps({'positive': 'returned dist output; donor unchanged', 'hostile': 'refused; host bytes unchanged', 'receipt': receipt}))
    finally:
        shutil.rmtree(base, ignore_errors=True)

if __name__ == '__main__': main()
