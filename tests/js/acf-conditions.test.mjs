import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadAcf, evaluate, ACF_INPUT_SHA256 } from './acf-condition-oracle.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const FIXTURE = path.resolve(here, '../Fixture/acf-conditions.json');

// Native (PHP/JSON) value -> the value jQuery/ACF .val() would hand the match() function.
// Assumptions (documented, not vendor-derived): single inputs yield strings, multi selections arrays of strings,
// true_false yields 1/0 (vendor getValue), null/absent yields '' (or [] for array types).
const ARRAY_TYPES = new Set(['checkbox']);
const project = (type, native, multiple = false) => {
    if (type === 'true_false') return native ? 1 : 0;
    if (Array.isArray(native)) return native.map((v) => (type === 'relationship' && Number.isInteger(native[0]) ? v : String(v)));
    if (native === null || native === undefined) return (ARRAY_TYPES.has(type) || multiple) ? [] : '';
    if (typeof native === 'boolean') return native ? '1' : '0';
    return String(native);
};

const TYPES = ['text', 'number', 'select', 'checkbox', 'radio', 'true_false', 'image', 'relationship', 'taxonomy', 'post_object', 'user', 'page_link'];
const RELATION = ['relationship', 'taxonomy', 'post_object', 'user', 'page_link'];
const OPS = ['==', '!=', '!==', '>', '<', '==empty', '!=empty', '==contains', '!=contains', '>=', '<=', '==pattern'];
const RULES = ['', '0', '1', '5', '5px', 'a', 'A', '0x10'];
const SCALARS = [null, '', '0', '1', '1.0', '5', '10', 'a', 'ab', 0, 5, false];
const ARRAYS = [[], ['a'], ['a', 'b'], ['1'], ['1.0'], ['1', '1'], ['5'], ['a', 'b', 'c', 'd', 'e', 'f']];

export function buildCorpus(acf) {
    const cases = [];
    for (const type of TYPES) for (const operator of OPS) for (const rule of RULES) {
        const natives = RELATION.includes(type) ? [null, [], [5], [5, 7], [1, 2, 3, 4, 5, 6], '5'] : ['checkbox'].includes(type) ? ARRAYS : (['select'].includes(type) ? [...SCALARS, ...ARRAYS] : (type === 'true_false' ? [true, false, null] : SCALARS));
        for (const native of natives) {
            const dom = project(type, native);
            const { conditionType, result } = evaluate(acf, type, operator, rule, dom);
            cases.push({ type, operator, rule, native, conditionType, expected: result });
        }
    }
    return cases;
}

test('the oracle is the installed ACF 6.8.10 bundle, byte for byte', () => {
    const { sha } = loadAcf();
    assert.equal(sha, ACF_INPUT_SHA256);
});

test('oracle sanity: the reviewed divergences come out of the vendor JS, not out of a model of it', () => {
    const { acf } = loadAcf();
    assert.equal(evaluate(acf, 'select', '<', '5', ['a', 'b']).result, true, 'selection-less-than uses array length');
    assert.equal(evaluate(acf, 'select', '>', '1', ['a', 'b']).result, true, 'selection-greater-than uses array length');
    assert.equal(evaluate(acf, 'number', '<', '5', '').conditionType, 'lessThan');
    assert.equal(evaluate(acf, 'text', '==contains', 'B', 'abc').result, false, 'contains is case-sensitive');
    assert.equal(evaluate(acf, 'text', '==contains', 'b', 'abc').result, true);
});

test('committed fixture equals a fresh run of the vendor evaluator over the corpus', () => {
    const { acf } = loadAcf();
    const fresh = { acf_version: '6.8.10', acf_input_sha256: ACF_INPUT_SHA256, generated_by: 'plugin/tests/js/acf-conditions.test.mjs (UPDATE_ACF_FIXTURE=1 to regenerate)', cases: buildCorpus(acf) };
    if (process.env.UPDATE_ACF_FIXTURE === '1') writeFileSync(FIXTURE, JSON.stringify(fresh) + '\n');
    assert.deepEqual(JSON.parse(readFileSync(FIXTURE, 'utf8')), JSON.parse(JSON.stringify(fresh)));
});
