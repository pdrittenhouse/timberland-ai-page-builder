#!/usr/bin/env python3
"""Prepare a synthetic component using existing generators in a marked private temp workspace only."""
import sys
if sys.version_info<(3,9):raise SystemExit('Python 3.9 or newer is required')
import argparse,pathlib,tempfile,subprocess,os,shutil,json
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
import project_descriptor as pdesc
plugin=pathlib.Path(__file__).resolve().parents[2];root=plugin.parent
if not root.resolve().is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve()) or not(root/'.phase4-isolated').is_file():raise SystemExit('Private marked Phase 4 workspace required')
a=argparse.ArgumentParser();a.add_argument('--parent-source',type=pathlib.Path,required=True);a.add_argument('--child-source',type=pathlib.Path,required=True);a.add_argument('--parent-deps',type=pathlib.Path,required=True);a.add_argument('--child-deps',type=pathlib.Path,required=True);pdesc.add_arguments(a);args=a.parse_args()
try:desc=pdesc.from_args(args)
except pdesc.DescriptorError as error:raise SystemExit('Project descriptor refused ['+error.code+']: '+str(error))
if desc.workspace!=root.resolve():raise SystemExit('The project descriptor workspace must be the runner workspace')
dev=desc.outputs['development_project'];themes=dev/'wp-content/themes'
if dev.exists():raise SystemExit('Development fixture exists; use a fresh workspace instead of overwriting it')
themes.mkdir(parents=True);(dev/'wp-content/plugins').mkdir()
def copy(source,dest):
 if sys.platform=='darwin':subprocess.run(['cp','-cR',str(source),str(dest)],check=True)
 else:shutil.copytree(source,dest,symlinks=True)
def source_copy(source,dest):
 dest.mkdir()
 for file in source.iterdir():
  if file.name in ['.git','node_modules','vendor','auth.json']or file.name.startswith('.env'):continue
  if file.is_dir():copy(file,dest/file.name)
  elif not file.is_symlink():shutil.copy2(file,dest/file.name)
parent=themes/desc.parent;child=themes/desc.child;source_copy(args.parent_source,parent);source_copy(args.child_source,child)
copy(args.parent_deps,parent/'node_modules');copy(args.child_deps,child/'node_modules');copy(desc.outputs['project_cache']/'wp-content/themes'/desc.parent/'vendor',parent/'vendor')
fw=parent/desc.vendor_path
if fw.is_symlink():fw.unlink()
copy(desc.roots['framework'],fw)
for plugin_slug in desc.plugins:copy(desc.outputs['project_cache']/'wp-content/plugins'/plugin_slug,dev/'wp-content/plugins'/plugin_slug)
env={**os.environ,'NO_UPDATE_NOTIFIER':'1','XDG_CONFIG_HOME':str(root/'generator-config')}
commands=[('pattern',['npm','run','new:pattern','--','--non-interactive','--pattern-type=02-molecules','--pattern-sub-type=./','--name=design-notice']),('block',['npm','run','new:block','--','--non-interactive','--name=design-notice','--category='+desc.child,'--include-script=false','--include-editor-script=false','--include-viewscript=false']),('collapse',['npm','run','new:pattern','--','--non-interactive','--pattern-type=03-organisms','--pattern-sub-type=./','--name=collapse'])]
for label,command in commands:
 r=subprocess.run(command,cwd=child,env=env,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,text=True);(desc.outputs['evidence']/('generator-'+label+'.log')).write_text(r.stdout)
 if r.returncode:raise SystemExit(r.stdout)
overlay=plugin/'tests/Fixture/phase4/overlay';shutil.copytree(overlay,child,dirs_exist_ok=True)
# The generator only accepts the project's own categories (the child slug is always one); the fixture then sets the category the assertions expect.
block=child/'src/templates/blocks/design-notice/block.json';meta=json.loads(block.read_text());meta['acf']['renderCallback']='Timberland\\Framework\\Blocks::render';meta['supports']['jsx']=False;meta['category']='timberland';block.write_text(json.dumps(meta,indent=2)+'\n')
collapse=child/'src/design-system/patterns/03-organisms/collapse';relative=os.path.relpath(fw/'src/design-system/patterns/03-organisms/collapse/index.js',collapse).replace(os.sep,'/')
(collapse/'index.js').write_text("// Delegate to the actual upstream entry; keep its relative imports and behaviour intact.\nimport '"+relative+"';\nimport './_collapse.scss';\nimport './extension.js';\nexport const name = 'collapse';\n")
# This imported runtime module installs listeners; the theme otherwise marks JS as side-effect-free.
package=child/'package.json';metadata=json.loads(package.read_text());metadata['sideEffects'].append('./src/design-system/patterns/03-organisms/collapse/extension.js');package.write_text(json.dumps(metadata,indent=2)+'\n')
print('Prepared private generator-created component and explicit upstream entry delegation')
