import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { frameworkUrl, frameworkRoot } from './framework-root.mjs';
process.env.TAIPB_TEST_FRAMEWORK_ROOT = frameworkRoot(); // the harness module below reads the same selection
const { treeSha256 } = await import(frameworkUrl('src/tools/project-promotion/expected-identity.mjs'));
const { hostTree } = await import('../isolated/promotion-trusted-identity.mjs');
const PLUGIN = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const measure = (roots) => { const r = spawnSync('php', ['-r', "require $argv[1].'/includes/ScopedContent.php';require $argv[1].'/includes/InstalledCode.php';echo json_encode(TimberlandAIPageBuilder\\InstalledCode::measure(json_decode($argv[2],true)));", PLUGIN, JSON.stringify(roots)], { encoding: 'utf8' }); assert.equal(r.status, 0, r.stderr); return JSON.parse(r.stdout); };
test('the native harness host measurement equals the plugin measurement (root dev dirs excluded, repository links, nested look-alikes measured)', (t) => {
    const d = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'host-tree-'))); t.after(() => fs.rmSync(d, { recursive: true, force: true }));
    const w = (rel, body, mode = 0o644) => { const f = path.join(d, rel); fs.mkdirSync(path.dirname(f), { recursive: true }); fs.writeFileSync(f, body); fs.chmodSync(f, mode); };
    w('a/src/x.php', 'x'); w('a/bin/run', '#!/bin/sh', 0o755); w('a/node_modules/dep/i.js', 'ignored'); w('a/.git/HEAD', 'ignored'); w('a/includes/.cache/evil.php', 'measured'); w('a/node_modules2/k.php', 'measured');
    w('a/dist/wp/css/patterns/organisms/h.css.gz', 'regenerable'); w('a/dist/wp/css/patterns/organisms/h.css', 'measured'); w('a/dist/wp/css/patterns/organisms/deep/h.css.gz', 'measured: not the exact pattern');
    w('b/y.php', 'y'); fs.mkdirSync(path.join(d, 'a/vendor'), { recursive: true }); fs.symlinkSync(path.join(d, 'b'), path.join(d, 'a/vendor/b-link'));
    const roots = { a: path.join(d, 'a'), b: path.join(d, 'b') }, real = Object.fromEntries(Object.entries(roots).map(([k, v]) => [k, fs.realpathSync(v)]));
    const m = measure(roots);
    for (const k of ['a', 'b']) assert.equal(treeSha256(hostTree(roots[k], real)), m[k].tree_sha256, k);
    // container-only absolute link (dangling on the host) is resolved by explicit declaration, never silently skipped
    fs.symlinkSync('/framework', path.join(d, 'a/vendor/fw'));
    assert.throws(() => hostTree(roots.a, real), /ENOENT|declared repository root/);
    const withDecl = hostTree(roots.a, real, { '/framework': 'b' });
    assert.deepEqual(withDecl['vendor/fw'], { repository_ref: 'b' });
    fs.unlinkSync(path.join(d, 'a/vendor/fw'));
    fs.symlinkSync(os.tmpdir(), path.join(d, 'a/escape'));
    assert.throws(() => hostTree(roots.a, real), /declared repository root/);
});

test('provisioning derives the identity from a reviewed spec only: an absent spec blocks and writes no record; a throwaway reviewed repo provisions a private synthetic record', async (t) => {
    const { execFileSync } = await import('node:child_process'); const crypto = await import('node:crypto');
    const { provisionTrustedIdentity } = await import('../isolated/promotion-trusted-identity.mjs');
    const d = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'prov-')));
    t.after(() => fs.rmSync(d, { recursive: true, force: true }));
    const env0 = { PATH: process.env.PATH, GIT_CONFIG_NOSYSTEM: '1', GIT_CONFIG_GLOBAL: '/dev/null', GIT_AUTHOR_NAME: 'f', GIT_AUTHOR_EMAIL: 'f@example.invalid', GIT_COMMITTER_NAME: 'f', GIT_COMMITTER_EMAIL: 'f@example.invalid' };
    const git = (...a) => execFileSync('git', a, { cwd: path.join(d, 'repo'), env: env0, encoding: 'utf8' }).trim();
    const control = path.join(d, 'control'); fs.mkdirSync(control); fs.mkdirSync(path.join(d, 'work'));
    assert.throws(() => provisionTrustedIdentity({ root: d, env: { PHASE9_JOB: 'job-x' }, control }), /reviewed-identity-spec-required/);
    assert.equal(fs.existsSync(path.join(control, 'expected-identity.json')), false);
    fs.mkdirSync(path.join(d, 'repo')); git('init', '-q', '-b', 'main'); fs.writeFileSync(path.join(d, 'repo/a.php'), '<?php // 1\n'); git('add', '-A'); git('commit', '-q', '-m', 'base'); const base = git('rev-parse', 'HEAD');
    fs.writeFileSync(path.join(d, 'repo/a.php'), '<?php // 2\n'); git('add', '-A'); git('commit', '-q', '-m', 'r'); const tree = git('rev-parse', 'HEAD^{tree}');
    const patch = path.join(d, 'p.patch'); fs.writeFileSync(patch, execFileSync('git', ['diff', '--binary', base, 'HEAD'], { cwd: path.join(d, 'repo'), env: env0 }));
    const spec = path.join(d, 'work/reviewed-identity-spec.json');
    fs.writeFileSync(spec, JSON.stringify({ version: 1, synthetic_only: true, repositories: ['framework', 'plugin', 'parent', 'child'].map(repository => ({ repository, git_dir: path.join(d, 'repo/.git'), base_commit: base, patch_file: patch, patch_sha256: crypto.createHash('sha256').update(fs.readFileSync(patch)).digest('hex'), expected_tree: tree })) }), { mode: 0o600 });
    const p = provisionTrustedIdentity({ root: d, env: { PHASE9_JOB: 'job-x' }, control });
    assert.equal(p.record.synthetic_only, true); assert.equal(p.record.job, 'job-x');
    assert.equal(fs.statSync(path.join(control, 'expected-identity.json')).mode & 0o077, 0);
    assert.deepEqual(JSON.parse(fs.readFileSync(path.join(control, 'expected-identity.json'), 'utf8')), p.record);
});

test('verified scope is framework+plugin+parent+child: the native fixture measures exactly those roots and a spec that adds or drops one is refused', async (t) => {
    const { VERIFIED_SCOPE, provisionTrustedIdentity } = await import('../isolated/promotion-trusted-identity.mjs');
    const php = fs.readFileSync(path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../isolated/promotion-fixture.php'), 'utf8');
    const roots = [...(/'code_roots'=>\[([^\]]*?)\],/.exec(php)[1].matchAll(/'([a-z-]+)'=>/g))].map(m => m[1]);
    assert.deepEqual(roots.sort(), [...VERIFIED_SCOPE].sort());
    const d = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'scope-'))); t.after(() => fs.rmSync(d, { recursive: true, force: true }));
    fs.mkdirSync(path.join(d, 'work')); fs.mkdirSync(path.join(d, 'control'));
    for (const repos of [['framework'], ['framework', 'plugin', 'parent'], ['framework', 'plugin', 'parent', 'child', 'extra']]) {
        fs.writeFileSync(path.join(d, 'work/reviewed-identity-spec.json'), JSON.stringify({ version: 1, synthetic_only: true, repositories: repos.map(repository => ({ repository })) }), { mode: 0o600 });
        assert.throws(() => provisionTrustedIdentity({ root: d, env: { PHASE9_JOB: 'j' }, control: path.join(d, 'control') }), /reviewed-spec-scope-mismatch/);
    }
});
