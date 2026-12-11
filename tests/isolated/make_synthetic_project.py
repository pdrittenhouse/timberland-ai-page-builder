#!/usr/bin/env python3
"""Derive a differently named synthetic project (workspace) from an existing project-cache by copying and renaming.

  python3 tests/isolated/make_synthetic_project.py --name aurora --source-cache DIR --source-runtime DIR \
      --plugin-source DIR --framework-source DIR --output NEW_WORKSPACE_DIR --parent-from SLUG --child-from SLUG --spare-from SLUG [--layout physical|development-link]

Maps the three source theme slugs to <name>-parent / <name>-child / <name>-spare (or --parent/--child/--spare explicitly), rewrites every
text occurrence (whole-slug matches only) and every file or directory name, re-creates the framework vendoring as a PHYSICAL installation
(default) or a supported development link, and writes `project-descriptor.json` plus the workspace markers. Nothing outside --output is written;
sources are read-only. The output must live under the private temporary directory. Third-party / framework-known plugin names
(for example timberland-extended, acf-editor-palette) are NOT renamed: the framework addresses them by directory name.
"""
import sys
if sys.version_info < (3, 9):
    raise SystemExit('Python 3.9 or newer is required')
import argparse, json, os, pathlib, re, shutil, subprocess, tempfile

HERE = pathlib.Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import project_descriptor as pd

SKIP_COPY = ('node_modules', '.git', '.webpack-cache')
TEXT_LIMIT = 8 * 1024 * 1024


def clone(src, dst, skip=SKIP_COPY):
    shutil.copytree(src, dst, symlinks=True, ignore=shutil.ignore_patterns(*skip))


def rename_tree(root, mapping):
    """Rename entries (deepest first) and rewrite whole-slug text occurrences."""
    pattern = re.compile(r'(?<![A-Za-z0-9_-])(' + '|'.join(re.escape(k) for k in mapping) + r')(?![A-Za-z0-9_-])')
    changed = 0
    for folder, dirs, names in os.walk(root, topdown=False, followlinks=False):
        folder = pathlib.Path(folder)
        for name in names:
            path = folder / name
            if path.is_symlink():
                continue
            if path.stat().st_size <= TEXT_LIMIT:
                data = path.read_bytes()
                if b'\0' not in data:
                    try:
                        text = data.decode('utf-8')
                    except UnicodeDecodeError:
                        text = None
                    if text is not None:
                        new = pattern.sub(lambda m: mapping[m.group(1)], text)
                        if new != text:
                            path.write_text(new)
                            changed += 1
            new_name = pattern.sub(lambda m: mapping[m.group(1)], name)
            if new_name != name:
                path.rename(folder / new_name)
        for name in dirs:
            path = folder / name
            new_name = pattern.sub(lambda m: mapping[m.group(1)], name)
            if new_name != name and not path.is_symlink():
                path.rename(folder / new_name)
    return changed


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--name', required=True)
    ap.add_argument('--source-cache', type=pathlib.Path, required=True, help='existing project-cache (wp-content/, references/)')
    ap.add_argument('--source-runtime', type=pathlib.Path, required=True, help='existing runtime/ directory (framework, plugin/vendor, parent-theme*, child-theme)')
    ap.add_argument('--plugin-source', type=pathlib.Path, required=True)
    ap.add_argument('--framework-source', type=pathlib.Path, required=True)
    ap.add_argument('--parent-from', required=True)
    ap.add_argument('--child-from', required=True)
    ap.add_argument('--spare-from')
    ap.add_argument('--parent'); ap.add_argument('--child'); ap.add_argument('--spare')
    ap.add_argument('--vendor-path', default='vendor/pdrittenhouse/timberland', help='where the framework is vendored inside the parent theme')
    ap.add_argument('--layout', choices=pd.LAYOUTS, default='physical')
    ap.add_argument('--plugins', default='timberland-extended,acf-editor-palette')
    ap.add_argument('--image-block-plugin', default='timberland-extended')
    ap.add_argument('--source-reviewed', type=pathlib.Path, help='directory holding parent-build-receipt.json and child-build-receipt.json (existing private synthetic build records); copied as the reviewed-inputs example')
    ap.add_argument('--source-generated-child', type=pathlib.Path, help='an existing themegen-generated child theme directory; copied and renamed as the generated-child example operator input')
    ap.add_argument('--output', type=pathlib.Path, required=True)
    a = ap.parse_args(argv)
    out = a.output.resolve()
    pd.forbid_workspace(out)
    if out.exists():
        raise SystemExit('Refusing to overwrite an existing workspace: %s' % out)
    parent = a.parent or a.name + '-parent'
    child = a.child or a.name + '-child'
    spare = a.spare or a.name + '-spare'
    mapping = {a.parent_from: parent, a.child_from: child}
    if a.spare_from:
        mapping[a.spare_from] = spare
    themes_src = a.source_cache / 'wp-content/themes'
    for slug in mapping:
        if not (themes_src / slug / 'style.css').is_file():
            raise SystemExit('Source theme missing: ' + slug)
    out.mkdir(parents=True)
    # 1. project cache: themes renamed, plugins copied as-is
    cache = out / 'project-cache'
    (cache / 'wp-content/themes').mkdir(parents=True)
    (cache / 'wp-content/plugins').mkdir()
    for slug, new in mapping.items():
        clone(themes_src / slug, cache / 'wp-content/themes' / new)
    plugins = [p for p in a.plugins.split(',') if p]
    for plugin in plugins:
        clone(a.source_cache / 'wp-content/plugins' / plugin, cache / 'wp-content/plugins' / plugin)
    shutil.copytree(a.source_cache / 'references', cache / 'references')
    (cache / '.project-code-cache').write_text('Synthetic project cache derived by make_synthetic_project.py; deployment code only.\n')
    changed = rename_tree(cache, mapping)
    # theme dirs named exactly like a mapped slug were renamed already; pin the declared child selection explicitly
    parent_package = cache / 'wp-content/themes' / parent / 'package.json'
    meta = json.loads(parent_package.read_text())
    meta.setdefault('timberland', {})['childTheme'] = child
    parent_package.write_text(json.dumps(meta, indent=2) + '\n')
    # 2. framework vendoring inside the parent
    link = cache / 'wp-content/themes' / parent / a.vendor_path
    if link.is_symlink():
        link.unlink()
    elif link.exists():
        shutil.rmtree(link)
    link.parent.mkdir(parents=True, exist_ok=True)
    runtime_src = a.source_runtime.resolve()
    if a.layout == 'physical':
        clone(runtime_src / 'framework', link)
    else:
        link.symlink_to(os.path.relpath(out / 'framework', link.parent), target_is_directory=True)
    # 3. workspace roots: source repositories
    clone(a.plugin_source, out / 'plugin')
    clone(a.framework_source, out / 'framework', skip=SKIP_COPY + ('vendor',))
    clone(themes_src / a.parent_from, out / 'parent')
    clone(themes_src / a.child_from, out / 'child')
    if a.spare_from:
        clone(themes_src / a.spare_from, out / 'spare')
        rename_tree(out / 'spare', mapping)
    rename_tree(out / 'parent', mapping)
    rename_tree(out / 'child', mapping)
    # 4. runtime projections (physical copies; the descriptor names them)
    for rel in ('framework', 'plugin/vendor'):
        (out / 'runtime' / rel).parent.mkdir(parents=True, exist_ok=True)
        shutil.copytree(runtime_src / rel, out / 'runtime' / rel, symlinks=True)
    # reviewed projections and production vendors: REAL copies of existing private synthetic material (renamed), never empty placeholder directories. A role whose source is missing is
    # simply not created, and the full-matrix inventory then reports exactly which role is missing.
    framework_links = {'runtime/parent-theme': out / 'runtime/framework', 'runtime/parent-vendor': out / 'framework'}   # the one declared development link each linked tree may hold
    created = []
    for src_name, dest_rel in (('parent-theme', 'runtime/parent-theme'), ('child-theme', 'runtime/child-theme'), ('parent-theme-installed', 'runtime/parent-theme-installed'),
                               ('parent', 'runtime/parent-vendor'), ('parent-installed', 'runtime/parent-vendor-installed')):
        src = runtime_src / src_name
        if not src.is_dir():
            continue
        dest = out / dest_rel
        clone(src, dest)
        rename_tree(dest, mapping)
        declared = dest / a.vendor_path if dest_rel in framework_links else None
        for found in [x for x in dest.rglob('*') if x.is_symlink()]:
            if declared is not None and found == declared:
                found.unlink()
                found.symlink_to(framework_links[dest_rel], target_is_directory=True)
            else:
                raise SystemExit('Refusing an undeclared symlink in the synthetic projection %s: %s' % (dest_rel, found))
        created.append(dest_rel)
    if a.source_generated_child:
        generated = out / 'generated-child'
        clone(a.source_generated_child, generated)
        rename_tree(generated, {**mapping, a.source_generated_child.name: child})
        created.append('generated-child')
    if a.source_reviewed:
        reviewed = out / 'reviewed-inputs'
        reviewed.mkdir()
        for name in ('parent-build-receipt.json', 'child-build-receipt.json'):
            shutil.copy2(a.source_reviewed / name, reviewed / name)
        rename_tree(reviewed, mapping)
        created.append('reviewed-inputs')
    descriptor = {
        'descriptor_version': pd.VERSION, 'project': a.name,
        'roots': dict({'framework': 'framework', 'plugin': 'plugin', 'parent': 'parent', 'child': 'child'}, **({'spare': 'spare'} if a.spare_from else {})),
        'themes': {'parent': parent, 'child': child, 'child_template': parent, 'extra': [spare] if a.spare_from else []},
        'plugins': plugins, 'image_block_plugin': a.image_block_plugin,
        'framework_install': {'vendor_path': a.vendor_path, 'layout': a.layout},
        'projections': {'framework': 'runtime/framework', 'plugin_vendor': 'runtime/plugin/vendor', 'parent_theme': 'runtime/parent-theme',
                        'child_theme': 'runtime/child-theme', 'parent_theme_installed': 'runtime/parent-theme-installed'},
        'outputs': {'project_cache': 'project-cache', 'development_project': 'development-project', 'evidence': 'evidence'},
        'visual_config': 'tests/visual.config.js'}
    (out / 'project-descriptor.json').write_text(json.dumps(descriptor, indent=2) + '\n')
    for marker in ('.phase5-isolated',):
        (out / marker).write_text('')
    pd.load(out / 'project-descriptor.json')  # the generated descriptor must validate
    # the source roots are fresh LOCAL repositories (no remote, one synthetic commit) so the maintained projection producers, which read git-visible files, work unchanged
    for name in ('framework', 'plugin', 'parent', 'child') + (('spare',) if a.spare_from else ()):
        for cmd in (['init', '-q'], ['add', '-A'], ['-c', 'user.name=synthetic', '-c', 'user.email=synthetic@example.invalid', 'commit', '-q', '-m', 'synthetic fixture']):
            subprocess.run(['git', '-C', str(out / name)] + cmd, check=True, capture_output=True)
    (out / 'SYNTHETIC.md').write_text('Synthetic fixture workspace derived by make_synthetic_project.py from private synthetic material. Not a real project. No approvals, credentials or accounts.\n')
    print(json.dumps({'created_roles': created, 'workspace': str(out), 'parent': parent, 'child': child, 'spare': spare if a.spare_from else None, 'layout': a.layout, 'files_rewritten': changed}))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
