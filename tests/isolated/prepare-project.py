#!/usr/bin/env python3
"""Copy deployment code and cached builds only. Never export a site DB/config/uploads/secrets."""
import sys
if sys.version_info<(3,9):raise SystemExit("Python 3.9 or newer is required")
import argparse,os,pathlib,shutil
sys.path.insert(0,str(pathlib.Path(__file__).resolve().parent))
import project_descriptor as pdesc
p=argparse.ArgumentParser();p.add_argument('--site-code',type=pathlib.Path,required=True);p.add_argument('--output',type=pathlib.Path,required=True);p.add_argument('--framework',type=pathlib.Path,required=True);p.add_argument('--parent-source',type=pathlib.Path);p.add_argument('--acf-vendor-cache',type=pathlib.Path);pdesc.add_arguments(p);a=p.parse_args()
try:desc=pdesc.from_args(a)
except pdesc.DescriptorError as error:raise SystemExit('Project descriptor refused ['+error.code+']: '+str(error))
if not a.output.resolve().is_relative_to(pathlib.Path(__import__('tempfile').gettempdir()).resolve()):raise SystemExit('Project acceptance cache must be private temporary storage')
def ignore(directory,names):return [n for n in names if n in ['node_modules','.git','.webpack-cache','.cache','test-results','playwright-report','auth.json','.npmrc','wp-config.php'] or n.startswith('.env') or n.endswith(('.sql','.sql.gz','.zip','.tar.gz','.log'))]
# Reset only the explicitly marked cache created by this tool.
if a.output.exists():
 marker=a.output/'.project-code-cache'
 if not marker.exists():raise SystemExit('Refuse to replace an unmarked project cache')
 shutil.rmtree(a.output)
a.output.mkdir();(a.output/'.project-code-cache').write_text('Deployment code only; synthetic DB is created separately.\n')
for name in desc.themes:
 src=a.parent_source if name==desc.parent and a.parent_source else a.site_code/'wp-content/themes'/name;dst=a.output/'wp-content/themes'/name;dst.mkdir(parents=True)
 for file in src.iterdir():
  if file.name in ['src','dist','vendor','acf-json']:
   shutil.copytree(file,dst/file.name,symlinks=True,ignore=ignore)
  elif file.is_file() and (file.suffix=='.php' or file.name in ['style.css','theme.json','composer.json','composer.lock','package.json','package-lock.json','.nvmrc']):shutil.copy2(file,dst/file.name)
 for rel in ['tests/visual.config.js','tests/visual/targets.json']:
  if (src/rel).exists():(dst/rel).parent.mkdir(parents=True,exist_ok=True);shutil.copy2(src/rel,dst/rel)
for name in desc.plugins:
 shutil.copytree(a.site_code/'wp-content/plugins'/name,a.output/'wp-content/plugins'/name,symlinks=True,ignore=ignore)
link=a.output/'wp-content/themes'/desc.parent/desc.vendor_path
if link.is_symlink():link.unlink()
elif link.exists():shutil.rmtree(link)
link.parent.mkdir(parents=True,exist_ok=True)
if desc.layouts==['physical']:shutil.copytree(a.framework,link,symlinks=False,ignore=shutil.ignore_patterns('.git','node_modules'))
else:link.symlink_to(os.path.relpath(a.framework.resolve(),link.parent),target_is_directory=True)
(a.output/'references').mkdir();(a.output/'references/design.json').write_text('{"version":1,"source":"synthetic isolated acceptance","scope":"section","requirements":["real ACF image block","theme chrome","typed image identity"]}\n')
print('Copied only theme/plugin deployment code and existing builds; no real DB/config/uploads were exported.')

if a.acf_vendor_cache:
 if not (a.acf_vendor_cache/'autoload.php').is_file():raise SystemExit('Invalid cached ACF autoload directory')
 target=a.framework/'lib/acf/vendor'
 if not target.exists():shutil.copytree(a.acf_vendor_cache,target,symlinks=True)
