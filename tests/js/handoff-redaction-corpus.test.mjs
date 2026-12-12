import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { sanitizeText } from '../../src/utils/developmentHandoff.mjs';

// R8: exact expected output and absence of every synthetic secret, from the corpus shared with the PHP mirror.
const corpus = JSON.parse(readFileSync(new URL('../fixtures/handoff-redaction-corpus.json', import.meta.url), 'utf8')).cases;

test('the corpus is non-trivial and ids are unique', () => {
    assert.ok(corpus.length >= 25);
    assert.equal(new Set(corpus.map((c) => c.id)).size, corpus.length);
});
for (const c of corpus) {
    test(`redaction corpus: ${c.id}`, () => {
        const out = sanitizeText(c.input);
        assert.equal(out, c.expected);
        for (const secret of c.secrets) assert.ok(!out.includes(secret), `residual secret ${JSON.stringify(secret)} in ${JSON.stringify(out)}`);
        assert.equal(sanitizeText(out), out, 'sanitising is idempotent');
    });
}
