import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
const { assertArchiveIdentities } = createRequire(import.meta.url)('../isolated/layout-archive-assertions.cjs');
const seeded = [{ post_id: 15, title: 'Generated mode 1', permalink: 'http://x.test/?acceptance-book=book-one' }, { post_id: 16, title: 'Generated mode 2', permalink: 'http://x.test/?acceptance-book=book-two' }];
const observed = [{ post_id: 15, title: 'Generated mode 1', hrefs: ['http://127.0.0.1:8080/?acceptance-book=book-one'] }, { post_id: 16, title: 'Generated mode 2', hrefs: ['http://127.0.0.1:8080/?acceptance-book=book-two'] }];
const clone = (v) => structuredClone(v);
test('the actual seeded two-post archive passes', () => assert.deepEqual(assertArchiveIdentities(seeded, observed), ['/?acceptance-book=book-one', '/?acceptance-book=book-two']));
test('negative controls fail for their intended reason', () => {
    assert.throws(() => assertArchiveIdentities(seeded.slice(0, 1), observed.slice(0, 1)), /at least two seeded/);
    const dupIdSeed = clone(seeded); dupIdSeed[1].post_id = 15; assert.throws(() => assertArchiveIdentities(dupIdSeed, observed), /seeded post IDs are not distinct/);
    const dupHrefSeed = clone(seeded); dupHrefSeed[1].permalink = seeded[0].permalink; assert.throws(() => assertArchiveIdentities(dupHrefSeed, observed), /permalinks are not distinct/);
    const dupCard = clone(observed); dupCard[1].post_id = 15; assert.throws(() => assertArchiveIdentities(seeded, dupCard), /card IDs are not distinct/);
    const sameHref = clone(observed); sameHref[1].hrefs = sameHref[0].hrefs; assert.throws(() => assertArchiveIdentities(seeded, sameHref), /does not link to its own permalink/);
    const crossLink = clone(observed); crossLink[1].hrefs.push(observed[0].hrefs[0]); assert.throws(() => assertArchiveIdentities(seeded, crossLink), /also links to another seeded post/);
    const wrongTitle = clone(observed); wrongTitle[0].title = 'Other'; assert.throws(() => assertArchiveIdentities(seeded, wrongTitle), /wrong title/);
    assert.throws(() => assertArchiveIdentities(seeded, observed.slice(0, 1)), /rendered 1 archive cards/);
    const noPermalink = clone(seeded); delete noPermalink[0].permalink; assert.throws(() => assertArchiveIdentities(noPermalink, observed), /no recorded permalink/);
});
