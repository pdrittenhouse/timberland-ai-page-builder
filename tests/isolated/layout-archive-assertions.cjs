'use strict';
/**
 * Pure assertion over what the native archive actually rendered, extracted from layout-browser.cjs so it can be
 * unit-tested with a duplicate-ID / duplicate-href negative control (tests/js/layout-archive.test.mjs).
 *
 * seeded:   [{post_id,title,permalink}]            what layout-fixture.php really created (get_permalink)
 * observed: [{post_id,title,hrefs:[string]}]       what the browser found in each archive card (#tease-<ID>)
 * Returns the list of matched hrefs. Throws on any violation.
 */
const key = (href) => { const u = new URL(href, 'http://origin.invalid'); return u.pathname + u.search; };
function assertArchiveIdentities(seeded, observed) {
    const fail = (m) => { throw new Error('Archive identity check failed: ' + m); };
    if (!Array.isArray(seeded) || seeded.length < 2) fail('at least two seeded archive posts are required, got ' + (seeded && seeded.length));
    if (new Set(seeded.map((s) => s.post_id)).size !== seeded.length) fail('seeded post IDs are not distinct');
    if (new Set(seeded.map((s) => s.title)).size !== seeded.length) fail('seeded titles are not distinct');
    if (seeded.some((s) => typeof s.permalink !== 'string' || !s.permalink)) fail('a seeded post has no recorded permalink');
    const expectedKeys = seeded.map((s) => key(s.permalink));
    if (new Set(expectedKeys).size !== seeded.length) fail('seeded permalinks are not distinct');
    if (!Array.isArray(observed) || observed.length !== seeded.length) fail('rendered ' + (observed && observed.length) + ' archive cards for ' + seeded.length + ' seeded posts');
    if (new Set(observed.map((o) => o.post_id)).size !== observed.length) fail('rendered archive card IDs are not distinct');
    const matched = [];
    for (const s of seeded) {
        const o = observed.find((x) => x.post_id === s.post_id);
        if (!o) fail('no card rendered for seeded post ' + s.post_id);
        if (o.title !== s.title) fail('card ' + s.post_id + ' shows the wrong title');
        const own = o.hrefs.map(key);
        if (!own.includes(key(s.permalink))) fail('card ' + s.post_id + ' does not link to its own permalink');
        const foreign = expectedKeys.filter((k) => k !== key(s.permalink) && own.includes(k));
        if (foreign.length) fail('card ' + s.post_id + ' also links to another seeded post');
        matched.push(key(s.permalink));
    }
    if (new Set(matched).size !== matched.length) fail('matched hrefs are not distinct');
    return matched;
}
module.exports = { assertArchiveIdentities };
