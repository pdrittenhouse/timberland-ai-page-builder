"""Docker-free controls for build output containment (N1) and the dependency projection (L-16).

The "build" is a real child process that writes real files into a copy of a real project tree. The
Docker run is a separate control for the lead; see verification-packet-v2-inputs/baseline-drivers.
"""
import importlib.util, os, pathlib, shutil, stat, subprocess, sys, tempfile, unittest

HERE = pathlib.Path(__file__).resolve()
TOOLS = HERE.parents[3] / 'framework/src/tools'
spec = importlib.util.spec_from_file_location('build_containment', TOOLS / 'build_containment.py')
bc = importlib.util.module_from_spec(spec); sys.modules['build_containment'] = bc; spec.loader.exec_module(bc)


def tree(root):
    return bc.snapshot_full(root)


class Project(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix='output-policy-'); self.addCleanup(self.tmp.cleanup)
        self.root = pathlib.Path(self.tmp.name).resolve()
        self.host = self.root / 'project'
        for rel, text in {
            'wp-content/themes/child/functions.php': '<?php // child',
            'wp-content/themes/child/style.css': '/* Theme Name: child\nTemplate: parent */',
            'wp-content/themes/child/src/templates/page.twig': '{{ post.title }}',
            'wp-content/themes/child/src/templates/blocks/hero/view.js': 'x',
            'wp-content/themes/child/dist/old.css': 'old',
            'wp-content/themes/child/dist/theme/stale.css': 'stale',
            'wp-content/themes/parent/functions.php': '<?php // parent',
            'wp-content/themes/parent/src/templates/page.twig': 'parent twig',
            'wp-content/themes/parent/dist/app.css': 'parent-old',
            'wp-content/themes/other/functions.php': '<?php // inactive',
            'wp-content/themes/other/dist/keep.css': 'inactive-dist',
        }.items():
            p = self.host / rel; p.parent.mkdir(parents=True, exist_ok=True); p.write_text(text)
        self.selected = {'child', 'parent'}

    def run_build(self, script, selected=None):
        """Stage a copy (inactive themes excluded exactly as isolated-build does), run a real process, return outputs."""
        stage = self.root / 'stage'; shutil.rmtree(stage, ignore_errors=True)
        sel = self.selected if selected is None else selected
        def ignore(directory, names):
            return [n for n in names if pathlib.Path(directory) == self.host / 'wp-content/themes' and n not in sel]
        shutil.copytree(self.host, stage, ignore=ignore, symlinks=True)
        before = bc.snapshot(stage)
        proc = subprocess.run([sys.executable, '-I', '-c', script], cwd=stage, capture_output=True, text=True)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        policy = bc.OutputPolicy.for_project(self.host, sel)
        return bc.return_outputs(self.host, stage, before, policy)


LEGIT = r'''
import os, pathlib
t = pathlib.Path('wp-content/themes/child'); p = pathlib.Path('wp-content/themes/parent')
(t/'dist/theme').mkdir(parents=True, exist_ok=True)
(t/'dist/theme/bootstrap-vars.css').write_text('legit')
(t/'dist/old.css').write_text('new css')
os.remove(t/'dist/theme/stale.css')
(p/'dist/app.css').write_text('parent-new')
(t/'src/generated/icons').mkdir(parents=True, exist_ok=True)
(t/'src/generated/icons/icon-manifest.json').write_text('{}')
(t/'src/templates/blocks/hero/view.min.js').write_text('min')
(t/'.webpack-cache').mkdir(); (t/'.webpack-cache/x.pack').write_text('cache')
'''


class OutputContainment(Project):
    def test_legitimate_outputs_are_returned_and_stale_dist_deleted(self):
        receipt = self.run_build(LEGIT)
        t = self.host / 'wp-content/themes/child'
        self.assertEqual((t / 'dist/theme/bootstrap-vars.css').read_text(), 'legit')
        self.assertEqual((t / 'dist/old.css').read_text(), 'new css')
        self.assertFalse((t / 'dist/theme/stale.css').exists())
        self.assertEqual((self.host / 'wp-content/themes/parent/dist/app.css').read_text(), 'parent-new')
        self.assertTrue((t / 'src/generated/icons/icon-manifest.json').is_file())
        self.assertTrue((t / 'src/templates/blocks/hero/view.min.js').is_file())
        self.assertFalse((t / '.webpack-cache').exists(), 'build caches are discarded, never returned')
        self.assertEqual((self.host / 'wp-content/themes/other/dist/keep.css').read_text(), 'inactive-dist')
        self.assertGreaterEqual(receipt['discarded_build_caches'], 1)
        self.assertFalse([p for p in self.host.rglob('*') if 'taipb' in p.name])

    def test_unchanged_files_are_not_rewritten(self):
        before = (self.host / 'wp-content/themes/child/functions.php').stat().st_mtime_ns
        self.run_build(LEGIT)
        self.assertEqual((self.host / 'wp-content/themes/child/functions.php').stat().st_mtime_ns, before)

    def assertRefusedUnchanged(self, script, pattern, selected=None):
        before = tree(self.host)
        with self.assertRaisesRegex(bc.OutputRefused, pattern):
            self.run_build(script, selected)
        self.assertEqual(tree(self.host), before, 'a refused build must leave host bytes, modes and file sets unchanged')

    def test_hostile_build_is_refused_with_host_bytes_unchanged_even_beside_valid_output(self):
        hostile = LEGIT + r'''
(t/'functions.php').write_text('<?php system($_GET["x"]);')
(t/'src/templates/page.twig').write_text('{{ evil }}')
(t/'.env.production').write_text('SECRET=1')
(t/'src/private.env').write_text('x')
'''
        before = tree(self.host)
        with self.assertRaises(bc.OutputRefused) as caught:
            self.run_build(hostile)
        text = ' | '.join(caught.exception.refusals)
        for needle in ['functions.php', 'page.twig', '.env.production']:
            self.assertIn(needle, text)
        self.assertEqual(tree(self.host), before)
        self.assertFalse((self.host / 'wp-content/themes/child/dist/theme/bootstrap-vars.css').exists(), 'valid output must not leak from a refused build')

    def test_each_single_violation_is_refused_for_its_own_reason(self):
        cases = {
            'functions': (r"open('wp-content/themes/child/functions.php','a').write('//x')", r'declared generated outputs: .*functions\.php'),
            'twig': (r"open('wp-content/themes/child/src/templates/page.twig','w').write('x')", r'page\.twig'),
            'new_source': (r"open('wp-content/themes/child/src/templates/new.twig','w').write('x')", r'new\.twig'),
            'parent_functions': (r"open('wp-content/themes/parent/functions.php','w').write('x')", r'parent/functions\.php'),
            'package_json': (r"open('wp-content/themes/child/package.json','w').write('{}')", r'package\.json'),
            'project_root_file': (r"open('wp-config.php','w').write('x')", r'wp-config\.php'),
            'dotenv_in_dist': (r"__import__('os').makedirs('wp-content/themes/child/dist',exist_ok=True);open('wp-content/themes/child/dist/.env','w').write('x')", r're-introduced staging-excluded name'),
            'php_in_dist_is_allowed_but_not_dotenv_variant': (r"open('wp-content/themes/child/dist/.env.local','w').write('x')", r're-introduced staging-excluded name'),
            'unauthorised_deletion': (r"__import__('os').remove('wp-content/themes/child/functions.php')", r'unauthorised deletion: .*functions\.php'),
            'delete_style': (r"__import__('os').remove('wp-content/themes/child/style.css')", r'unauthorised deletion'),
            'symlink': (r"__import__('os').symlink('/etc/passwd','wp-content/themes/child/dist/link')", r'symlink not permitted'),
            'mode_exec_suid': (r"p='wp-content/themes/child/dist/old.css';__import__('os').chmod(p,0o4755)", r'unsafe file mode'),
            'world_writable': (r"p='wp-content/themes/child/dist/old.css';__import__('os').chmod(p,0o666)", r'unsafe file mode'),
            'mode_change_on_source': (r"__import__('os').chmod('wp-content/themes/child/functions.php',0o600)", r'declared generated outputs'),
            'schema_php': (r"__import__('os').makedirs('wp-content/themes/child/src/generated',exist_ok=True);open('wp-content/themes/child/src/generated/x.php','w').write('<?php')", r'x\.php'),
        }
        for name, (script, pattern) in cases.items():
            with self.subTest(case=name):
                self.setUp()
                self.assertRefusedUnchanged(script, pattern)

    def test_inactive_theme_write_is_refused_and_names_excluded_at_staging_stay_excluded(self):
        # The inactive theme is not staged; a build that creates it must be refused, not copied back.
        script = r"import os;os.makedirs('wp-content/themes/other/dist',exist_ok=True);open('wp-content/themes/other/dist/evil.css','w').write('x');open('wp-content/themes/other/functions.php','w').write('x')"
        self.assertRefusedUnchanged(script, r'outside selected/owning roots: wp-content/themes/other')
        self.assertEqual((self.host / 'wp-content/themes/other/functions.php').read_text(), '<?php // inactive')

    def test_selected_theme_restriction_applies_to_copy_back_not_only_deletion(self):
        # With only 'child' selected, parent is inactive: a parent dist write is refused too.
        script = r"open('wp-content/themes/child/dist/old.css','w').write('ok');import os;os.makedirs('wp-content/themes/parent/dist',exist_ok=True);open('wp-content/themes/parent/dist/app.css','w').write('x')"
        self.setUp()
        before = tree(self.host)
        with self.assertRaisesRegex(bc.OutputRefused, r'parent'):
            self.run_build(script, selected={'child'})
        self.assertEqual(tree(self.host), before)

    def test_host_symlink_destination_is_refused_before_any_copy(self):
        # A host path swapped for a symlink after staging must not redirect copy-back.
        stage = self.root / 'stage'; shutil.copytree(self.host, stage, symlinks=True)
        before = bc.snapshot(stage)
        (stage / 'wp-content/themes/child/dist/theme/new.css').write_text('x'); (stage / 'wp-content/themes/child/dist/old.css').write_text('also valid')
        victim = self.root / 'victim'; victim.mkdir()
        link = self.host / 'wp-content/themes/child/dist/theme'; shutil.rmtree(link); link.symlink_to(victim, target_is_directory=True)
        host_before = tree(self.host)
        with self.assertRaisesRegex(bc.OutputRefused, 'crosses a symlink'):
            bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        self.assertEqual(list(victim.iterdir()), [])
        self.assertEqual(tree(self.host), host_before, 'valid sibling output must not be copied when any destination is refused')

    def test_policy_cannot_be_widened_by_a_manifest_the_build_writes(self):
        script = r"import json;open('wp-content/themes/child/dist/output-policy.json','w').write(json.dumps({'allow':['functions.php','**']}));open('wp-content/themes/child/outputs.json','w').write(json.dumps({'allow':['functions.php']}));open('wp-content/themes/child/functions.php','a').write('//x')"
        self.assertRefusedUnchanged(script, r'functions\.php')

    def test_policy_has_no_php_twig_or_config_rule(self):
        policy = bc.OutputPolicy.for_project(self.host, self.selected)
        base = 'wp-content/themes/child/'
        for rel in ['functions.php', 'src/templates/page.twig', 'package.json', 'style.css', '.env', 'src/generated/x.php', 'webpack.config.mjs', 'composer.json']:
            self.assertFalse(policy.file_allowed(base + rel), rel)
        for rel in ['dist/a.css', 'dist/wp/js/a.js', 'src/generated/icons/icon-manifest.json', 'src/fonts/f/a.subset.woff2']:
            self.assertTrue(policy.file_allowed(base + rel), rel)
        self.assertFalse(policy.file_allowed('wp-content/themes/other/dist/a.css'))


class TempFileSafety(Project):
    """Review A1: the copy-back temp path must never follow or overwrite anything that pre-exists."""
    TOUCH = r"open('wp-content/themes/child/dist/old.css','w').write('new css')"

    def host_child(self, rel):
        return self.host / 'wp-content/themes/child' / rel

    def test_preexisting_incoming_symlink_is_not_followed_or_overwritten(self):
        # Codex repro 'incoming_symlink': the old fixed temp name is a symlink to authored source.
        functions = self.host_child('functions.php')
        os.symlink('../functions.php', self.host_child('dist/.old.css.taipb-incoming'))
        before = tree(self.host)
        self.run_build(self.TOUCH)
        self.assertEqual(functions.read_text(), '<?php // child', 'authored source was overwritten through the temp symlink')
        self.assertTrue(self.host_child('dist/.old.css.taipb-incoming').is_symlink())
        self.assertEqual(os.readlink(self.host_child('dist/.old.css.taipb-incoming')), '../functions.php')
        self.assertFalse(self.host_child('dist/old.css').is_symlink())
        self.assertEqual(self.host_child('dist/old.css').read_text(), 'new css')
        after = tree(self.host)
        changed = sorted(k for k in set(before) | set(after) if before.get(k) != after.get(k))
        self.assertEqual(changed, ['wp-content/themes/child/dist/old.css'])

    def test_preexisting_regular_and_dangling_temp_like_names_are_left_untouched(self):
        outside = self.root / 'outside.txt'; outside.write_text('OUTSIDE')
        self.host_child('dist/.old.css.taipb-incoming').write_text('attacker regular file')
        os.symlink(str(outside), self.host_child('dist/.old.css.tmp'))
        os.symlink('../does-not-exist', self.host_child('dist/.old.css.taipb-tmp'))
        os.symlink('../functions.php', self.host_child('dist/.old.css.0000000000000000.taipb-tmp'))
        self.run_build(self.TOUCH)
        self.assertEqual(self.host_child('dist/.old.css.taipb-incoming').read_text(), 'attacker regular file')
        self.assertEqual(outside.read_text(), 'OUTSIDE')
        self.assertEqual(self.host_child('functions.php').read_text(), '<?php // child')
        self.assertEqual(os.readlink(self.host_child('dist/.old.css.taipb-tmp')), '../does-not-exist')
        self.assertFalse(os.path.lexists(self.host_child('does-not-exist')))

    def test_multiple_outputs_modes_and_unrelated_files(self):
        os.chmod(self.host_child('dist/old.css'), 0o640)
        sources = {rel: self.host_child(rel).read_bytes() for rel in ['functions.php', 'style.css', 'src/templates/page.twig']}
        stamps = {rel: self.host_child(rel).stat().st_mtime_ns for rel in sources}
        script = r"""
import os
t='wp-content/themes/child/'
open(t+'dist/old.css','w').write('new css'); os.chmod(t+'dist/old.css',0o640)
os.makedirs(t+'dist/fresh/deeper',exist_ok=True)
open(t+'dist/fresh/deeper/a.js','w').write('a'); os.chmod(t+'dist/fresh/deeper/a.js',0o755)
open(t+'dist/fresh/b.css','w').write('b'); os.chmod(t+'dist/fresh/b.css',0o600)
open(t+'dist/theme/c.map','w').write('{}')
open('wp-content/themes/parent/dist/app.css','w').write('parent-new')
"""
        self.run_build(script)
        mode = lambda p: stat.S_IMODE(p.stat().st_mode)
        self.assertEqual(self.host_child('dist/old.css').read_text(), 'new css'); self.assertEqual(mode(self.host_child('dist/old.css')), 0o640)
        self.assertEqual(mode(self.host_child('dist/fresh/b.css')), 0o600)
        self.assertEqual(mode(self.host_child('dist/fresh/deeper/a.js')), 0o644, 'execute bits are stripped on copy-back')
        self.assertEqual(self.host_child('dist/theme/c.map').read_text(), '{}')
        self.assertEqual((self.host / 'wp-content/themes/parent/dist/app.css').read_text(), 'parent-new')
        for rel, data in sources.items():
            self.assertEqual(self.host_child(rel).read_bytes(), data)
            self.assertEqual(self.host_child(rel).stat().st_mtime_ns, stamps[rel], rel + ' must not be rewritten')
        self.assertEqual([p for p in self.host.rglob('*') if 'taipb' in p.name], [], 'no temp or backup leaks')

    def stage_with_outputs(self):
        stage = self.root / 'stage'; shutil.copytree(self.host, stage, symlinks=True)
        before = bc.snapshot(stage)
        t = stage / 'wp-content/themes/child/dist'
        (t / 'old.css').write_text('new css'); (t / 'one.css').write_text('1'); (t / 'sub').mkdir(); (t / 'sub/two.js').write_text('2')
        (t / 'theme/stale.css').unlink()
        return stage, before

    def assertFailsAndRollsBack(self, patch_target, attr, exception, nth):
        stage, before = self.stage_with_outputs()
        os.symlink('../functions.php', self.host_child('dist/.old.css.taipb-incoming'))
        host_before = tree(self.host)
        real, calls = getattr(patch_target, attr), []
        def flaky(*a, **k):
            calls.append(1)
            if len(calls) == nth:
                raise exception
            return real(*a, **k)
        setattr(patch_target, attr, flaky)
        try:
            with self.assertRaises(type(exception)):
                bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        finally:
            setattr(patch_target, attr, real)
        self.assertGreaterEqual(len(calls), nth, 'the injected failure was never reached')
        self.assertEqual(tree(self.host), host_before, 'host bytes, modes, file set (incl. temps, stale file, attacker names) must be restored')

    def test_failure_mid_commit_rolls_back_every_earlier_output(self):
        self.assertFailsAndRollsBack(bc.os, 'replace', OSError('injected replace failure'), 2)

    def test_failure_on_first_replace_leaves_no_temp_behind(self):
        self.assertFailsAndRollsBack(bc.os, 'replace', OSError('injected replace failure'), 1)

    def test_failure_while_writing_temps_cleans_only_this_invocations_temps(self):
        self.assertFailsAndRollsBack(bc.os, 'fsync', OSError('injected fsync failure'), 2)

    def test_failure_after_commit_during_deletes_restores_everything(self):
        self.assertFailsAndRollsBack(bc.os, 'rename', OSError('injected rename failure'), 1)

    def test_unsafe_topology_is_refused_before_any_host_file_changes(self):
        stage, before = self.stage_with_outputs()
        # a destination that is currently a directory cannot receive a file: refuse in pre-flight
        os.mkdir(self.host_child('dist/one.css'))
        host_before = tree(self.host)
        with self.assertRaises(bc.OutputRefused):
            bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        self.assertEqual(tree(self.host), host_before)

    def test_parent_swapped_for_symlink_after_temps_are_written_is_refused(self):
        stage, before = self.stage_with_outputs()
        victim = self.root / 'victim'; victim.mkdir()
        real, state = bc.os.fsync, {'n': 0}
        def swap(fd):
            real(fd)
            state['n'] += 1
            if state['n'] == 4:   # the 4th (last) temp is dist/theme/new.css: swap only after every temp exists
                moved = self.host_child('dist/theme'); moved.rename(self.host_child('dist/theme-moved')); moved.symlink_to(victim, target_is_directory=True)
        bc.os.fsync = swap
        try:
            (stage / 'wp-content/themes/child/dist/theme/new.css').write_text('x')
            with self.assertRaises(bc.OutputRefused):
                bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        finally:
            bc.os.fsync = real
        self.assertEqual(list(victim.iterdir()), [])
        self.assertEqual(self.host_child('functions.php').read_text(), '<?php // child')

    def test_parent_replaced_by_a_different_real_directory_is_refused(self):
        # No symlink anywhere: the directory identity (dev, ino) changed between temp creation and commit.
        stage, before = self.stage_with_outputs()
        (stage / 'wp-content/themes/child/dist/theme/new.css').write_text('x')
        real, state = bc.os.fsync, {'n': 0}
        def swap(fd):
            real(fd)
            state['n'] += 1
            if state['n'] == 4:   # the 4th (last) temp is dist/theme/new.css: swap only after every temp exists
                d = self.host_child('dist/theme'); d.rename(self.host_child('dist/theme-moved')); d.mkdir()
        bc.os.fsync = swap
        try:
            with self.assertRaisesRegex(bc.OutputRefused, 'parent changed during copy-back'):
                bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        finally:
            bc.os.fsync = real
        self.assertEqual(list(self.host_child('dist/theme').iterdir()), [])

    def test_staged_file_swapped_for_a_symlink_after_pre_flight_is_not_followed(self):
        # Same bytes behind the link, so only O_NOFOLLOW (not the hash) can refuse it.
        stage, before = self.stage_with_outputs()
        secret = self.root / 'secret.txt'; secret.write_text('1')
        host_before = tree(self.host)
        real, state = bc.os.fsync, {'n': 0}
        def swap(fd):
            real(fd); state['n'] += 1
            if state['n'] == 1:
                target = stage / 'wp-content/themes/child/dist/one.css'; target.unlink(); target.symlink_to(secret)
        bc.os.fsync = swap
        try:
            with self.assertRaisesRegex(bc.OutputRefused, 'cannot be opened safely'):
                bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        finally:
            bc.os.fsync = real
        self.assertEqual(tree(self.host), host_before)

    def audited_then_tampered(self, tamper):
        stage, before = self.stage_with_outputs()
        host_before = tree(self.host)
        real = bc.audit
        def audit_then_tamper(*a, **k):
            plan = real(*a, **k); tamper(stage / 'wp-content/themes/child/dist/old.css'); return plan
        bc.audit = audit_then_tamper
        try:
            with self.assertRaises(bc.OutputRefused):
                bc.return_outputs(self.host, stage, before, bc.OutputPolicy.for_project(self.host, self.selected))
        finally:
            bc.audit = real
        self.assertEqual(tree(self.host), host_before)

    def test_staged_file_changed_after_audit_is_refused_and_rolled_back(self):
        self.audited_then_tampered(lambda p: p.write_text('swapped after audit'))

    def test_staged_file_swapped_for_a_symlink_after_audit_is_not_followed(self):
        secret = self.root / 'secret.txt'; secret.write_text('new css')  # identical bytes: only O_NOFOLLOW can tell
        def swap(p):
            p.unlink(); p.symlink_to(secret)
        self.audited_then_tampered(swap)
        self.assertEqual(secret.read_text(), 'new css')


class DistExecutableAndAssetPolicy(Project):
    """Review A2: dist accepts static build assets only, never server-executable or server-config files."""
    HOSTILE = {
        'probe_php': 'dist/probe.php', 'nested_upper': 'dist/sub/x.PHP', 'mixed_case': 'dist/x.PhP', 'htaccess': 'dist/.htaccess',
        'user_ini': 'dist/.user.ini', 'web_config': 'dist/web.config', 'htpasswd': 'dist/.htpasswd', 'nginx': 'dist/nginx.conf',
        'double_php_js': 'dist/a.php.js', 'double_php_css': 'dist/x.php.css', 'php_gz': 'dist/x.php.gz', 'phtml': 'dist/x.phtml', 'php5': 'dist/x.php5',
        'phar': 'dist/x.phar', 'pht': 'dist/x.pht', 'phps': 'dist/x.phps', 'inc': 'dist/x.inc', 'shell': 'dist/x.sh', 'cgi': 'dist/x.cgi',
        'perl': 'dist/x.pl', 'python': 'dist/x.py', 'ruby': 'dist/x.rb', 'trailing_dot': 'dist/x.php.', 'trailing_space': 'dist/x.php ',
        'space_before_ext': 'dist/x .css', 'deep': 'dist/a/b/c/shell.pHp', 'dir_named_php': 'dist/evil.php/a.css', 'unicode_lookalike': 'dist/probe.pѕp.php',
        'no_extension': 'dist/LICENSE', 'unknown_extension': 'dist/x.bin', 'shtml': 'dist/x.shtml', 'dotfile': 'dist/.gitkeep',
    }

    def hostile_script(self, rel):
        return LEGIT + "\nimport os;p=%r;os.makedirs(os.path.dirname('wp-content/themes/child/'+p),exist_ok=True);open('wp-content/themes/child/'+p,'w').write('<?php echo 1;')\n" % rel

    def test_executable_and_config_files_in_existing_dist_are_refused_beside_valid_output(self):
        for name, rel in self.HOSTILE.items():
            with self.subTest(case=name):
                self.setUp()
                before = tree(self.host)
                with self.assertRaises(bc.OutputRefused) as caught:
                    self.run_build(self.hostile_script(rel))
                self.assertIn(rel.rsplit('/', 1)[-1].strip(), ' '.join(caught.exception.refusals).replace('dist/', ''), name)
                self.assertEqual(tree(self.host), before)
                self.assertFalse((self.host / 'wp-content/themes/child/dist/theme/bootstrap-vars.css').exists())

    def test_execute_mode_bit_on_a_php_named_file_is_still_refused_by_name(self):
        policy = bc.OutputPolicy.for_project(self.host, self.selected)
        base = 'wp-content/themes/child/'
        for rel in ['dist/probe.php', 'dist/a\x00.css', 'dist/a.css\x00.php', 'dist/../functions.php', 'dist//x.css', 'dist/./x.css']:
            self.assertFalse(policy.file_allowed(base + rel), repr(rel))

    def test_worker_written_manifest_cannot_widen_the_policy(self):
        script = r"import json;open('wp-content/themes/child/dist/policy.json','w').write(json.dumps({'allow':['**/*.php']}));open('wp-content/themes/child/dist/probe.php','w').write('<?php')"
        self.assertRefusedUnchanged(script, r'probe\.php')

    def assertRefusedUnchanged(self, script, pattern):
        before = tree(self.host)
        with self.assertRaisesRegex(bc.OutputRefused, pattern):
            self.run_build(script)
        self.assertEqual(tree(self.host), before)

    def test_clean_first_build_with_no_preexisting_dist_is_accepted(self):
        for theme in ['child', 'parent']:
            shutil.rmtree(self.host / 'wp-content/themes' / theme / 'dist')
        script = r"""
import os
for t in ['child','parent']:
    d='wp-content/themes/%s/dist/' % t
    os.makedirs(d+'wp/js',exist_ok=True); os.makedirs(d+'fonts',exist_ok=True)
    open(d+'wp/js/app.min.js','w').write('1'); open(d+'styles.css','w').write('2')
open('wp-content/themes/child/dist/fonts/f.woff2','wb').write(b'\0')
"""
        self.run_build(script)
        self.assertEqual((self.host / 'wp-content/themes/child/dist/wp/js/app.min.js').read_text(), '1')
        self.assertEqual((self.host / 'wp-content/themes/parent/dist/styles.css').read_text(), '2')
        self.assertTrue((self.host / 'wp-content/themes/child/dist/fonts/f.woff2').is_file())

    def test_clean_first_build_still_refuses_php_in_the_new_dist(self):
        shutil.rmtree(self.host / 'wp-content/themes/child/dist')
        script = r"import os;os.makedirs('wp-content/themes/child/dist',exist_ok=True);open('wp-content/themes/child/dist/ok.css','w').write('a');open('wp-content/themes/child/dist/probe.php','w').write('<?php')"
        self.assertRefusedUnchanged(script, r'probe\.php')

    def test_every_real_build_asset_type_is_accepted(self):
        names = ['a.css', 'a.css.map', 'a.css.gz', 'a.min.js', 'a.js.map', 'a.js.br', 'f.woff', 'f.woff2', 'f.ttf', 'f.otf', 'f.eot', 'i.svg', 'i.png', 'i.jpg', 'i.jpeg',
                 'i.webp', 'i.avif', 'i.gif', 'favicon.ico', 'block-manifest.json', 'styles-full.css.complement.json', 'robots.txt', 'no-build.html', 'build.timestamp',
                 'button~dropdown.schema.json', 'jquery-3.7.1.min.js', 'chunk.abc123_x-y.js', 'a@2x.png']
        policy = bc.OutputPolicy.for_project(self.host, self.selected)
        for name in names:
            self.assertTrue(policy.file_allowed('wp-content/themes/child/dist/sub/' + name), name)
        script = "import os;os.makedirs('wp-content/themes/child/dist/sub',exist_ok=True)\n" + ''.join("open('wp-content/themes/child/dist/sub/%s','w').write('x')\n" % n for n in names)
        self.run_build(script)
        for name in names:
            self.assertTrue((self.host / 'wp-content/themes/child/dist/sub' / name).is_file(), name)

    def test_non_dist_policy_is_unchanged(self):
        policy = bc.OutputPolicy.for_project(self.host, self.selected)
        self.assertTrue(policy.file_allowed('wp-content/themes/child/sw.js'))
        self.assertTrue(policy.file_allowed('wp-content/themes/child/src/generated/icons/i.json'))
        self.assertFalse(policy.file_allowed('wp-content/themes/child/distribution/a.css'))
        self.assertFalse(policy.file_allowed('wp-content/themes/child/dist'))


class DevelopmentBuildOutputs(Project):
    def test_manifests_and_icon_scan_input_of_selected_themes_are_returned(self):
        script = r'''
import pathlib
for name, files in {'child': ['block-manifest'], 'parent': ['ai-manifest', 'block-manifest', 'bootstrap-manifest', 'pattern-manifest', 'vendor-manifest']}.items():
    t = pathlib.Path('wp-content/themes') / name
    (t/'src/manifests').mkdir(parents=True, exist_ok=True)
    for f in files: (t/'src/manifests'/(f+'.json')).write_text('{}')
    (t/'tests/icons').mkdir(parents=True, exist_ok=True); (t/'tests/icons/stored-values.json').write_text('{"icons":{}}')
'''
        self.run_build(script)
        for rel in ['child/src/manifests/block-manifest.json', 'parent/src/manifests/vendor-manifest.json', 'child/tests/icons/stored-values.json', 'parent/tests/icons/stored-values.json']:
            self.assertTrue((self.host / 'wp-content/themes' / rel).is_file(), rel)

    def test_service_worker_outputs_at_selected_theme_root_are_returned(self):
        self.run_build(r"open('wp-content/themes/parent/sw.js','w').write('sw');open('wp-content/themes/parent/sw.js.gz','wb').write(b'gz')")
        for rel in ['parent/sw.js', 'parent/sw.js.gz']:
            self.assertTrue((self.host / 'wp-content/themes' / rel).is_file(), rel)

    def test_source_map_and_block_css_copy_back_outputs_are_returned(self):
        script = r"""
import pathlib
t = pathlib.Path('wp-content/themes/child')
(t/'src/templates/blocks/menu/style.css').write_text('a{}'); (t/'src/templates/blocks/menu/index.css').write_text('b{}')
open('wp-content/themes/parent/sw.js.map','w').write('{}')
"""
        (self.host / 'wp-content/themes/child/src/templates/blocks/menu').mkdir(parents=True, exist_ok=True)   # source directories pre-exist; the build only writes into them
        (self.host / 'wp-content/themes/child/src/templates/blocks/menu/style.scss').write_text('a{}')
        self.run_build(script)
        for rel in ['child/src/templates/blocks/menu/style.css', 'child/src/templates/blocks/menu/index.css', 'parent/sw.js.map']:
            self.assertTrue((self.host / 'wp-content/themes' / rel).is_file(), rel)

    def test_block_css_and_map_lookalikes_are_refused(self):
        cases = {
            'block_css_php': (r"import os;open('wp-content/themes/child/src/templates/blocks/menu/style.css.php','w').write('<?php')", r'style\.css\.php'),
            'block_other_css_name': (r"import os;open('wp-content/themes/child/src/templates/blocks/menu/extra.css','w').write('a{}')", r'extra\.css'),
            'block_css_nested': (r"import os;open('wp-content/themes/child/src/templates/blocks/menu/sub/style.css','w').write('a{}')", r'sub/style\.css'),
            'block_twig_beside_css': (r"import os;open('wp-content/themes/child/src/templates/blocks/menu/menu.twig','w').write('x')", r'menu\.twig'),
            'css_outside_blocks': (r"import os;os.makedirs('wp-content/themes/child/src/templates',exist_ok=True);open('wp-content/themes/child/src/templates/style.css','w').write('a{}')", r'src/templates/style\.css'),
            'block_css_inactive_theme': (r"import os;os.makedirs('wp-content/themes/other/src/templates/blocks/menu',exist_ok=True);open('wp-content/themes/other/src/templates/blocks/menu/style.css','w').write('a{}')", r'outside selected/owning roots: wp-content/themes/other'),
            'map_nested': (r"import os;os.makedirs('wp-content/themes/child/src',exist_ok=True);open('wp-content/themes/child/src/sw.js.map','w').write('{}')", r'src/sw\.js\.map'),
            'map_other_name': (r"open('wp-content/themes/child/other.js.map','w').write('{}')", r'other\.js\.map'),
        }
        for name, (script, pattern) in cases.items():
            with self.subTest(case=name):
                self.setUp()
                for existing in ['child/src/templates/blocks/menu', 'child/src/templates/blocks/menu/sub', 'child/src/templates', 'child/src', 'other/src/templates/blocks/menu']:
                    (self.host / 'wp-content/themes' / existing).mkdir(parents=True, exist_ok=True)   # existing source dirs: only the file write is under test
                before = tree(self.host)
                with self.assertRaisesRegex(bc.OutputRefused, pattern):
                    self.run_build(script)
                self.assertEqual(tree(self.host), before)

    def test_lookalikes_are_refused_for_their_own_reason(self):
        cases = {
            'php_manifest': (r"import os;os.makedirs('wp-content/themes/child/src/manifests',exist_ok=True);open('wp-content/themes/child/src/manifests/x.php','w').write('<?php')", r'src/manifests/x\.php'),
            'unlisted_manifest_name': (r"import os;os.makedirs('wp-content/themes/child/src/manifests',exist_ok=True);open('wp-content/themes/child/src/manifests/evil.json','w').write('{}')", r'evil\.json'),
            'nested_manifest': (r"import os;os.makedirs('wp-content/themes/child/src/manifests/sub',exist_ok=True);open('wp-content/themes/child/src/manifests/sub/block-manifest.json','w').write('{}')", r'sub'),
            'inactive_theme_manifest': (r"import os;os.makedirs('wp-content/themes/other/src/manifests',exist_ok=True);open('wp-content/themes/other/src/manifests/block-manifest.json','w').write('{}')", r'outside selected/owning roots: wp-content/themes/other'),
            'other_test_file': (r"import os;os.makedirs('wp-content/themes/child/tests/icons',exist_ok=True);open('wp-content/themes/child/tests/icons/other.json','w').write('{}')", r'tests/icons/other\.json'),
            'tests_php': (r"import os;os.makedirs('wp-content/themes/child/tests',exist_ok=True);open('wp-content/themes/child/tests/bootstrap.php','w').write('<?php')", r'bootstrap\.php'),
            'sw_js_nested': (r"import os;os.makedirs('wp-content/themes/child/src',exist_ok=True);open('wp-content/themes/child/src/sw.js','w').write('x')", r'src/sw\.js'),
            'sw_php': (r"open('wp-content/themes/child/sw.php','w').write('<?php')", r'sw\.php'),
            'sw_js_inactive_theme': (r"import os;os.makedirs('wp-content/themes/other',exist_ok=True);open('wp-content/themes/other/sw.js','w').write('x')", r'outside selected/owning roots: wp-content/themes/other'),
            'project_root_build_logs': (r"import os;os.makedirs('.build-logs',exist_ok=True);open('.build-logs/x.log','w').write('x')", r'outside selected/owning roots: \.build-logs'),
        }
        for name, (script, pattern) in cases.items():
            with self.subTest(case=name):
                self.setUp()
                before = tree(self.host)
                with self.assertRaisesRegex(bc.OutputRefused, pattern):
                    self.run_build(script)
                self.assertEqual(tree(self.host), before)

    def test_harness_logs_live_outside_the_project_and_are_filtered(self):
        logs = self.root / 'stage-logs'; logs.mkdir()
        (logs / 'fixture-prod-build.log').write_text('ok'); (logs / 'evil.php').write_text('x'); (logs / 'link.log').symlink_to('/etc/hosts'); (logs / 'sub.log').mkdir()
        dest = self.root / 'evidence'
        self.assertEqual(bc.collect_harness_logs(logs, dest), ['fixture-prod-build.log'])
        self.assertEqual(sorted(p.name for p in dest.iterdir()), ['fixture-prod-build.log'])


class DependencyProjection(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix='dep-projection-'); self.addCleanup(self.tmp.cleanup)
        self.root = pathlib.Path(self.tmp.name).resolve()
        self.donor = self.root / 'donor/node_modules'; (self.donor / 'pkg/bin').mkdir(parents=True)
        (self.donor / 'pkg/index.js').write_text('module.exports=1'); (self.donor / 'pkg/bin/run').write_text('#!/bin/sh'); os.chmod(self.donor / 'pkg/bin/run', 0o755)
        (self.donor / '.bin').mkdir(); (self.donor / '.bin/run').symlink_to('../pkg/bin/run')

    def test_projection_gets_cache_mountpoint_and_donor_never_does(self):
        before = bc.snapshot_full(self.donor)
        projection = bc.build_dependency_projection(self.donor, self.root / 'proj')
        self.assertTrue((projection / '.cache').is_dir())
        self.assertFalse((self.donor / '.cache').exists(), 'the original dependency donor must not gain .cache')
        self.assertEqual(os.readlink(projection / '.bin/run'), '../pkg/bin/run')
        self.assertEqual(stat.S_IMODE((projection / 'pkg/bin/run').stat().st_mode), 0o755)
        self.assertEqual((projection / 'pkg/index.js').read_text(), 'module.exports=1')
        self.assertEqual(bc.verify_donor_unchanged(self.donor, before), {'entries': len(before), 'unchanged': True})

    def test_mount_flags_are_readonly_bounded_and_never_name_the_donor(self):
        projection = bc.build_dependency_projection(self.donor, self.root / 'proj')
        flags = bc.dependency_mount_flags(projection, '/build/project/node_modules', 501, 20)
        text = ' '.join(flags)
        self.assertIn('src=%s,dst=/build/project/node_modules,readonly' % projection, text)
        self.assertRegex(text, r'/build/project/node_modules/\.cache:rw,noexec,nosuid,size=128m,uid=501,gid=20')
        self.assertNotIn(str(self.donor), text)

    def test_donor_mutation_is_detected_for_cache_bytes_and_mode(self):
        for name, mutate in {
            'cache dir': lambda: (self.donor / '.cache').mkdir(),
            'bytes': lambda: (self.donor / 'pkg/index.js').write_text('tampered'),
            'mode': lambda: os.chmod(self.donor / 'pkg/index.js', 0o600),
            'extra file': lambda: (self.donor / 'pkg/new.js').write_text('x'),
            'removed': lambda: (self.donor / 'pkg/index.js').unlink(),
        }.items():
            with self.subTest(name):
                self.tearDown_donor(); self.setUp()
                before = bc.snapshot_full(self.donor); mutate()
                with self.assertRaisesRegex(RuntimeError, 'Dependency donor changed'):
                    bc.verify_donor_unchanged(self.donor, before)

    def tearDown_donor(self):
        shutil.rmtree(self.root / 'donor', ignore_errors=True)

    def test_isolated_build_no_longer_creates_cache_in_the_donor(self):
        source = (TOOLS / 'isolated-build.py').read_text()
        self.assertNotIn("cache/'.cache'", source)
        self.assertNotIn('cache_store', source)
        self.assertIn('containment.dependency_mount_flags(', source)
        self.assertIn('containment.return_outputs(', source)
        self.assertNotIn('shutil.copy2(source,dest)', source)


if __name__ == '__main__':
    unittest.main()
