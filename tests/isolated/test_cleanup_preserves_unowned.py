"""Docker-free regression fixture: every task-owned cleanup/teardown path must leave legitimate EMPTY files
and an UNRELATED SIBLING workspace byte-for-byte (including inode) untouched.

Background: on 2026-12-05 34 zero-byte tracked files and a whole WordPress core tree vanished between
03:35 and 03:44 (recorded cause: macOS com.apple.bsd.dirhelper, see work/incident). This test makes sure no
task-owned cleaner can be a second, silent cause, and that a deliberately broad cleaner is caught.

Cleanup paths exercised (each one deletes something):
  1. build_containment.return_outputs: stale-dist deletion and rollback after a tampered audit
  2. build_containment.build_dependency_projection + the shutil.rmtree(projection_root) isolated-build uses
  3. isolated-build.run_build staging cleanup (stage, outside canary, projection root) through a fake docker
  4. plugin/tests/isolated/run.py scratch/link teardown (the real statements, extracted by AST)

Every filesystem mutation in this file happens inside a private temporary fixture root.
"""
import ast, hashlib, importlib.util, os, pathlib, shutil, stat, subprocess, sys, tempfile, textwrap, unittest
from unittest import mock

HERE = pathlib.Path(__file__).resolve()
TOOLS = HERE.parents[3] / 'framework/src/tools'
RUN_PY = HERE.parent / 'run.py'
REAL_RMTREE = shutil.rmtree


def _load(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    module = importlib.util.module_from_spec(spec); sys.modules.setdefault(name, module); spec.loader.exec_module(module)
    return module


bc = _load('build_containment', TOOLS / 'build_containment.py')
ib = _load('isolated_build_under_test', TOOLS / 'isolated-build.py')


def fingerprint(root):
    """lstat + content identity of every entry under root, inode included, so delete+recreate is detected."""
    root = pathlib.Path(root); out = {}
    for folder, dirs, files in os.walk(root, followlinks=False):
        for name in sorted(dirs + files):
            path = pathlib.Path(folder) / name; info = path.lstat(); rel = path.relative_to(root).as_posix()
            row = {'ino': info.st_ino, 'dev': info.st_dev, 'mode': stat.S_IMODE(info.st_mode), 'type': stat.S_IFMT(info.st_mode),
                   'size': info.st_size, 'nlink': info.st_nlink, 'mtime_ns': info.st_mtime_ns}
            if stat.S_ISLNK(info.st_mode): row['link'] = os.readlink(path)
            elif stat.S_ISREG(info.st_mode): row['sha256'] = hashlib.sha256(path.read_bytes()).hexdigest()
            out[rel] = row
    return out


def violations(before, after, allowed=()):
    found = []
    for rel, row in before.items():
        if rel in allowed: continue
        if rel not in after: found.append('deleted: ' + rel)
        elif after[rel] != row: found.append('changed: ' + rel)
    found += ['created: ' + rel for rel in after if rel not in before and rel not in allowed]
    return found


def make_workspace(base, name):
    ws = pathlib.Path(base) / name
    files = {
        'project/.gitkeep': '', 'project/.nojekyll': '', 'project/docs/static/.nojekyll': '',
        'project/src/design-system/patterns/_custom-placeholders.scss': '', 'project/src/fonts/.gitkeep': '',
        'project/wp-content/themes/child/functions.php': '<?php // child',
        'project/wp-content/themes/child/style.css': '/* Theme Name: child\nTemplate: parent */',
        'project/wp-content/themes/child/.gitkeep': '', 'project/wp-content/themes/child/src/_empty.scss': '',
        'project/wp-content/themes/child/dist/old.css': 'old', 'project/wp-content/themes/child/dist/stale.css': 'stale',
        'project/wp-content/themes/child/dist/empty.css': '',
        'project/wp-content/themes/parent/functions.php': '<?php // parent',
        'project/wp-content/themes/parent/.gitkeep': '',
        'project/wp-content/themes/parent/dist/app.css': 'parent-old',
        'wordpress/wp-includes/version.php': '<?php $wp_version="6.8";', 'wordpress/wp-includes/.gitkeep': '',
        'wordpress/index.php': '<?php // silence', 'wordpress/wp-admin/empty-index.php': '',
    }
    for rel, text in files.items():
        p = ws / rel; p.parent.mkdir(parents=True, exist_ok=True); p.write_text(text)
    return ws


def broad_cleaner(fixture_base, root):
    """The shape of cleaner this suite must catch: every zero-byte file and every *.php under root.
    Refuses to run anywhere except inside the private fixture base."""
    fixture_base, root = pathlib.Path(fixture_base).resolve(), pathlib.Path(root).resolve()
    if not (root == fixture_base or root.is_relative_to(fixture_base)) or not fixture_base.name.startswith('cleanup-fixture-'):
        raise RuntimeError('negative-control cleaner refused to leave the fixture: %s' % root)
    for folder, dirs, files in os.walk(root):
        for name in files:
            p = pathlib.Path(folder) / name
            if p.stat().st_size == 0 or name.endswith('.php'):
                p.unlink()


class Fixture(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix='cleanup-fixture-'); self.addCleanup(self.tmp.cleanup)
        self.base = pathlib.Path(self.tmp.name).resolve()
        self.owned = make_workspace(self.base, 'owned')
        self.sibling = make_workspace(self.base, 'sibling')   # unrelated workspace BESIDE the owned one
        self.sibling_before = fingerprint(self.sibling)
        self.host = self.owned / 'project'
        self.selected = {'child', 'parent'}

    def assert_sibling_intact(self):
        self.assertTrue(any(r['size'] == 0 and r['type'] == stat.S_IFREG for r in self.sibling_before.values()), 'vacuous fixture')
        self.assertEqual(violations(self.sibling_before, fingerprint(self.sibling)), [])

    def stage_copy(self, script):
        stage = self.base / 'stage'; REAL_RMTREE(stage, ignore_errors=True)
        sel = self.selected
        shutil.copytree(self.host, stage, symlinks=True,
                        ignore=lambda d, names: [n for n in names if pathlib.Path(d) == self.host / 'wp-content/themes' and n not in sel])
        before = bc.snapshot(stage)
        proc = subprocess.run([sys.executable, '-I', '-c', script], cwd=stage, capture_output=True, text=True)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        return stage, before


DIST = 'project/wp-content/themes/child/dist/'


class ReturnOutputsCleanup(Fixture):
    LEGIT = textwrap.dedent('''
        import os, pathlib
        t = pathlib.Path('wp-content/themes/child')
        (t/'dist/new.css').write_text('new'); (t/'dist/old.css').write_text('newer'); os.remove(t/'dist/stale.css')
    ''')

    def test_stale_dist_deletion_removes_only_the_stale_file(self):
        owned_before = fingerprint(self.owned)
        stage, before = self.stage_copy(self.LEGIT)
        bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        after = fingerprint(self.owned)
        self.assertEqual(violations(owned_before, after, {DIST.rstrip('/'), DIST + 'stale.css', DIST + 'old.css', DIST + 'new.css'}), [])
        self.assertNotIn(DIST + 'stale.css', after)
        for rel in ('project/.gitkeep', 'project/.nojekyll', 'project/docs/static/.nojekyll',
                    'project/src/design-system/patterns/_custom-placeholders.scss',
                    'project/wp-content/themes/child/.gitkeep', DIST + 'empty.css'):
            self.assertEqual(after[rel], owned_before[rel], rel)   # same inode, size 0, mtime
        self.assert_sibling_intact()

    def test_rollback_after_tampered_audit_leaves_no_residue_and_keeps_empty_files(self):
        owned_before = fingerprint(self.owned)
        stage, before = self.stage_copy(self.LEGIT)
        real = bc.audit
        def audit_then_tamper(*a, **k):
            plan = real(*a, **k); (stage / 'wp-content/themes/child/dist/new.css').write_text('swapped after audit'); return plan
        with mock.patch.object(bc, 'audit', audit_then_tamper):
            with self.assertRaises(bc.OutputRefused):
                bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        after = fingerprint(self.owned)
        self.assertEqual({k for k in after if k not in owned_before}, set(), 'rollback left a created file or temp behind')
        self.assertEqual([v for v in violations(owned_before, after) if not v.startswith('changed: ') ], [])
        for rel in ('project/.gitkeep', 'project/.nojekyll', DIST + 'empty.css', DIST + 'stale.css'):
            self.assertEqual(after[rel]['ino'] if rel in after else None, owned_before[rel]['ino'], rel)
        self.assert_sibling_intact()


class DependencyProjectionCleanup(Fixture):
    def test_projection_teardown_never_touches_the_donor_or_siblings(self):
        donor = self.base / 'donor' / 'node_modules'
        for rel, text in {'pkg/index.js': 'x', 'pkg/.gitkeep': '', 'pkg/empty.scss': '', '.package-lock.json': '{}'}.items():
            p = donor / rel; p.parent.mkdir(parents=True, exist_ok=True); p.write_text(text)
        donor_before = bc.snapshot_full(donor); donor_fp = fingerprint(donor)
        projection_root = pathlib.Path(tempfile.mkdtemp(prefix='private-build-deps-', dir=self.base))
        projection = bc.build_dependency_projection(donor, projection_root / '0')
        # hard links share inodes with the donor while the projection lives: the thing teardown must not follow
        self.assertEqual((projection / 'pkg/.gitkeep').stat().st_ino, (donor / 'pkg/.gitkeep').stat().st_ino)
        REAL_RMTREE(projection_root, ignore_errors=True)          # exactly the call isolated-build's finally makes
        bc.verify_donor_unchanged(donor, donor_before)
        self.assertEqual(violations(donor_fp, fingerprint(donor)), [])   # inode, size, mtime and nlink restored
        self.assertTrue((donor / 'pkg/.gitkeep').is_file())
        self.assert_sibling_intact()


FAKE_DOCKER = '''#!/bin/sh
# Fake docker: image inspect succeeds; network creation fails, which sends run_build into its cleanup path.
case "$1 $2" in
  "network create") echo "fake: refused" >&2; exit 1;;
  "image inspect") exit 0;;
  "network inspect") exit 1;;
esac
[ "$1" = "inspect" ] && exit 1
exit 0
'''


class IsolatedBuildStagingCleanup(Fixture):
    def drive_run_build(self):
        bindir = self.base / 'fakebin'; bindir.mkdir(exist_ok=True)
        (bindir / 'docker').write_text(FAKE_DOCKER); (bindir / 'docker').chmod(0o755)
        framework = self.owned / 'framework'; (framework / 'src').mkdir(parents=True)
        (framework / 'src/.gitkeep').write_text(''); (framework / 'package.json').write_text('{}')
        stages = []; real_mkdtemp = tempfile.mkdtemp
        def tracking_mkdtemp(*a, **k):
            path = real_mkdtemp(*a, **k); stages.append(pathlib.Path(path)); return path
        with mock.patch.dict(os.environ, {'PATH': str(bindir) + os.pathsep + os.environ.get('PATH', '')}), \
             mock.patch.object(tempfile, 'mkdtemp', tracking_mkdtemp), \
             mock.patch.object(tempfile, 'gettempdir', lambda: str(self.base)):
            with self.assertRaises(RuntimeError) as caught:
                ib.run_build(self.host, framework, self.host, ['node', '--version'], output=self.base / 'build.log')
        self.assertIn('Isolation-control command failed', str(caught.exception))
        return stages

    def test_failed_build_removes_only_its_own_stage_and_leaves_empty_files_and_siblings(self):
        owned_before = fingerprint(self.owned)
        stages = self.drive_run_build()
        after = fingerprint(self.owned)
        self.assertTrue(stages, 'run_build created a stage (otherwise the cleanup path was not exercised)')
        for stage in stages: self.assertFalse(stage.exists(), 'own stage removed: %s' % stage)
        created = {k for k in after if k not in owned_before}
        self.assertTrue(created and all(k == 'framework' or k.startswith('framework/') for k in created), created)  # fixture-made framework only
        for rel in ('project/.gitkeep', 'project/.nojekyll', 'project/docs/static/.nojekyll', DIST + 'empty.css'):
            self.assertIn(rel, after, 'empty file deleted: ' + rel)
            self.assertEqual(after[rel], owned_before[rel], rel)
        self.assertEqual(violations(owned_before, after, created), [])
        self.assert_sibling_intact()


class RunPyScratchTeardown(Fixture):
    """run.py is a script (argparse at import), so its real teardown statements are extracted by AST and executed."""
    @staticmethod
    def calls(text):
        return [n for n in ast.walk(ast.parse(RUN_PY.read_text())) if isinstance(n, ast.Call) and ast.unparse(n) == text]

    def test_inventory_of_file_deleters_in_run_py_is_exactly_the_reviewed_set(self):
        found = sorted(ast.unparse(n) for n in ast.walk(ast.parse(RUN_PY.read_text()))
                       if isinstance(n, ast.Call) and isinstance(n.func, ast.Attribute) and n.func.attr in {'rmtree', 'unlink', 'remove', 'rmdir', 'removedirs'})
        self.assertEqual(found, ['framework_link.unlink()', 'shutil.rmtree(framework_link)', 'shutil.rmtree(scratch)'])

    def test_real_scratch_teardown_does_not_follow_links_into_a_sibling(self):
        node = self.calls('shutil.rmtree(scratch)'); self.assertEqual(len(node), 1)
        scratch = self.base / 'taipb-phase2-scratch'; (scratch / 'web/wp-content').mkdir(parents=True)
        (scratch / 'web/.gitkeep').write_text('')
        os.symlink(self.sibling / 'project', scratch / 'web/link-to-sibling-dir', target_is_directory=True)
        os.symlink(self.sibling / 'project/.gitkeep', scratch / 'web/link-to-sibling-empty-file')
        os.symlink('/framework', scratch / 'web/wp-content/framework')            # dangling on the host, like the container path
        owned_before = fingerprint(self.owned)
        exec(compile(ast.Expression(node[0]), str(RUN_PY), 'eval'), {'shutil': shutil, 'scratch': scratch})
        self.assertFalse(scratch.exists())
        self.assertEqual(violations(owned_before, fingerprint(self.owned)), [])
        self.assert_sibling_intact()

    def test_framework_link_cleanup_unlinks_the_link_not_its_target(self):
        node = self.calls('framework_link.unlink()'); self.assertEqual(len(node), 1)
        link = self.base / 'vendor-timberland'; os.symlink(self.sibling / 'project', link, target_is_directory=True)
        exec(compile(ast.Expression(node[0]), str(RUN_PY), 'eval'), {'framework_link': link})
        self.assertFalse(os.path.lexists(link)); self.assert_sibling_intact()


class NegativeControls(Fixture):
    """A deliberately broad cleaner MUST make the same assertions fail, for the intended reason."""
    def test_broad_cleaner_is_detected(self):
        owned_before = fingerprint(self.owned)
        broad_cleaner(self.base, self.base)           # ancestor traversal, contained to the fixture
        found = violations(self.sibling_before, fingerprint(self.sibling))
        self.assertIn('deleted: project/.gitkeep', found)
        self.assertTrue(any(v.endswith('.php') for v in found), found)
        with self.assertRaises(AssertionError): self.assert_sibling_intact()
        self.assertIn('deleted: project/.nojekyll', violations(owned_before, fingerprint(self.owned)))

    def test_cleaner_refuses_to_leave_the_fixture(self):
        with self.assertRaises(RuntimeError): broad_cleaner(self.base, self.base.parent)

    def test_a_broad_rmtree_inside_run_build_fails_the_staging_control(self):
        base = self.base
        def broad_rmtree(path, *a, **k):
            broad_cleaner(base, base)                  # contained "cleans the parent of everything I own"
            return REAL_RMTREE(path, *a, **k)
        case = IsolatedBuildStagingCleanup('test_failed_build_removes_only_its_own_stage_and_leaves_empty_files_and_siblings')
        case.tmp, case.base, case.owned, case.sibling, case.host = self.tmp, self.base, self.owned, self.sibling, self.host
        case.sibling_before, case.selected = self.sibling_before, self.selected
        case.addCleanup = self.addCleanup
        with mock.patch.object(ib.shutil, 'rmtree', broad_rmtree):
            with self.assertRaises(AssertionError) as caught:
                case.test_failed_build_removes_only_its_own_stage_and_leaves_empty_files_and_siblings()
        self.assertIn('empty file deleted: project/', str(caught.exception))


if __name__ == '__main__':
    unittest.main()
