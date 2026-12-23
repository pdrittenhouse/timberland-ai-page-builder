<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1). */

use TimberlandAIPageBuilder\BlockLibrary;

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
$manifest = TimberlandAIPageBuilder\Plugin::get_manifest_store()->get();
$names = array_keys($manifest['blocks']);

$all = BlockLibrary::search(['per_page' => 50]);
ok($all['total'] === count($names) && count($all['blocks']) === min(50, count($names)), 'every block in the runtime catalogue is listed (' . $all['total'] . ')');
$walk = []; for ($p = 1; ; ++$p) { $r = BlockLibrary::search(['per_page' => 7, 'page' => $p]); foreach ($r['blocks'] as $b) { $walk[] = $b['name']; } if (!$r['has_more']) { break; } }
ok(count($walk) === count($names) && count(array_unique($walk)) === count($names), 'pages tile the whole catalogue exactly once');
$card = array_values(array_filter(BlockLibrary::search(['search' => 'card', 'per_page' => 50])['blocks'], fn($b) => $b['name'] === 'acf/card'))[0] ?? null;
ok($card !== null && $card['title'] === 'Card' && $card['field_count'] > 0 && $card['is_container'] === true, 'search finds a block by name/keyword with its basics');
ok(isset($card['provenance']['tier']) && $card['provenance']['tier'] !== '' && !str_contains(json_encode($card, JSON_UNESCAPED_SLASHES), rtrim(ABSPATH, '/')) && !str_contains(json_encode($card, JSON_UNESCAPED_SLASHES), WP_CONTENT_DIR) && !str_contains(json_encode($card, JSON_UNESCAPED_SLASHES), '/Users/'), 'provenance names a tier and leaks no filesystem path');
$prov = BlockLibrary::provenance('acf/card');
ok($prov['registered_in'] === 'framework' && $prov['tier'] === 'plugin' && $prov['overridden'] === true, 'acf/card is registered by the framework and overridden by the extended plugin on this fixture');
ok(BlockLibrary::provenance('x/none')['overridden'] === false, 'an unknown block is never reported as overriding');
$childDir = get_stylesheet_directory() . '/src/templates/blocks/card';
ok(get_stylesheet() !== get_template(), 'the fixture runs a child theme');
wp_mkdir_p($childDir);
file_put_contents($childDir . '/card.twig', '<div class="child-card"></div>');
$child = BlockLibrary::provenance('acf/card');
unlink($childDir . '/card.twig');
@rmdir($childDir); @rmdir(dirname($childDir)); @rmdir(dirname($childDir, 2));
ok($child['tier'] === 'child' && $child['id'] === get_stylesheet() && $child['overridden'] === true && $child['registered_in'] === 'framework', 'a child-theme template wins over the extended plugin and is reported as the child tier');
ok(BlockLibrary::provenance('acf/card')['tier'] === 'plugin', 'removing the child template returns the block to the plugin tier');
ok(array_column(BlockLibrary::search(['category' => $card['category'], 'per_page' => 50])['blocks'], 'category') === array_fill(0, BlockLibrary::search(['category' => $card['category'], 'per_page' => 50])['total'], $card['category']), 'category filter');
ok(in_array($card['category'], $all['categories'], true), 'categories are offered for filtering');

// Placement: pick a block with a parent rule and a container that allows it.
$child = null; foreach ($manifest['blocks'] as $n => $b) { if (!empty($b['parent'])) { $child = $n; break; } }
if ($child !== null) {
    $parents = (array) $manifest['blocks'][$child]['parent']; $parent = is_array($parents) ? (string) $parents[0] : (string) $parents;
    $in = array_column(BlockLibrary::search(['parent' => $parent, 'per_page' => 50])['blocks'], 'placeable', 'name');
    $top = array_column(BlockLibrary::search(['ancestors' => ['x/none'], 'per_page' => 50])['blocks'], 'placeable', 'name');
    ok($in[$child] === true && $top[$child] === false, 'a child block is placeable inside its required parent and not elsewhere');
    $d = BlockLibrary::get($child, ['parent' => 'acf/not-its-parent']);
    ok($d['placement']['at_position'] !== [] && $d['placement']['parent'] !== [], 'detail reports the violation and the rule');
} else { echo "SKIP no block with a parent rule\n"; }
ok(array_filter(BlockLibrary::search(['per_page' => 50])['blocks'], fn($b) => $b['placeable'] !== null) === [], 'placement is not claimed when no position is given');

// Post rule: the editor's allowed-block filter decides.
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Lib page']);
add_filter('allowed_block_types_all', fn($a, $ctx) => ['acf/card'], 10, 2);
$rows = array_column(BlockLibrary::search(['post_id' => $page, 'per_page' => 50])['blocks'], 'allowed_in_post', 'name');
ok($rows['acf/card'] === true && count(array_filter($rows)) === 1, 'blocks the post cannot use are marked by the editor filter');
remove_all_filters('allowed_block_types_all');
add_filter('allowed_block_types_all', '__return_false');
ok(array_unique(array_column(BlockLibrary::search(['post_id' => $page, 'per_page' => 50])['blocks'], 'allowed_in_post')) === [false], 'a filter that allows nothing marks every block not allowed (not "unknown")');
remove_all_filters('allowed_block_types_all');
ok(array_unique(array_column(BlockLibrary::search(['post_id' => $page, 'per_page' => 50])['blocks'], 'allowed_in_post')) === [true], 'no restriction marks every block allowed');
$ed = wp_insert_user(['user_login' => 'bed-' . wp_generate_password(5, false), 'user_pass' => wp_generate_password(), 'role' => 'author']);
wp_set_current_user($ed);
ok(array_unique(array_column(BlockLibrary::search(['post_id' => $page, 'per_page' => 50])['blocks'], 'allowed_in_post')) === [null], 'a post the user cannot edit is not evaluated and reveals nothing');
wp_set_current_user(1); wp_delete_user($ed);
wp_delete_post($page, true);

$d = BlockLibrary::get('acf/card');
ok($d !== null && $d['usage_notes'] !== '' && $d['preview']['available'] === false && str_contains($d['preview']['reason'], 'safe') && $d['supports'] !== [], 'detail carries guidance and says plainly that no preview exists');
ok(BlockLibrary::get('acf/nope') === null, 'an unknown block is not found');

// Overrides: a child-theme template is reported as the winning tier.
$over = array_filter(array_map(fn($n) => ['n' => $n] + BlockLibrary::provenance($n), $names), fn($p) => $p['overridden']);
ok(array_filter($over, fn($p) => $p['registered_in'] === $p['tier'] && $p['id'] === '') === [], 'an overridden block was registered in a different tier than the one that now supplies it');
$ov = BlockLibrary::provenance('acf/card');
ok(is_bool($ov['overridden']) && $ov['registered_in'] !== '', 'provenance reports where a block was registered and whether another tier overrides it');

$r = rest('/blocks/library', ['search' => 'card']);
ok($r->get_status() === 200 && ($r->get_headers()['Cache-Control'] ?? '') === 'private, no-store' && $r->get_data()['total'] >= 1, 'REST list');
ok(rest('/blocks/library', ['per_page' => 51])->get_status() === 400, 'REST bounds');
ok(rest('/blocks/library/item', ['name' => 'acf/card'])->get_status() === 200 && rest('/blocks/library/item', ['name' => 'acf/nope'])->get_status() === 404, 'REST item');
$sub = wp_insert_user(['user_login' => 'bsub-' . wp_generate_password(5, false), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
wp_set_current_user($sub);
ok(rest('/blocks/library')->get_status() === 403, 'a subscriber is refused');
wp_set_current_user(1); wp_delete_user($sub);
echo "ALL OK\n";
