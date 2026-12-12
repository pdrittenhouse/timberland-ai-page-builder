"""Controls for the project descriptor. Every refusal is asserted by its stable reason code, not only by failing."""
import sys
if sys.version_info < (3, 9):
    raise SystemExit('Python 3.9 or newer is required')
import copy, json, os, pathlib, subprocess, tempfile, unittest
HERE = pathlib.Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import project_descriptor as pd


def make_workspace(root, parent='demo-parent', child='demo-child'):
    for name in ('framework', 'plugin'):
        (root / name).mkdir()
    (root / 'parent').mkdir()
    (root / 'parent/style.css').write_text('/*\nTheme Name: Parent\n*/\n')
    (root / 'parent/package.json').write_text(json.dumps({'timberland': {'childTheme': child}}))
    (root / 'child').mkdir()
    (root / 'child/style.css').write_text('/*\nTheme Name: Child\nTemplate: %s\n*/\n' % parent)


def good(parent='demo-parent', child='demo-child'):
    return {'descriptor_version': 1, 'project': 'demo', 'roots': {'framework': 'framework', 'plugin': 'plugin', 'parent': 'parent', 'child': 'child'},
            'themes': {'parent': parent, 'child': child, 'child_template': parent}, 'plugins': ['example-extension'], 'image_block_plugin': 'example-extension',
            'framework_install': {'vendor_path': 'vendor/example-vendor/example-framework', 'layout': 'physical', 'layouts': ['physical', 'development-link']},
            'projections': {'framework': 'runtime/framework', 'plugin_vendor': 'runtime/plugin/vendor', 'parent_theme': 'runtime/parent-theme', 'child_theme': 'runtime/child-theme', 'parent_theme_installed': 'runtime/parent-theme-installed'},
            'outputs': {'project_cache': 'project-cache', 'development_project': 'development-project', 'evidence': 'evidence'}}


class DescriptorControls(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix='descriptor-control-')
        self.addCleanup(self.tmp.cleanup)
        self.root = pathlib.Path(self.tmp.name).resolve()
        make_workspace(self.root)

    def refused(self, code, raw=None, workspace=None):
        with self.assertRaises(pd.DescriptorError) as caught:
            pd.validate(raw if raw is not None else good(), workspace or self.root)
        self.assertEqual(caught.exception.code, code, str(caught.exception))
        return str(caught.exception)

    def test_valid_descriptor_and_runtime_view(self):
        d = pd.validate(good(), self.root)
        view = d.runtime_view()
        self.assertEqual((view['parent'], view['child'], view['vendor_path']), ('demo-parent', 'demo-child', 'vendor/example-vendor/example-framework'))
        self.assertNotIn(str(self.root), json.dumps(view), 'the runtime view carries names and relative layout only, never host paths')

    def test_wrong_parent_relationship_in_descriptor(self):
        raw = good(); raw['themes']['child_template'] = 'someone-else'
        self.assertIn('is not the parent slug', self.refused('wrong-parent-relationship', raw))

    def test_wrong_parent_relationship_in_child_source(self):
        (self.root / 'child/style.css').write_text('/*\nTemplate: other-parent\n*/\n')
        self.assertIn('declares Template "other-parent"', self.refused('wrong-parent-relationship'))

    def test_wrong_child_selection_in_parent_package(self):
        (self.root / 'parent/package.json').write_text(json.dumps({'timberland': {'childTheme': 'not-the-child'}}))
        self.assertIn('childTheme', self.refused('wrong-parent-relationship'))

    def test_missing_required_inputs(self):
        for key in ('themes', 'framework_install', 'projections', 'outputs', 'roots', 'project'):
            raw = good(); del raw[key]
            self.assertIn(key, self.refused('missing-input', raw))
        raw = good(); del raw['themes']['parent']
        self.assertIn('themes.parent', self.refused('missing-input', raw))
        with self.assertRaises(pd.DescriptorError) as caught:
            pd.load(self.root / 'absent.json')
        self.assertEqual(caught.exception.code, 'missing-input')
        with self.assertRaises(pd.DescriptorError) as caught:
            pd.load(None)
        self.assertEqual(caught.exception.code, 'missing-input')

    def test_missing_source_root(self):
        os.rmdir(self.root / 'plugin')
        self.assertIn('roots.plugin', self.refused('missing-input'))

    def test_escaping_symlink_root(self):
        outside = pathlib.Path(tempfile.mkdtemp(prefix='descriptor-outside-')).resolve()
        self.addCleanup(lambda: outside.rmdir())
        (outside / 'style.css').write_text('x')
        os.rename(self.root / 'plugin', self.root / 'plugin-real')
        os.symlink(outside, self.root / 'plugin')
        self.assertIn('outside the private workspace', self.refused('symlink-escape'))
        (self.root / 'plugin').unlink(); (outside / 'style.css').unlink()

    def test_escaping_symlink_inside_output_path(self):
        outside = pathlib.Path(tempfile.mkdtemp(prefix='descriptor-outside-')).resolve()
        self.addCleanup(lambda: outside.rmdir())
        os.symlink(outside, self.root / 'project-cache')
        self.assertIn('project_cache', self.refused('symlink-escape'))

    def test_forbidden_destinations(self):
        home = str(pathlib.Path(os.path.expanduser('~')).resolve())
        raw = good(); raw['outputs']['project_cache'] = home + '/project-cache'
        self.assertIn('must be relative', self.refused('forbidden-destination', raw))
        raw = good(); raw['outputs']['evidence'] = '../outside-evidence'
        self.assertIn('stay inside the workspace', self.refused('forbidden-destination', raw))
        raw = good(); raw['outputs']['development_project'] = '~/dev'
        self.refused('forbidden-destination', raw)
        raw = good(); raw['projections']['framework'] = 'cache/wp-content/themes/live-theme/runtime'
        self.assertIn('live theme directory', self.refused('forbidden-destination', raw))

    def test_forbidden_workspaces(self):
        home = pathlib.Path(os.path.expanduser('~')).resolve()
        self.assertIn('home directory', self.refused('forbidden-destination', workspace=home))
        self.assertIn('home directory', self.refused('forbidden-destination', workspace=home.parent))
        with tempfile.TemporaryDirectory(prefix='live-', dir=str(self.root)) as live:
            themed = pathlib.Path(live) / 'wp-content/themes/site'
            themed.mkdir(parents=True)
            self.assertIn('live theme directory', self.refused('forbidden-destination', workspace=themed))
        if pathlib.Path('/usr/local').is_dir():
            self.assertIn('private temporary directory', self.refused('forbidden-destination', workspace=pathlib.Path('/usr/local')))

    def test_malformed(self):
        raw = good(); raw['themes']['parent'] = 'Bad Slug'
        self.refused('malformed', raw)
        raw = good(); raw['framework_install']['vendor_path'] = 'vendor/only-one'
        self.refused('malformed', raw)
        raw = good(); raw['surprise'] = 1
        self.assertIn('unknown descriptor keys', self.refused('malformed', raw))
        raw = good(); raw['framework_install']['layout'] = 'copied'
        self.refused('malformed', raw)
        path = self.root / 'broken.json'; path.write_text('{nope')
        with self.assertRaises(pd.DescriptorError) as caught:
            pd.load(path)
        self.assertEqual(caught.exception.code, 'malformed')

    def test_cli_prints_the_reason(self):
        raw = good(); raw['themes']['child_template'] = 'other'
        path = self.root / 'project-descriptor.json'; path.write_text(json.dumps(raw))
        r = subprocess.run([sys.executable, str(HERE / 'project_descriptor.py'), '--project-descriptor', str(path)], capture_output=True, text=True)
        self.assertEqual(r.returncode, 2)
        self.assertIn('DESCRIPTOR REFUSED [wrong-parent-relationship]', r.stderr)
        r = subprocess.run([sys.executable, str(HERE / 'project_descriptor.py')], capture_output=True, text=True, env={k: v for k, v in os.environ.items() if k != pd.ENV})
        self.assertEqual(r.returncode, 2)
        self.assertIn('[missing-input]', r.stderr)

    def test_runner_refuses_before_provisioning_anything(self):
        env = {k: v for k, v in os.environ.items() if k != pd.ENV}
        r = subprocess.run([sys.executable, str(HERE / 'run.py'), '--core-cache', str(self.root), '--project-cache', str(self.root), '--output', str(self.root / 'out')], capture_output=True, text=True, env=env)
        self.assertNotEqual(r.returncode, 0)
        self.assertIn('Project descriptor refused [missing-input]', r.stderr)
        self.assertFalse((self.root / 'out').exists())

    def run_runner(self, raw):
        path = self.root / 'project-descriptor.json'
        path.write_text(json.dumps(raw))
        env = {k: v for k, v in os.environ.items() if k != pd.ENV}
        r = subprocess.run([sys.executable, str(HERE / 'run.py'), '--core-cache', str(self.root), '--project-cache', str(self.root / 'project-cache'), '--output', str(self.root / 'out'),
                            '--project-descriptor', str(path)], capture_output=True, text=True, env=env)
        self.assertNotEqual(r.returncode, 0)
        self.assertFalse((self.root / 'out').exists(), 'the runner must refuse before provisioning anything')
        return r.stderr

    def test_runner_refuses_a_wrong_parent_relationship(self):
        raw = good(); raw['themes']['child_template'] = 'someone-else'
        self.assertIn('Project descriptor refused [wrong-parent-relationship]', self.run_runner(raw))

    def test_runner_refuses_a_forbidden_destination(self):
        raw = good(); raw['outputs']['project_cache'] = str(pathlib.Path(os.path.expanduser('~')).resolve() / 'project-cache')
        self.assertIn('Project descriptor refused [forbidden-destination]', self.run_runner(raw))

    def test_runner_refuses_an_escaping_symlink(self):
        outside = pathlib.Path(tempfile.mkdtemp(prefix='descriptor-outside-')).resolve()
        self.addCleanup(lambda: outside.rmdir())
        os.rename(self.root / 'framework', self.root / 'framework-real')
        os.symlink(outside, self.root / 'framework')
        self.assertIn('Project descriptor refused [symlink-escape]', self.run_runner(good()))
        (self.root / 'framework').unlink()

    def test_runner_refuses_a_framework_layout_the_descriptor_does_not_support(self):
        raw = good(); raw['framework_install']['layout'] = 'development-link'; raw['framework_install']['layouts'] = ['development-link']
        workspace_check = subprocess.run([sys.executable, '-c', 'import sys;sys.path.insert(0,%r);import project_descriptor as p;d=p.validate(%r,__import__("pathlib").Path(%r));print(d.layouts)' % (str(HERE), raw, str(self.root))], capture_output=True, text=True)
        self.assertEqual(workspace_check.stdout.strip(), "['development-link']", workspace_check.stderr)


if __name__ == '__main__':
    unittest.main()
