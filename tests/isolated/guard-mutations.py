#!/usr/bin/env python3
"""Mutation controls for the save guard (GuardedSave / GenerationReceipt / HandoffRuntime).

Each mutation is applied to a PRIVATE COPY of the plugin (never to the source tree), the unit suite is run against the copy, and the mutation must be CAUGHT: at least one test must
fail. The unmutated copy must pass first. The source tree is hashed before and after; any difference fails the run. Complete logs are kept next to the summary.

    python3 tests/isolated/guard-mutations.py --out <empty dir>      (env TAIPB_TEST_FRAMEWORK_ROOT = the framework checkout)
"""
import argparse, hashlib, json, os, pathlib, re, shutil, subprocess, sys, tempfile

PLUGIN = pathlib.Path(__file__).resolve().parents[2]

# name -> (file, exact text, replacement). Each `old` text must occur exactly once.
MUTATIONS = {
    'obsolete-alone-refusal-off': ('includes/GuardedSave.php',
        "        $problem = self::obsolete_problem($id, $found['obsolete'], $applications);\n        if (null !== $problem) {\n            return self::refuse($problem);\n        }\n",
        "        $problem = null;\n"),
    'live-receipt-authorises-any-obsolete-content': ('includes/GuardedSave.php',
        "            foreach ($live as $application) {\n                if (GenerationReceipt::covered_by(['blocks' => $application['blocks']], $row)) {\n                    continue 2;\n                }\n            }\n",
        "            if ([] !== $live) {\n                continue;\n            }\n"),
    'nested-save-inherits-authority': ('includes/GuardedSave.php',
        "        $nested = null !== self::$active;\n        if (!isset($postarr['post_content'])) {",
        "        $nested = null !== self::$active;\n        if ($nested) {\n            return $maybe_empty;\n        }\n        if (!isset($postarr['post_content'])) {"),
    'nested-application-allowed': ('includes/GuardedSave.php',
        "        if ($nested) {\n            return self::refuse('a generated application cannot be saved from inside another guarded save",
        "        if (false && $nested) {\n            return self::refuse('a generated application cannot be saved from inside another guarded save"),
    'nested-save-overwrites-outer-intended-content': ('includes/GuardedSave.php',
        "            if ($id !== self::$active['post_id'] || null === $arrSha || $arrSha !== self::$active['checked_sha256'] || null !== self::$active['intended_sha256']) {\n                return $data; // some other write that is not tracked: it never speaks for the guarded save\n            }\n",
        ""),
    'nested-after-insert-concludes-outer-save': ('includes/GuardedSave.php',
        "        if (self::close_shadow($postId, $post)) {\n            return; // the end of a nested ordinary save of this page, not of the guarded one\n        }\n",
        ""),
    'expired-offers-not-recognised': ('includes/GenerationReceipt.php',
        "            $kept = $ledger[$receipt] ?? null;\n            if (is_array($kept)",
        "            $kept = null;\n            if (is_array($kept)"),
    'expired-record-dropped-while-owner-pending': ('includes/GenerationReceipt.php',
        "                if ('absent' === $state) {\n                    $drop[] = $receipt;",
        "                if (true) {\n                    $drop[] = $receipt;"),
    'prune-infers-owner-from-current-editor': ('includes/GenerationReceipt.php',
        "                $state = $workflow->owner_state($owner, $postId);",
        "                $state = null !== $workflow->pending($postId) ? 'present' : 'absent';"),
    'ledger-change-uses-stale-read': ('includes/GenerationReceipt.php',
        "        $done = false;\n        $locked = $runtime->with_ledger_lock($postId, static function () use ($runtime, $postId, $change, &$done): void {\n            $runtime->forget_meta_cache($postId);\n            $ledger = self::ledger($postId);",
        "        $done = false;\n        $stale = self::ledger($postId);\n        $locked = $runtime->with_ledger_lock($postId, static function () use ($runtime, $postId, $change, &$done, $stale): void {\n            $ledger = $stale;"),
    'ledger-lock-failure-ignored': ('includes/GenerationReceipt.php',
        "        return $locked && $done;",
        "        return true;"),
    'unreadable-owner-state-erases-record': ('includes/HandoffWorkflow.php',
        "        } catch (\\Throwable $e) {\n            return 'unknown';",
        "        } catch (\\Throwable $e) {\n            return 'absent';"),
    'malformed-owner-record-reads-as-absent': ('includes/HandoffWorkflow.php',
        "                return 'unknown'; // the record is PRESENT but malformed: not proof that nothing is pending",
        "                return 'absent';"),
    'malformed-owner-option-normalised-to-empty': ('includes/HandoffRuntime.php',
        "            throw new \\UnexpectedValueException('the stored pending-handoff option is present but is not an array');",
        "            return [];"),
    'owner-state-never-proves-absence': ('includes/HandoffWorkflow.php',
        "            if (!array_key_exists($key, $state)) {\n                return 'absent'; // a readable option with no record for this page",
        "            if (!array_key_exists($key, $state)) {\n                return 'unknown';"),
    'ledger-bound-removed': ('includes/GenerationReceipt.php',
        "            if (count(self::ledger($post_id)) >= self::LEDGER_MAX) {",
        "            if (false) {"),
    'consumed-receipt-keeps-durable-record': ('includes/GenerationReceipt.php',
        "        self::ledger_remove($id, [$receipt]);\n        CheckQueue::mark_generated($id);",
        "        CheckQueue::mark_generated($id);"),
    'completion-retirement-off': ('includes/GenerationReceipt.php',
        "            if (isset(self::$completed[(string) ($row['handoff']['handoff_id'] ?? '')]) || ('' !== (string) ($row['blocks_sha256'] ?? '') && in_array((string) $row['blocks_sha256'], self::$completed, true))) {",
        "            if (false) {"),
    'commit-result-ignored': ('includes/HandoffRuntime.php',
        "false !== $wpdb->query('COMMIT')",
        "(bool) $wpdb->query('COMMIT') || true"),
    'evidence-not-required-for-completion': ('includes/GenerationReceipt.php',
        "            $evidence = GuardedSave::take_evidence($receipt, $id);\n            if (null === $evidence) {\n                return false;\n            }\n",
        "            $evidence = GuardedSave::take_evidence($receipt, $id);\n"),
}


def tree_hash(root: pathlib.Path) -> str:
    h = hashlib.sha256()
    for p in sorted(root.rglob('*')):
        if p.is_file() and p.relative_to(root).parts[0] not in ('vendor', 'node_modules', '.git', '.phpunit.cache') and 'node_modules' not in p.parts:
            h.update(str(p.relative_to(root)).encode()); h.update(hashlib.sha256(p.read_bytes()).digest())
    return h.hexdigest()


def run_suite(copy: pathlib.Path, log: pathlib.Path) -> tuple[int, list[str], str]:
    env = dict(os.environ)
    r = subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', '--testsuite', 'unit', '--no-progress', '--colors=never'], cwd=copy, env=env, capture_output=True, text=True)
    text = r.stdout + r.stderr
    log.write_text(text)
    failed = sorted(set(re.findall(r'^\d+\) (\S+)', text, re.M)))
    summary = (re.findall(r'^(OK \(.*\)|Tests: .*)$', text, re.M) or ['no summary'])[-1]
    return r.returncode, failed, summary


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument('--out', required=True, type=pathlib.Path)
    a = ap.parse_args()
    if 'TAIPB_TEST_FRAMEWORK_ROOT' not in os.environ:
        sys.exit('TAIPB_TEST_FRAMEWORK_ROOT is required')
    out = a.out.resolve()
    if out.exists() and any(out.iterdir()):
        sys.exit('output directory must be empty')
    out.mkdir(parents=True, exist_ok=True)
    before = tree_hash(PLUGIN)
    scratch = pathlib.Path(tempfile.mkdtemp(prefix='guard-mutations-', dir=out))
    results = []
    failures = []

    def make_copy(name: str) -> pathlib.Path:
        d = scratch / name
        d.mkdir()
        # A real copy including vendor/: the Composer autoloader resolves classes relative to its own directory, so a symlinked vendor would silently load the UNMUTATED includes.
        d.rmdir()
        subprocess.run(['cp', '-cR' if sys.platform == 'darwin' else '-R', str(PLUGIN), str(d)], check=True)
        for junk in ('node_modules', '.git', '.phpunit.cache'):
            if (d / junk).exists():
                shutil.rmtree(d / junk)
        return d

    base = make_copy('baseline')
    code, failed, summary = run_suite(base, out / 'baseline.log')
    print(('MUTATION PASS' if code == 0 else 'MUTATION FAIL') + ': unmutated copy of the plugin: exit %d (%s)' % (code, summary))
    if code != 0:
        failures.append('baseline')
    results.append({'name': 'baseline', 'exit': code, 'failed_tests': failed, 'summary': summary})
    for name, (file, old, new) in MUTATIONS.items():
        d = make_copy(name)
        text = (d / file).read_text()
        if text.count(old) != 1:
            print('MUTATION FAIL: %s: the text to mutate occurs %d times (expected exactly 1)' % (name, text.count(old)))
            failures.append(name)
            results.append({'name': name, 'exit': None, 'failed_tests': [], 'summary': 'mutation did not apply'})
            continue
        (d / file).write_text(text.replace(old, new))
        code, failed, summary = run_suite(d, out / (name + '.log'))
        caught = code != 0 and len(failed) > 0
        print(('MUTATION PASS' if caught else 'MUTATION FAIL') + ': %s is caught by %d test(s): exit %d' % (name, len(failed), code))
        if not caught:
            failures.append(name)
        results.append({'name': name, 'file': file, 'exit': code, 'failed_tests': failed, 'summary': summary, 'caught': caught})
    shutil.rmtree(scratch)
    after = tree_hash(PLUGIN)
    same = before == after
    print(('MUTATION PASS' if same else 'MUTATION FAIL') + ': the source tree is byte-identical before and after (%s)' % before[:16])
    if not same:
        failures.append('source tree changed')
    (out / 'summary.json').write_text(json.dumps({'source_tree_sha256': before, 'unchanged': same, 'results': results}, indent=1) + '\n')
    print('MUTATION TOTAL: %d mutations, %d caught, %d failures' % (len(MUTATIONS), sum(1 for r in results if r.get('caught')), len(failures)))
    return 1 if failures else 0


if __name__ == '__main__':
    sys.exit(main())
