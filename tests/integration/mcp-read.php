<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1). Read-only MCP routes. */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRuntime;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function call(string $method, string $route, array $params = []): WP_REST_Response {
    $r = new WP_REST_Request($method, '/taipb/v1' . $route);
    foreach ($params as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
$GLOBALS['wp_rest_server'] = null;
$admin = get_current_user_id();
$mk = fn(string $l, string $role): int => wp_insert_user(['user_login' => $l, 'user_pass' => wp_generate_password(20), 'user_email' => $l . '@example.test', 'role' => $role]);
$ed = $mk('mcpr_editor', 'editor'); $contrib = $mk('mcpr_contrib', 'contributor');
wp_set_current_user($admin);
McpRuntime::setEnabled(true, $admin);
wp_set_current_user($ed); McpAccess::request($ed);
wp_set_current_user($admin); McpAccess::decide($ed, true, '', $admin);
wp_set_current_user($ed);
$made = McpAccess::createConnection($ed);
McpGate::forgetCredential(); wp_set_current_user(0);
add_filter('application_password_is_api_request', '__return_true');
wp_authenticate_application_password(null, 'mcpr_editor', $made['secret']);
wp_set_current_user($ed);

$routes = [['GET', '/mcp/site'], ['GET', '/mcp/pages'], ['GET', '/mcp/pages/1'], ['GET', '/mcp/blocks'], ['GET', '/mcp/blocks/item'], ['GET', '/mcp/blocks/fields'], ['GET', '/mcp/patterns'], ['GET', '/mcp/patterns/item'], ['GET', '/mcp/media'], ['POST', '/mcp/figma/inspect'], ['POST', '/mcp/validate']];

// Every route sits behind the gate.
foreach ([[$admin, 'administrator not approved'], [0, 'signed out']] as [$who, $label]) {
    wp_set_current_user($who); McpGate::forgetCredential();
    foreach ($routes as [$m, $r]) {
        $s = call($m, $r, ['markup' => 'x', 'url' => 'x', 'name' => 'x', 'block' => 'x', 'source' => 'synced', 'id' => '1'])->get_status();
        ok(in_array($s, [401, 403], true), "$r refused for $label ($s)");
    }
}
wp_set_current_user($ed); McpGate::forgetCredential();
add_filter('application_password_is_api_request', '__return_true');
$redo = function () use ($made, $ed) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'mcpr_editor', $made['secret']); wp_set_current_user($ed); };
$redo();
$r = call('GET', '/mcp/site'); ok($r->get_status() === 200 && $r->get_data()['writes'] === false, 'site info says writes are off');
ok(str_contains(json_encode($r->get_data()), 'not_run') && !empty($r->get_data()['not_run']), 'site info lists what did not run');
ok(str_contains(strtolower((string) $r->get_headers()['Cache-Control']), 'no-store'), 'responses are no-store');
ok(!str_contains(json_encode($r->get_data()), defined('TAIPB_FIGMA_TOKEN') ? (string) TAIPB_FIGMA_TOKEN : 'figd_'), 'site info carries no token');

// Pages.
$own = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Mine', 'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', 'post_author' => $ed]);
$others = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Public', 'post_content' => 'x', 'post_author' => $admin]);
$priv = wp_insert_post(['post_type' => 'page', 'post_status' => 'private', 'post_title' => 'Secret', 'post_content' => 'private body', 'post_author' => $admin]);
$big = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Big', 'post_content' => str_repeat('a', 70000), 'post_author' => $ed]);
$list = call('GET', '/mcp/pages', ['per_page' => 20])->get_data();
ok(count($list['pages']) >= 2 && isset($list['pages'][0]['fingerprint']), 'pages list with fingerprints');
$p = call('GET', '/mcp/pages/' . $own); ok($p->get_status() === 200 && str_contains($p->get_data()['content'], 'Hello') && $p->get_data()['content_truncated'] === false, 'an editable page reads');
$fp = $p->get_data()['fingerprint'];
wp_update_post(['ID' => $own, 'post_content' => 'changed']);
ok(call('GET', '/mcp/pages/' . $own)->get_data()['fingerprint'] !== $fp, 'the fingerprint changes when the page changes');
$b = call('GET', '/mcp/pages/' . $big)->get_data(); ok($b['content_truncated'] === true && mb_strlen($b['content']) === 60000 && $b['content_chars'] === 70000, 'long content is capped and says so');
update_post_meta($own, '_edit_lock', time() . ':' . $admin);
ok(call('GET', '/mcp/pages/' . $own)->get_data()['locked_by_someone_else'] === true, 'a page another person is editing says so (works outside wp-admin)');
update_post_meta($own, '_edit_lock', time() . ':' . $ed);
ok(call('GET', '/mcp/pages/' . $own)->get_data()['locked_by_someone_else'] === false, 'your own lock is not reported');
ok(call('GET', '/mcp/pages/999999')->get_status() === 404, 'a missing page is 404');
ok(call('GET', '/mcp/pages/' . $others)->get_status() === 200, 'an editor can read a published page (they can edit pages)');
wp_set_current_user($contrib); McpGate::forgetCredential();
$contribMade = null;
wp_set_current_user($ed);
// The contributor is not eligible, so the gate stops them even with a stolen route knowledge.
wp_set_current_user($contrib); ok(in_array(call('GET', '/mcp/pages/' . $priv)->get_status(), [401, 403], true), 'an ineligible user is refused');
$redo();

// Blocks.
$bl = call('GET', '/mcp/blocks', ['per_page' => 5]); ok($bl->get_status() === 200 && is_array($bl->get_data()), 'blocks list');
ok(call('GET', '/mcp/blocks/fields', ['block' => 'nope/none'])->get_status() === 404, 'unknown block fields 404');
ok(call('GET', '/mcp/blocks/item', ['name' => 'nope/none'])->get_status() === 404, 'unknown block 404');
$first = $bl->get_data()['blocks'][0]['name'] ?? ($bl->get_data()['items'][0]['name'] ?? null);
if ($first) { ok(call('GET', '/mcp/blocks/item', ['name' => $first])->get_status() === 200, 'a listed block describes'); }

// Patterns.
$pl = call('GET', '/mcp/patterns'); ok($pl->get_status() === 200, 'patterns list');
ok(call('GET', '/mcp/patterns/item', ['source' => 'synced', 'id' => '99999999'])->get_status() === 404, 'a missing pattern 404s');

// Media: needs upload_files (editors have it).
$m = call('GET', '/mcp/media'); ok($m->get_status() === 200 && isset($m->get_data()['media']), 'media list');

// Validate does not save.
$before = (int) wp_count_posts('page')->draft;
$v = call('POST', '/mcp/validate', ['markup' => '<!-- wp:nope/none /-->']);
ok($v->get_status() === 200 && $v->get_data()['valid'] === false && $v->get_data()['saved'] === false, 'bad markup is reported invalid');
ok((int) wp_count_posts('page')->draft === $before, 'validating wrote nothing');
ok(call('POST', '/mcp/validate', ['markup' => '   '])->get_status() === 400, 'empty markup is a clear input error');

// Figma with no token configured or a non-figma link fails plainly and never leaks.
$f = call('POST', '/mcp/figma/inspect', ['url' => 'https://example.com/not-figma']);
ok($f->get_status() >= 400 && !str_contains(json_encode($f->get_data()), 'figd_'), 'a non-Figma link is refused without a leak');

// Revoking access closes every route at once.
wp_set_current_user($admin); McpAccess::revoke($ed, $admin, true, '');
wp_set_current_user($ed); McpGate::forgetCredential();
ok(in_array(call('GET', '/mcp/pages')->get_status(), [401, 403], true), 'after revoke the same person is refused');
foreach ([$own, $others, $priv, $big] as $id) { wp_delete_post($id, true); }
wp_delete_user($ed); wp_delete_user($contrib);
echo "ALL OK\n";
