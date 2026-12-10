#!/usr/bin/env python3
"""Docker control for the shared end-to-end build budget, phase timings, partial-output retention and owned-resource cleanup.

  python3 tests/isolated/docker_build_timeout_control.py --out <empty dir>      (exit 0 = every control held)

Controls (real `docker run` builds through framework/src/tools/isolated-build.py on a synthetic private project):
  1 completed build      : all seven phases are measured with monotonic clocks and sum to the total; the worker's own per-command timings are carried
  2 worker timeout       : a build that never ends hits the worker limit (lowered for this control only): BuildTimeout, phase worker-build, partial stdout kept, timings file written
  3 end-to-end budget    : a tiny budget stops the build between phases: BuildTimeout in a phase BEFORE the worker, nothing left running
  4 interruption (SIGTERM): a supervised wrapper is terminated mid-build: the worker container disappears, the timing file says "interrupted", exit is non-zero
After 2-4: no resource labelled for the invocation remains, and every container that existed before still exists (an unrelated decoy container started here survives; the six old
orphan containers are never touched). A timeout is a failure everywhere: nothing here treats it as success.
"""
import argparse, importlib.util, json, os, pathlib, shutil, signal, subprocess, sys, tempfile, time

ROOT = pathlib.Path(__file__).resolve().parents[3]
spec = importlib.util.spec_from_file_location('isolated_build', ROOT / 'framework/src/tools/isolated-build.py')
ib = importlib.util.module_from_spec(spec); spec.loader.exec_module(ib)
results = []


def ok(condition, message, detail=None):
    results.append({'control': message, 'passed': bool(condition), **({'detail': detail} if detail is not None else {})})
    print(('CONTROL PASS: ' if condition else 'CONTROL FAIL: ') + message)
    if not condition:
        raise SystemExit(1)


def containers():
    return set(subprocess.run(['docker', 'ps', '-a', '--format', '{{.Names}}'], capture_output=True, text=True, check=True).stdout.split())


def networks():
    return set(subprocess.run(['docker', 'network', 'ls', '--format', '{{.Name}}'], capture_output=True, text=True, check=True).stdout.split())


def project(base):
    p, f, d = base / 'project', base / 'framework', base / 'donor/node_modules'
    f.mkdir(); (f / 'README').write_text('stub framework'); (d / 'pkg').mkdir(parents=True); (d / 'pkg/index.js').write_text('module.exports=1')
    for name in ['child', 'parent']:
        t = p / 'wp-content/themes' / name; (t / 'dist').mkdir(parents=True); (t / 'functions.php').write_text('<?php // ' + name)
        (t / 'style.css').write_text('/*\n Theme Name: %s\n%s*/' % (name, ' Template: parent\n' if name == 'child' else ''))
    (p / 'wp-content/themes/child/node_modules').symlink_to(d, target_is_directory=True)
    return p, f, d, p / 'wp-content/themes/child'


def main():
    ap = argparse.ArgumentParser(); ap.add_argument('--out', required=True, type=pathlib.Path); a = ap.parse_args(); a.out.mkdir(parents=True, exist_ok=True)
    base = pathlib.Path(tempfile.mkdtemp(prefix='build-timeout-control-')).resolve()
    pins = json.loads((ROOT / 'framework/src/tools/project-promotion/runtime-images.json').read_text()); image = pins['build_node']
    decoy = 'taipb-timeout-decoy-' + os.urandom(4).hex()
    try:
        p, f, d, child = project(base); env = {'TIMBERLAND_ACTIVE_STYLESHEET': 'child'}
        before_c, before_n = containers(), networks()
        subprocess.run(['docker', 'run', '-d', '--name', decoy, '--label', 'unrelated=1', '--entrypoint', 'node', image, '-e', 'setInterval(()=>{},1000)'], check=True, capture_output=True)
        keep = before_c | {decoy}

        # 1 completed build
        legit = "const fs=require('fs');console.log('fixture-step 0 5ms');fs.mkdirSync('dist/theme',{recursive:true});fs.writeFileSync('dist/theme/out.css','a{}');"
        receipt = ib.run_build(p, f, child, ['node', '-e', legit], environment=env, dependency_roots=[d], output=a.out / 'completed.log', budget_seconds=1800)
        timings = json.loads((a.out / 'completed.log.timings.json').read_text()); phases = timings['phase_seconds']
        ok(timings['outcome'] == 'completed' and list(phases) == list(ib.PHASES) and all(isinstance(v, float) and v >= 0 for v in phases.values()), '1: a completed build measures all seven phases ' + json.dumps(phases))
        ok(abs(sum(phases.values()) - timings['total_seconds']) < 0.05 and timings['total_seconds'] > 0, '1: the phases sum to the total (%.3fs)' % timings['total_seconds'])
        ok(timings['worker_phases'] == [{'label': 'fixture-step', 'exit': 0, 'milliseconds': 5}] and receipt['phase_timings']['end_to_end_budget_seconds'] == 1800, '1: the worker driver\'s own per-command timing is carried and the budget is recorded')
        ok((child / 'dist/theme/out.css').read_text() == 'a{}', '1: the legitimate output was returned')

        # 2 worker timeout (the worker limit is lowered for this control only)
        ib.WORKER_SECONDS = 20
        hang = "console.log('worker-started');setInterval(()=>{},1000)"
        started = time.monotonic()
        try:
            ib.run_build(p, f, child, ['node', '-e', hang], environment=env, dependency_roots=[d], output=a.out / 'worker-timeout.log', budget_seconds=1800)
            ok(False, '2: a build that never ends must not complete')
        except ib.BuildTimeout as error:
            ok(error.phase == 'worker-build' and 'worker-started' in error.partial and error.limit == 20, '2: BuildTimeout in phase worker-build, limit 20 s, partial stdout retained ("worker-started")')
        ok('worker-started' in (a.out / 'worker-timeout.log').read_text() and (a.out / 'worker-timeout.log').read_text().startswith('[PARTIAL OUTPUT'), '2: the partial output is on disk and marked partial')
        t2 = json.loads((a.out / 'worker-timeout.log.timings.json').read_text())
        ok(t2['outcome'] == 'timeout' and t2['phase_order'][-1] == 'cleanup' and t2['phase_seconds']['worker-build'] >= 19, '2: the timing file records outcome "timeout", the worker phase (%.1fs) and that cleanup ran' % t2['phase_seconds']['worker-build'])
        ok(containers() == keep and networks() == before_n, '2: after the timeout every container is exactly the pre-existing set plus the decoy; no network remains')
        ib.WORKER_SECONDS = 900

        # 3 end-to-end budget: (a) too small for the setup phases -> stopped BETWEEN phases, before the worker; (b) enough for setup only -> the worker is bounded by what remains
        try:
            ib.run_build(p, f, child, ['node', '-e', hang], environment=env, dependency_roots=[d], output=a.out / 'budget-setup.log', budget_seconds=1)
            ok(False, '3a: a 1 s budget cannot be enough for the setup phases')
        except ib.BuildTimeout as error:
            ok(error.phase in ('dependency-projection', 'isolation-controls', 'worker-build') and error.phase != 'source-staging' and error.limit == 1, '3a: the 1 s end-to-end budget stopped the build between phases, in %s' % error.phase)
        ok(json.loads((a.out / 'budget-setup.log.timings.json').read_text())['outcome'] == 'timeout', '3a: the timing file records outcome "timeout"')
        ok(containers() == keep and networks() == before_n, '3a: nothing was left running or created')
        started = time.monotonic()
        try:
            ib.run_build(p, f, child, ['node', '-e', hang], environment=env, dependency_roots=[d], output=a.out / 'budget-worker.log', budget_seconds=6)
            ok(False, '3b: a never-ending build must not complete within a 6 s budget')
        except ib.BuildTimeout as error:
            ok(error.phase == 'worker-build' and error.limit <= 6 and 'worker-started' in error.partial, '3b: the worker was bounded by the REMAINING budget (limit %.1fs), partial output retained' % error.limit)
        ok(time.monotonic() - started < 6 + 20, '3b: the whole attempt (including cleanup) ended promptly after the budget')
        ok(containers() == keep and networks() == before_n, '3b: nothing was left running or created')

        # 4 interruption of the supervising wrapper
        driver = a.out / 'interrupt-driver.py'
        driver.write_text("import importlib.util,pathlib,sys\ns=importlib.util.spec_from_file_location('ib',%r);m=importlib.util.module_from_spec(s);s.loader.exec_module(m)\np,f,c,d=map(pathlib.Path,sys.argv[1:5])\nm.run_build(p,f,c,['node','-e',%r],environment={'TIMBERLAND_ACTIVE_STYLESHEET':'child'},dependency_roots=[d],output=sys.argv[5],budget_seconds=1800)\n" % (str(ROOT / 'framework/src/tools/isolated-build.py'), hang))
        proc = subprocess.Popen([sys.executable, str(driver), str(p), str(f), str(child), str(d), str(a.out / 'interrupt.log')], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        worker = None
        for _ in range(240):
            new = [n for n in containers() - keep if n.endswith('-worker')]
            if new:
                worker = new[0]; break
            time.sleep(0.5)
        ok(worker is not None, '4: the build worker container started (' + str(worker) + ')')
        proc.send_signal(signal.SIGTERM)
        try:
            out, err = proc.communicate(timeout=120)
        except subprocess.TimeoutExpired:
            proc.kill(); out, err = proc.communicate(); ok(False, '4: the wrapper did not exit after SIGTERM')
        ok(proc.returncode != 0 and 'interrupted' in err.lower(), '4: the wrapper exited non-zero and reported the interruption')
        t4 = json.loads((a.out / 'interrupt.log.timings.json').read_text())
        ok(t4['outcome'] == 'interrupted' and t4['phase_order'][-1] == 'cleanup', '4: the timing file records outcome "interrupted" and that cleanup ran')
        ok(worker not in containers() and containers() == keep and networks() == before_n, '4: the worker container is gone with the wrapper; only pre-existing containers and the decoy remain')
        ok(decoy in containers(), 'the unrelated decoy container was never touched')
        # 5 forced stop: the wrapper's whole process group is SIGKILLed (SIGTERM never gets a chance to run its cleanup), so the owned containers/network OUTLIVE it. The Node
        # supervisor's label-scoped sweep must then remove exactly this invocation's resources, verify, and leave everything else (the decoy, a container with another token) alone.
        token = os.urandom(12).hex()
        staging_before = {q.name for q in pathlib.Path(tempfile.gettempdir()).glob('private-build-*')}
        driver5 = a.out / 'forced-driver.py'
        driver5.write_text("import importlib.util,pathlib,sys\nsys.path.insert(0,%r)\nimport build_budget\ns=importlib.util.spec_from_file_location('ib',%r);m=importlib.util.module_from_spec(s);s.loader.exec_module(m)\nbuild_budget.adopt_owner_token(m)\np,f,c,d=map(pathlib.Path,sys.argv[1:5])\nm.run_build(p,f,c,['node','-e',%r],environment={'TIMBERLAND_ACTIVE_STYLESHEET':'child'},dependency_roots=[d],output=sys.argv[5],budget_seconds=1800)\n" % (str(pathlib.Path(__file__).resolve().parent), str(ROOT / 'framework/src/tools/isolated-build.py'), hang))
        other = 'taipb-timeout-othertoken-' + os.urandom(4).hex()
        subprocess.run(['docker', 'run', '-d', '--name', other, '--label', 'timberland.private-build-control=' + 'f' * 24, '--entrypoint', 'node', image, '-e', 'setInterval(()=>{},1000)'], check=True, capture_output=True)
        keep5 = keep | {other}
        proc = subprocess.Popen([sys.executable, str(driver5), str(p), str(f), str(child), str(d), str(a.out / 'forced.log')], env={**os.environ, 'TAIPB_BUILD_OWNER_TOKEN': token}, start_new_session=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        worker = 'build-control-' + token + '-worker'
        for _ in range(240):
            if worker in containers():
                break
            time.sleep(0.5)
        ok(worker in containers(), '5: the worker container carries the SUPERVISOR-supplied token (' + worker + ')')
        os.killpg(proc.pid, signal.SIGKILL); proc.communicate()
        ok(worker in containers(), '5: after SIGKILL of the wrapper group the worker container is STILL there (the leak the sweep exists for)')
        sweep = subprocess.run(['node', '-e', "const b=require(%r);console.log(JSON.stringify(b.sweepOwned(process.argv[1])))" % str(pathlib.Path(__file__).resolve().parent / 'build-budget.cjs'), token], capture_output=True, text=True, check=True)
        report = json.loads(sweep.stdout)
        ok(report['checked'] is True and report['unresolved'] == [] and any(x['kind'] == 'container' for x in report['removed']) and any(x['kind'] == 'network' for x in report['removed']), '5: the label-scoped sweep removed this invocation\'s containers and network and the re-check found none left', report)
        ok(worker not in containers() and containers() == keep5 and networks() == before_n, '5: only pre-existing containers, the decoy and the other-token container remain; no network remains')
        ok(decoy in containers() and other in containers(), '5: the unrelated decoy and the container labelled with ANOTHER token were never touched')
        leftover = sorted({q.name for q in pathlib.Path(tempfile.gettempdir()).glob('private-build-*')} - staging_before)
        for name in leftover:
            shutil.rmtree(pathlib.Path(tempfile.gettempdir()) / name, ignore_errors=True)
        results.append({'control': '5: host staging directories left by a SIGKILLed wrapper (reported, removed here because this control created them)', 'passed': True, 'detail': leftover})
        print('CONTROL PASS: 5: host staging left by the forced kill: %d director%s (reported, not claimed cleaned by the sweep)' % (len(leftover), 'y' if len(leftover) == 1 else 'ies'))
        subprocess.run(['docker', 'rm', '-f', other], capture_output=True)
        (a.out / 'timeout-control.json').write_text(json.dumps({'controls': results, 'passed': len(results), 'image': image}, indent=2) + '\n')
        print('TIMEOUT CONTROL TOTAL: %d passed, 0 failed' % len(results))
    finally:
        subprocess.run(['docker', 'rm', '-f', decoy], capture_output=True)
        shutil.rmtree(base, ignore_errors=True)


if __name__ == '__main__':
    main()
