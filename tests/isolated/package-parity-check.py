#!/usr/bin/env python3
"""Physical package parity: the framework as a Composer-INSTALLED real directory (no symlink to a source checkout) must equal the reviewed framework identity.

  python3 tests/isolated/package-parity-check.py --distribution DIR --derived derive.json --plugin DIR --scratch EMPTY_DIR --out report.json [--report distribution.json]

DIR is the output of framework/src/tools/workflow-acceptance/package-fixture.py (framework.zip, framework.tar.gz, files.json, composer-project/vendor/...).
Checks (each fails the run; no assert statements, so it survives python -O):
  1. the installed package is a real directory, not a link, and the Composer install log recorded scripts/plugins disabled and offline;
  2. the ZIP and the tar.gz extract to the SAME files, bytes and modes as files.json, and the installed directory equals both;
  3. the installed directory's measured tree (the plugin's InstalledCode::measure, the product measurement) equals the tree DERIVED from the reviewed base + patch + build outputs
     (derive.json, from independently replayed Git objects, never from this installation);
  4. controls on a scratch copy of the install: a changed byte, an extra file, a missing file, a mode change and a symlink in place of the directory are each refused.
"""
import sys
if sys.version_info < (3, 9):
    raise SystemExit('Python 3.9 or newer is required')
import argparse, hashlib, io, json, os, pathlib, shutil, subprocess, tarfile, zipfile
sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import project_descriptor as pdesc


def fail(message):
    sys.stderr.write('PARITY FAIL: ' + message + '\n')
    raise SystemExit(1)


def sha(b):
    return hashlib.sha256(b).hexdigest()


def measure(plugin, directory):
    code = "define('ABSPATH','/tmp/x/');require $argv[1].'/vendor/autoload.php';$m=TimberlandAIPageBuilder\\InstalledCode::measure(['framework'=>$argv[2]]);echo json_encode($m['framework']);"
    r = subprocess.run(['php', '-r', code, str(plugin), str(directory)], capture_output=True, text=True)
    if r.returncode != 0:
        return None, r.stderr.strip()[:200]
    return json.loads(r.stdout), ''


def tree_of(directory):
    files = {}
    base = pathlib.Path(directory)
    for p in sorted(base.rglob('*')):
        if p.is_symlink():
            fail('symlink inside the package: ' + str(p.relative_to(base)))
        if p.is_file():
            files[str(p.relative_to(base))] = {'sha256': sha(p.read_bytes()), 'mode': p.stat().st_mode & 0o777}
    return files


def main():
    ap = argparse.ArgumentParser()
    for name in ('distribution', 'derived', 'plugin', 'scratch', 'out'):
        ap.add_argument('--' + name, required=True)
    ap.add_argument('--report', help='package-fixture report (distribution.json); default: <distribution>/../evidence/distribution.json')
    pdesc.add_arguments(ap)
    a = ap.parse_args()
    try:
        desc = pdesc.from_args(a)
    except pdesc.DescriptorError as error:
        fail('project descriptor refused [%s]: %s' % (error.code, error))
    dist, plugin, scratch = pathlib.Path(a.distribution).resolve(), pathlib.Path(a.plugin).resolve(), pathlib.Path(a.scratch).resolve()
    if scratch.exists() and any(scratch.iterdir()):
        fail('--scratch must be empty')
    scratch.mkdir(parents=True, exist_ok=True)
    installed = dist / 'composer-project' / desc.vendor_path
    report = {'kind': 'physical-package-parity', 'checks': []}

    def ok(name, detail=''):
        report['checks'].append({'check': name, 'ok': True, 'detail': detail})
        sys.stdout.write('PASS: %s %s\n' % (name, detail))

    # 1. real directory + the install log's own flags
    if installed.is_symlink() or not installed.is_dir():
        fail('the installed framework is a link or missing: ' + str(installed))
    ok('installed framework is a real directory, not a link')
    report_file = pathlib.Path(a.report).resolve() if a.report else dist.parent / 'evidence/distribution.json'
    distribution = json.loads(report_file.read_text()) if report_file.is_file() else None
    if not distribution or not (distribution.get('offline') is True and distribution.get('scripts_and_plugins_disabled') is True and distribution.get('installed_physical') is True and distribution.get('all_installed_bytes_match') is True):
        fail('the package report does not record an offline, scripts/plugins-disabled, physical, byte-matching install')
    ok('package report: offline, scripts and plugins disabled, physical install, installed bytes match archive', 'files=%s' % distribution['files'])
    # 2. archives equal each other, the manifest and the installed directory
    manifest = json.loads((dist / 'files.json').read_text())
    zip_tree = {}
    with zipfile.ZipFile(dist / 'framework.zip') as z:
        for info in z.infolist():
            if info.is_dir():
                continue
            zip_tree[info.filename.split('/', 1)[1]] = {'sha256': sha(z.read(info)), 'mode': (info.external_attr >> 16) & 0o777}
    tar_tree = {}
    with tarfile.open(dist / 'framework.tar.gz') as t:
        for m in t.getmembers():
            if m.isfile():
                tar_tree[m.name.split('/', 1)[1]] = {'sha256': sha(t.extractfile(m).read()), 'mode': m.mode & 0o777}
    installed_tree = tree_of(installed)
    for label, tree in (('zip', zip_tree), ('tar.gz', tar_tree), ('installed directory', installed_tree)):
        if tree != manifest:
            missing = sorted(set(manifest) - set(tree))[:3]
            extra = sorted(set(tree) - set(manifest))[:3]
            fail('%s differs from files.json (missing %s, extra %s, or bytes/modes differ)' % (label, missing, extra))
    ok('zip, tar.gz and the installed directory contain the same files, bytes and modes', 'files=%d' % len(manifest))
    # 3. product measurement equals the independently derived reviewed identity
    expected = json.loads(pathlib.Path(a.derived).read_text())['repositories']['framework']['expected_tree_sha256']
    measured, err = measure(plugin, installed)
    if measured is None or measured['tree_sha256'] != expected:
        fail('installed tree %s differs from the reviewed identity %s %s' % ((measured or {}).get('tree_sha256'), expected, err))
    ok('installed package equals the reviewed framework identity (derived from base, patch and receipted build outputs)', 'files=%d tree=%s' % (measured['file_count'], expected[:12]))
    report['expected_tree_sha256'], report['measured_tree_sha256'], report['installed_file_count'] = expected, measured['tree_sha256'], measured['file_count']
    # 4. controls on a scratch copy
    controls = []

    def control(name, mutate):
        copy = scratch / name
        shutil.copytree(installed, copy, symlinks=True)
        mutate(copy)
        m, err = measure(plugin, copy)
        refused = m is None or m['tree_sha256'] != expected
        controls.append({'control': name, 'refused': refused, 'reason': err or ('tree differs' if m else '')})
        if not refused:
            fail('control NOT refused: ' + name)
        sys.stdout.write('PASS: control refused (%s)\n' % name)

    first = sorted(manifest)[0]
    control('changed-byte', lambda c: (c / first).write_bytes((c / first).read_bytes() + b'\n'))
    control('extra-file', lambda c: (c / 'zz-extra-control.php').write_text('<?php\n'))
    control('missing-file', lambda c: (c / first).unlink())
    control('mode-change', lambda c: os.chmod(c / first, ((c / first).stat().st_mode & 0o777) ^ 0o111))
    control('nested-symlink', lambda c: ((c / 'zz-link').symlink_to('/etc/hosts')))
    report['controls'] = controls
    report['ok'] = True
    pathlib.Path(a.out).write_text(json.dumps(report, indent=2) + '\n')
    sys.stdout.write('PARITY OK: %d checks, %d controls\n' % (len(report['checks']), len(controls)))
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
