<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1). */

use TimberlandAIPageBuilder\PatternLibrary;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function rest(string $route, array $q = []): WP_REST_Response {
    $r = new WP_REST_Request('GET', '/taipb/v1' . $route);
    foreach ($q as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
$u = wp_generate_password(6, false);
$para = '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->';
$synced = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => "Zeta hero $u", 'post_content' => $para . '<!-- wp:acme/missing-block /-->']);
$unsynced = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => "Alpha card $u", 'post_content' => $para]);
update_post_meta($unsynced, 'wp_pattern_sync_status', 'unsynced');
$draft = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'draft', 'post_title' => "Draft pattern $u", 'post_content' => $para]);
wp_set_object_terms($synced, ["cat-$u"], 'wp_pattern_category');
$ref = '<!-- wp:block {"ref":' . $synced . '} /-->';
$pageA = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => "Uses A $u", 'post_content' => $ref]);
$pageB = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => "Uses B $u", 'post_content' => '<!-- wp:group --><div class="wp-block-group">' . $ref . '</div><!-- /wp:group -->']);
$nested = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => "Nests it $u", 'post_content' => $ref]);
$near = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => "Near miss $u", 'post_content' => '<!-- wp:block {"ref":' . $synced . '9} /-->']);
$quoted = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => "Quoted $u", 'post_content' => '<!-- wp:paragraph --><p>wp:block {"ref":' . $synced . '} is how it looks</p><!-- /wp:paragraph -->']);
register_block_pattern("taipb-test/hero-$u", ['title' => "Registered hero $u", 'description' => 'From code', 'categories' => ['featured'], 'keywords' => ["kw$u"], 'content' => $para . '<!-- wp:acme/missing-block /-->']);

$all = PatternLibrary::search(['per_page' => 50, 'search' => $u]);
$by = [];
foreach ($all['patterns'] as $p) { $by[$p['id']] = $p; }
ok(isset($by[(string) $synced], $by[(string) $unsynced], $by["taipb-test/hero-$u"]) && !isset($by[(string) $draft]), 'saved (synced, unsynced) and registered patterns are found; an unpublished one is not');
ok($by[(string) $synced]['source'] === 'synced' && $by[(string) $unsynced]['source'] === 'unsynced' && $by["taipb-test/hero-$u"]['source'] === 'registered', 'each is labelled with its own source');
ok(str_contains($by[(string) $synced]['behaviour'], 'every page') && str_contains($by[(string) $unsynced]['behaviour'], 'copies') && str_contains($by["taipb-test/hero-$u"]['behaviour'], 'code'), 'the consequence of inserting each kind is stated');
$ids = array_column($all['patterns'], 'id');
ok(array_search((string) $unsynced, $ids, true) < array_search((string) $synced, $ids, true) && array_search((string) $synced, $ids, true) < array_search("taipb-test/hero-$u", $ids, true), 'saved patterns (by title) come before registered ones, in a fixed order');
ok(array_column(PatternLibrary::search(['source' => 'synced', 'search' => $u])['patterns'], 'id') === [(string) $nested, (string) $synced], 'source=synced excludes unsynced and registered (the nesting pattern is synced too)');
ok(array_column(PatternLibrary::search(['source' => 'unsynced', 'search' => $u])['patterns'], 'id') === [(string) $unsynced], 'source=unsynced finds only the unsynced one');
ok(array_column(PatternLibrary::search(['source' => 'registered', 'search' => "kw$u"])['patterns'], 'id') === ["taipb-test/hero-$u"], 'registered patterns are searched by keyword');
ok(array_column(PatternLibrary::search(['category' => "cat-$u"])['patterns'], 'id') === [(string) $synced], 'category filter works for saved patterns');
$p1 = PatternLibrary::search(['search' => $u, 'per_page' => 2, 'page' => 1]);
$p2 = PatternLibrary::search(['search' => $u, 'per_page' => 2, 'page' => 2]);
ok($p1['total'] === $all['total'] && count($p1['patterns']) === 2 && $p1['has_more'] === true && !array_intersect(array_column($p1['patterns'], 'id'), array_column($p2['patterns'], 'id')), 'pages do not overlap and report the real total');
ok(count(array_merge($p1['patterns'], $p2['patterns'])) === $all['total'], 'the pages together are the whole list');
ok(in_array('acme/missing-block', $by[(string) $synced]['unavailable_blocks'], true) && $by[(string) $unsynced]['unavailable_blocks'] === [], 'blocks that are not registered on this site are reported');

$one = PatternLibrary::get('synced', (string) $synced);
ok($one !== null && str_contains($one['content'], 'wp:paragraph') && $one['content_truncated'] === false, 'reading a pattern returns its markup');
$use = $one['usage'];
ok($use['count'] === 3 && $use['complete'] === true, 'usage counts the page, the draft page and the pattern that nests it: ' . $use['count']);
$usedIds = array_column($use['listed'], 'id');
ok(in_array($pageA, $usedIds, true) && in_array($pageB, $usedIds, true) && in_array($nested, $usedIds, true) && !in_array($near, $usedIds, true) && !in_array($quoted, $usedIds, true), 'a longer id with the same prefix and quoted text are not counted');
ok(count($use['not_scanned']) >= 4 && str_contains($use['scanned'], 'Post content'), 'what was and was not scanned is stated');
ok(!isset(PatternLibrary::get('unsynced', (string) $unsynced)['usage']), 'an unsynced pattern has no shared usage');
ok(PatternLibrary::get('unsynced', (string) $synced) === null && PatternLibrary::get('synced', (string) $draft) === null && PatternLibrary::get('synced', 'abc') === null, 'asking for the wrong kind, a draft or a bad id finds nothing');
$reg = PatternLibrary::get('registered', "taipb-test/hero-$u");
ok($reg !== null && $reg['id'] === "taipb-test/hero-$u" && $reg['sync_status'] === 'not applicable' && !isset($reg['usage']), 'a registered pattern is read by its name, slashes included');
$wpdb->update($wpdb->posts, ['post_content' => str_repeat('x', PatternLibrary::MAX_CONTENT_CHARS + 10)], ['ID' => $unsynced]);
clean_post_cache($unsynced);
ok(PatternLibrary::get('unsynced', (string) $unsynced)['content_truncated'] === true, 'very long markup is cut and says so');

// Content the reader may not see is not listed; its existence is flagged, not described.
$ed = wp_insert_user(['user_login' => 'ped-' . $u, 'user_pass' => wp_generate_password(), 'role' => 'editor']);
wp_set_current_user($ed);
$deny = function ($caps, $cap, $user, $args) use ($pageB) { return ($cap === 'read_post' && (int) ($args[0] ?? 0) === $pageB) ? ['do_not_allow'] : $caps; };
add_filter('map_meta_cap', $deny, 10, 4);
$hidden = PatternLibrary::get('synced', (string) $synced)['usage'];
ok($hidden['count'] === 2 && $hidden['other_uses_hidden'] === true && !in_array($pageB, array_column($hidden['listed'], 'id'), true), 'a use the reader cannot see is not described, only flagged');
remove_filter('map_meta_cap', $deny, 10);

// A saved pattern the reader may not read must not shift pages, repeat registered rows or inflate the total.
$denyId = $unsynced;
$denyPat = function ($caps, $cap, $user, $args) use ($denyId) { return ($cap === 'read_post' && (int) ($args[0] ?? 0) === $denyId) ? ['do_not_allow'] : $caps; };
add_filter('map_meta_cap', $denyPat, 10, 4);
$walk = []; $total = null;
for ($pg = 1; $pg <= 5; ++$pg) {
    $r = PatternLibrary::search(['search' => $u, 'per_page' => 1, 'page' => $pg]);
    $total = $r['total'];
    foreach ($r['patterns'] as $row) { $walk[] = $row['source'] . ':' . $row['id']; }
    if (!$r['has_more']) { break; }
}
ok($total === 3 && count($walk) === 3 && count(array_unique($walk)) === 3 && !in_array('unsynced:' . $unsynced, $walk, true) && end($walk) === "registered:taipb-test/hero-$u", 'with an unreadable saved pattern the pages still tile the list exactly, total excludes it, registered rows stay last');
remove_filter('map_meta_cap', $denyPat, 10);
// Other valid spellings of a reference are found.
wp_set_current_user(1);
$variants = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => "Variants $u", 'post_content' => '<!-- wp:core/block {"ref":' . $synced . '} /--><!-- wp:block {"ref":"' . $synced . '"} /--><!-- wp:block {"metadata":{"name":"x"},"ref":' . $synced . '} /-->']);
ok(PatternLibrary::get('synced', (string) $synced)['usage']['count'] === 4 && in_array($variants, array_column(PatternLibrary::get('synced', (string) $synced)['usage']['listed'], 'id'), true), 'core/-prefixed, string and attribute-first references are counted');
wp_delete_post($variants, true);
// More candidates than the scan limit: it says it stopped.
$bulk = [];
for ($i = 0; $i < 205; ++$i) { $bulk[] = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => "Bulk $i $u", 'post_content' => $ref]); }
$big = PatternLibrary::get('synced', (string) $synced)['usage'];
ok($big['complete'] === false && $big['count'] > 190 && $big['count'] <= 200 && str_contains(implode(' ', $big['not_scanned']), 'beyond the first 200'), 'past the scan limit the usage says it is incomplete');
foreach ($bulk as $id) { wp_delete_post($id, true); }
register_block_pattern("taipb-test/hidden-$u", ['title' => "Hidden $u", 'content' => $para, 'inserter' => false]);
ok(PatternLibrary::get('registered', "taipb-test/hidden-$u")['inserter'] === false, 'a registered pattern hidden from the inserter says so');
unregister_block_pattern("taipb-test/hidden-$u");
ok(in_array(sanitize_title("cat-$u"), PatternLibrary::get('synced', (string) $synced)['category_slugs'], true), 'saved patterns also return category slugs, the form the filter takes');

// REST (as the editor).
$r = rest('/patterns', ['search' => $u]);
ok($r->get_status() === 200 && ($r->get_headers()['Cache-Control'] ?? '') === 'private, no-store' && $r->get_data()['total'] === 4, 'REST list (no-store)');
ok(rest('/patterns', ['per_page' => 51])->get_status() === 400 && rest('/patterns', ['source' => 'nope'])->get_status() === 400, 'REST arguments are bounded');
$item = rest('/patterns/item', ['source' => 'registered', 'id' => "taipb-test/hero-$u"]);
ok($item->get_status() === 200 && $item->get_data()['title'] === "Registered hero $u", 'REST item by source and id');
ok(rest('/patterns/item', ['source' => 'synced', 'id' => (string) $draft])->get_status() === 404, 'REST item: not found');
$sub = wp_insert_user(['user_login' => 'psub-' . $u, 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
wp_set_current_user($sub);
ok(rest('/patterns')->get_status() === 403, 'a subscriber is refused');
wp_set_current_user(1);

unregister_block_pattern("taipb-test/hero-$u");
foreach ([$synced, $unsynced, $draft, $pageA, $pageB, $nested, $near, $quoted] as $id) { wp_delete_post($id, true); }
wp_delete_user($ed); wp_delete_user($sub);
echo "ALL OK\n";
