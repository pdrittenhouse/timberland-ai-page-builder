import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { sha256Plain } from '../../src/conversation/sha256.js';

test('the plain SHA-256 matches node for empty, short, block-boundary and multibyte input', () => {
    const encoder = new TextEncoder();
    for (const text of ['', 'abc', 'a'.repeat(55), 'a'.repeat(56), 'a'.repeat(64), 'a'.repeat(1000), '菊 <!-- wp:paragraph -->\n']) {
        assert.equal(sha256Plain(encoder.encode(text)), createHash('sha256').update(text).digest('hex'), JSON.stringify(text.slice(0, 20)));
    }
});
