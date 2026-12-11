"""The one validated project descriptor for the isolated harness.

A descriptor is a small JSON file (schema: project-descriptor.schema.json, documented in project-descriptor.md) that names the
parent/child themes, the child's Template relationship, where the framework is vendored inside the parent and whether that is a
physical installation or a supported development link, the project plugins and the runtime projections / output locations.
Every harness entry loads it through this module; node and PHP entries receive the runtime subset (`runtime_view`) as a JSON file
generated inside the scratch tree (environment variable TAIPB_PROJECT_RUNTIME for node, /web/project-runtime.json for PHP).

Refusals raise DescriptorError carrying a stable `code` so controls can assert the reason, not just the failure.
"""
import sys
if sys.version_info < (3, 9):
    raise SystemExit('Python 3.9 or newer is required')
import json, os, pathlib, re, tempfile

VERSION = 1
SLUG = re.compile(r'^[a-z0-9][a-z0-9-]{0,62}$')
VENDOR_PATH = re.compile(r'^vendor/[a-z0-9][a-z0-9._-]*/[a-z0-9][a-z0-9._-]*$')
LAYOUTS = ('physical', 'development-link')
ROOT_KEYS = ('framework', 'plugin', 'parent', 'child')
OPTIONAL_ROOT_KEYS = ('spare',)  # the second child theme repository, when the project has one
PROJECTION_KEYS = ('framework', 'plugin_vendor', 'parent_theme', 'child_theme', 'parent_theme_installed')
OUTPUT_KEYS = ('project_cache', 'development_project', 'evidence')
# Reviewed material the full-matrix source inventory binds besides the five repositories and the five projections: the parent theme's production vendor tree in both framework layouts and the
# directory of reviewed-identity inputs (build receipts and reviewed specs). Optional; the defaults are used when absent. The packet role names stay the stable identifiers below.
INVENTORY_ROLE_KEYS = ('parent_vendor', 'parent_vendor_installed', 'reviewed_inputs')
INVENTORY_ROLE_DEFAULTS = {'parent_vendor': 'runtime/parent-vendor', 'parent_vendor_installed': 'runtime/parent-vendor-installed', 'reviewed_inputs': 'reviewed-inputs'}
# packet role name (stable identifier recorded in every inventory) for each descriptor location
PACKET_ROLE_NAMES = {'framework': 'runtime/framework', 'plugin_vendor': 'runtime/plugin/vendor', 'parent_theme': 'runtime/parent-theme', 'child_theme': 'runtime/child-theme',
                     'parent_theme_installed': 'runtime/parent-theme-installed', 'parent_vendor': 'runtime/parent', 'parent_vendor_installed': 'runtime/parent-installed', 'reviewed_inputs': 'work/C/final'}
ENV = 'TAIPB_PROJECT_DESCRIPTOR'
TOP_KEYS = ('descriptor_version', 'project', 'roots', 'themes', 'plugins', 'image_block_plugin', 'framework_install', 'projections', 'outputs', 'inventory_roles', 'visual_config')
PROTECTED_HOME_PARTS = ('Local Sites', 'Documents', 'Desktop', 'Library', 'Downloads')


class DescriptorError(Exception):
    def __init__(self, code, message):
        super().__init__('%s: %s' % (code, message))
        self.code = code


def _need(condition, code, message):
    if not condition:
        raise DescriptorError(code, message)


def _relative(value, label, code='path-escape'):
    _need(isinstance(value, str) and value, 'missing-input', label + ' must be a non-empty relative path')
    p = pathlib.PurePosixPath(value)
    _need(not p.is_absolute() and '..' not in p.parts and not value.startswith('~'), code, '%s must be relative and stay inside the workspace: %r' % (label, value))
    return value


def _inside(workspace, rel, label, must_exist=False):
    """Resolve rel under workspace; refuse symlink escapes and protected/live locations."""
    lexical = workspace / rel
    resolved = lexical.resolve()
    _need(resolved.is_relative_to(workspace) and resolved != workspace, 'symlink-escape' if lexical.exists() or lexical.is_symlink() else 'path-escape',
          '%s resolves outside the private workspace: %s' % (label, resolved))
    parts = resolved.relative_to(workspace).parts
    for i in range(len(parts)):
        _need(not (workspace.joinpath(*parts[:i + 1])).is_symlink() or workspace.joinpath(*parts[:i + 1]).resolve().is_relative_to(workspace), 'symlink-escape', label + ' crosses a symlink leaving the workspace')
    _need(not must_exist or lexical.exists(), 'missing-input', '%s does not exist: %s' % (label, rel))
    return resolved


def forbid_workspace(workspace):
    home = pathlib.Path(os.path.expanduser('~')).resolve()
    _need(workspace != home and not home.is_relative_to(workspace), 'forbidden-destination', 'the workspace may not be the home directory or contain it: %s' % workspace)
    if workspace.is_relative_to(home):
        top = workspace.relative_to(home).parts[:1]
        _need(not (top and top[0] in PROTECTED_HOME_PARTS), 'forbidden-destination', 'the workspace is inside a protected home location: %s' % workspace)
    parts = workspace.parts
    for i in range(len(parts) - 1):
        _need(not (parts[i] == 'wp-content' and parts[i + 1] == 'themes'), 'forbidden-destination', 'the workspace is inside a live theme directory: %s' % workspace)
    _need(workspace.is_relative_to(pathlib.Path(tempfile.gettempdir()).resolve()), 'forbidden-destination', 'the workspace must live under the private temporary directory (TMPDIR): %s' % workspace)


def load(path, workspace=None, verify_sources=True):
    """Load and validate. `workspace` defaults to the descriptor's directory. Returns a Descriptor."""
    _need(path is not None and str(path) != '', 'missing-input', 'a project descriptor (--project-descriptor) is required')
    path = pathlib.Path(path)
    _need(path.is_file(), 'missing-input', 'project descriptor not found: %s' % path)
    try:
        raw = json.loads(path.read_text())
    except ValueError as error:
        raise DescriptorError('malformed', 'descriptor is not valid JSON: %s' % error)
    ws = pathlib.Path(workspace if workspace else path.resolve().parent).resolve()
    return validate(raw, ws, verify_sources)


def validate(raw, workspace, verify_sources=True):
    _need(isinstance(raw, dict), 'malformed', 'descriptor must be an object')
    unknown = sorted(set(raw) - set(TOP_KEYS))
    _need(not unknown, 'malformed', 'unknown descriptor keys: %s' % unknown)
    _need(raw.get('descriptor_version') == VERSION, 'malformed', 'descriptor_version must be %d' % VERSION)
    for key in ('project', 'roots', 'themes', 'framework_install', 'projections', 'outputs'):
        _need(key in raw, 'missing-input', 'descriptor input missing: ' + key)
    _need(SLUG.match(str(raw['project'])), 'malformed', 'project must be a lowercase slug')
    workspace = pathlib.Path(workspace).resolve()
    forbid_workspace(workspace)
    roots = raw['roots']
    _need(isinstance(roots, dict) and set(ROOT_KEYS) <= set(roots) <= set(ROOT_KEYS) | set(OPTIONAL_ROOT_KEYS), 'missing-input', 'roots must name %s (and optionally %s)' % (ROOT_KEYS, OPTIONAL_ROOT_KEYS))
    themes = raw['themes']
    _need(isinstance(themes, dict), 'malformed', 'themes must be an object')
    for key in ('parent', 'child', 'child_template'):
        _need(key in themes, 'missing-input', 'descriptor input missing: themes.' + key)
        _need(SLUG.match(str(themes[key])), 'malformed', 'themes.%s is not a valid theme slug: %r' % (key, themes[key]))
    extra = themes.get('extra', [])
    _need(isinstance(extra, list) and all(isinstance(x, str) and SLUG.match(x) for x in extra), 'malformed', 'themes.extra must be a list of slugs')
    _need(themes['parent'] != themes['child'], 'wrong-parent-relationship', 'parent and child must be different themes')
    _need(themes['child_template'] == themes['parent'], 'wrong-parent-relationship', 'the child Template (%s) is not the parent slug (%s)' % (themes['child_template'], themes['parent']))
    _need(len({themes['parent'], themes['child'], *extra}) == 2 + len(extra), 'malformed', 'theme slugs must be distinct')
    plugins = raw.get('plugins', [])
    _need(isinstance(plugins, list) and all(isinstance(x, str) and SLUG.match(x) for x in plugins), 'malformed', 'plugins must be a list of slugs')
    image_plugin = raw.get('image_block_plugin')
    _need(image_plugin is None or image_plugin in plugins, 'malformed', 'image_block_plugin must be one of plugins')
    install = raw['framework_install']
    _need(isinstance(install, dict) and install.get('layout') in LAYOUTS, 'malformed', 'framework_install.layout must be one of %s' % (LAYOUTS,))
    layouts = install.get('layouts', [install['layout']])
    _need(isinstance(layouts, list) and install['layout'] in layouts and all(x in LAYOUTS for x in layouts), 'malformed', 'framework_install.layouts must list the supported layouts including layout')
    _need(VENDOR_PATH.match(str(install.get('vendor_path', ''))), 'malformed', 'framework_install.vendor_path must look like vendor/<vendor>/<package>')
    projections, outputs = raw['projections'], raw['outputs']
    _need(isinstance(projections, dict) and set(projections) == set(PROJECTION_KEYS), 'missing-input', 'projections must name exactly %s' % (PROJECTION_KEYS,))
    _need(isinstance(outputs, dict) and set(outputs) == set(OUTPUT_KEYS), 'missing-input', 'outputs must name exactly %s' % (OUTPUT_KEYS,))
    visual = raw.get('visual_config', 'tests/visual.config.js')
    _relative(visual, 'visual_config')
    declared_roles = raw.get('inventory_roles', {})
    _need(isinstance(declared_roles, dict) and set(declared_roles) <= set(INVENTORY_ROLE_KEYS), 'malformed', 'inventory_roles may only name %s' % (INVENTORY_ROLE_KEYS,))
    inventory_roles = dict(INVENTORY_ROLE_DEFAULTS, **declared_roles)
    resolved = {'roots': {}, 'projections': {}, 'outputs': {}, 'inventory_roles': {}}
    for group, source in (('roots', roots), ('projections', projections), ('outputs', outputs), ('inventory_roles', inventory_roles)):
        for key, rel in source.items():
            code = 'path-escape' if group == 'roots' else 'forbidden-destination'
            _relative(rel, group + '.' + key, code)
            if group != 'roots':
                segments = pathlib.PurePosixPath(rel).parts
                _need(not any(segments[i] == 'wp-content' and segments[i + 1] == 'themes' for i in range(len(segments) - 1)), 'forbidden-destination', '%s.%s points into a live theme directory: %s' % (group, key, rel))
            resolved[group][key] = _inside(workspace, rel, group + '.' + key, must_exist=(group == 'roots' and verify_sources))
    all_paths = [p for g in resolved.values() for p in g.values()]
    _need(len(set(all_paths)) == len(all_paths), 'malformed', 'descriptor locations must be distinct')
    descriptor = Descriptor(raw, workspace, resolved)
    if verify_sources:
        descriptor.verify_sources()
    return descriptor


class Descriptor:
    def __init__(self, raw, workspace, resolved):
        self.raw, self.workspace, self.resolved = raw, workspace, resolved
        self.project = raw['project']
        self.parent, self.child = raw['themes']['parent'], raw['themes']['child']
        self.extra_themes = list(raw['themes'].get('extra', []))
        self.themes = [self.parent, self.child] + self.extra_themes
        self.plugins = list(raw.get('plugins', []))
        self.image_block_plugin = raw.get('image_block_plugin')
        self.vendor_path = raw['framework_install']['vendor_path']
        self.layout = raw['framework_install']['layout']
        self.layouts = list(raw['framework_install'].get('layouts', [self.layout]))
        self.visual_config = raw.get('visual_config', 'tests/visual.config.js')
        self.roots, self.projections, self.outputs = resolved['roots'], resolved['projections'], resolved['outputs']
        self.inventory_roles = resolved['inventory_roles']

    def role_paths(self):
        """{packet role name: workspace-relative POSIX path} for the eight non-repository roles of the full-matrix source inventory."""
        found = {}
        for key, name in PACKET_ROLE_NAMES.items():
            location = self.projections[key] if key in self.projections else self.inventory_roles[key]
            found[name] = location.relative_to(self.workspace).as_posix()
        return found

    def verify_sources(self):
        """The declared parent/child source roots must really be those themes, and the child's Template header must name the parent."""
        for role, slug in (('parent', self.parent), ('child', self.child)):
            style = self.roots[role] / 'style.css'
            _need(style.is_file(), 'missing-input', 'the %s source root has no style.css: %s' % (role, self.roots[role]))
        header = _template_header(self.roots['child'] / 'style.css')
        _need(header == self.raw['themes']['child_template'], 'wrong-parent-relationship',
              'the child source declares Template "%s" but the descriptor parent is "%s"' % (header, self.parent))
        package = self.roots['parent'] / 'package.json'
        if package.is_file():
            declared = (json.loads(package.read_text()).get('timberland') or {}).get('childTheme')
            _need(declared in (None, self.child), 'wrong-parent-relationship', 'parent package.json timberland.childTheme names "%s", not the descriptor child "%s"' % (declared, self.child))
        for role in ('framework', 'plugin'):
            _need(self.roots[role].is_dir(), 'missing-input', 'the %s source root is missing' % role)

    def theme_path(self, name):
        return 'wp-content/themes/' + name

    def runtime_view(self, selected_layout=None):
        """The subset node and PHP entries receive: names and relative layout only, no host paths."""
        return {'version': VERSION, 'project': self.project, 'parent': self.parent, 'child': self.child, 'extra_themes': self.extra_themes,
                'plugins': self.plugins, 'image_block_plugin': self.image_block_plugin, 'vendor_path': self.vendor_path, 'layout': self.layout, 'layouts': self.layouts,
                'visual_config': self.visual_config, 'layout_selected': selected_layout}

    def write_runtime(self, directory, selected_layout=None):
        directory = pathlib.Path(directory)
        target = directory / 'project-runtime.json'
        target.write_text(json.dumps(self.runtime_view(selected_layout), indent=2, sort_keys=True) + '\n')
        return target


def _template_header(style):
    for line in style.read_text(errors='replace').splitlines()[:60]:
        m = re.match(r'^\s*\*?\s*Template:\s*(\S+)\s*$', line)
        if m:
            return m.group(1)
    return None


def add_arguments(parser):
    parser.add_argument('--project-descriptor', type=pathlib.Path, help='Validated project descriptor (project_descriptor.py); required by every project-cache mode')
    parser.add_argument('--project-workspace', type=pathlib.Path, help='Workspace root the descriptor paths are relative to (default: the descriptor directory)')


def from_args(args, required=True):
    if args.project_descriptor is None and os.environ.get(ENV):
        args.project_descriptor = pathlib.Path(os.environ[ENV])
    if args.project_descriptor is None:
        if required:
            raise DescriptorError('missing-input', 'a project descriptor (--project-descriptor) is required')
        return None
    return load(args.project_descriptor, args.project_workspace)


def main(argv=None):
    import argparse
    parser = argparse.ArgumentParser(description='Validate a project descriptor and print its runtime view.')
    add_arguments(parser)
    args = parser.parse_args(argv)
    try:
        d = from_args(args)
    except DescriptorError as error:
        sys.stderr.write('DESCRIPTOR REFUSED [%s]: %s\n' % (error.code, error))
        return 2
    print(json.dumps(d.runtime_view(), indent=2, sort_keys=True))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
