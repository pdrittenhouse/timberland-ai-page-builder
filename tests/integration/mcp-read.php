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
$GLOBALS['wp_rest_server'] = null; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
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

$routes = [['GET', '/mcp/site'], ['GET', '/mcp/pages'], ['GET', '/mcp/pages/1'], ['GET', '/mcp/blocks'], ['GET', '/mcp/blocks/item'], ['GET', '/mcp/blocks/fields'], ['GET', '/mcp/patterns'], ['GET', '/mcp/patterns/item'], ['GET', '/mcp/media'], ['POST', '/mcp/figma/inspect'], ['POST', '/mcp/validate'], ['POST', '/mcp/drafts/prepare'], ['POST', '/mcp/drafts/apply']];

// Every route sits behind the gate.
foreach ([[$admin, 'administrator not approved'], [0, 'signed out']] as [$who, $label]) {
    wp_set_current_user($who); McpGate::forgetCredential();
    foreach ($routes as [$m, $r]) {
        $s = call($m, $r, ['markup' => 'x', 'title' => 'x', 'prepared_id' => wp_generate_uuid4(), 'token' => 'x', 'url' => 'x', 'name' => 'x', 'block' => 'x', 'source' => 'synced', 'id' => '1'])->get_status();
        ok(in_array($s, [401, 403], true), "$r refused for $label ($s)");
    }
}
wp_set_current_user($ed); McpGate::forgetCredential();
add_filter('application_password_is_api_request', '__return_true');
$redo = function () use ($made, $ed) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'mcpr_editor', $made['secret']); wp_set_current_user($ed); };
$redo();
$r = call('GET', '/mcp/site'); ok($r->get_status() === 200 && is_string($r->get_data()['writes']) && str_contains($r->get_data()['writes'], 'drafts only'), 'site info says writes are drafts only');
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

// A role that may write pages but not other people's: it must see only what it can edit, and totals must match (no counting oracle).
add_role('mcpr_limited', 'Limited', ['read' => true, 'edit_pages' => true, 'upload_files' => true]);
$lim = $mk('mcpr_limited_user', 'mcpr_limited');
$origSettings = get_option('taipb_settings', false); $opts = (array) $origSettings; $opts['allowed_roles'] = array_values(array_unique(array_merge((array) TimberlandAIPageBuilder\Plugin::get_settings()['allowed_roles'], ['mcpr_limited']))); update_option('taipb_settings', $opts);
wp_set_current_user($admin); McpAccess::request($lim) ; wp_set_current_user($lim); McpAccess::request($lim); wp_set_current_user($admin); McpAccess::decide($lim, true, '', $admin);
wp_set_current_user($lim); $limMade = McpAccess::createConnection($lim);
$login = function (string $name, string $secret) use ($lim) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, $name, $secret); wp_set_current_user($lim); };
$login('mcpr_limited_user', $limMade['secret']);
$limOwn = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Limited own', 'post_content' => 'zebra', 'post_author' => $lim]);
$hidden = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Hidden from limited', 'post_content' => 'zebra secret words', 'post_author' => $admin]);
$pw = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Locked', 'post_content' => 'zebra pw', 'post_password' => 'x', 'post_author' => $admin]);
ok(call('GET', '/mcp/pages/' . $hidden)->get_status() === 404 && call('GET', '/mcp/pages/999999')->get_status() === 404, 'a page you cannot edit looks exactly like a missing one');
$res = call('GET', '/mcp/pages', ['search' => 'zebra'])->get_data();
ok($res['total'] === 1 && count($res['pages']) === 1 && $res['pages'][0]['id'] === $limOwn && $res['has_more'] === false, 'search totals count only pages you can edit (no oracle on others\' content)');
ok(call('GET', '/mcp/pages', ['search' => 'secret words'])->get_data()['total'] === 0, 'a phrase found only on someone else\'s page counts as nothing');
$draftOfAdmin = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Admin draft', 'post_author' => $admin]);
$att = wp_insert_post(['post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'quokka', 'post_mime_type' => 'image/png', 'post_parent' => $draftOfAdmin, 'post_author' => $admin]);
$mm = call('GET', '/mcp/media', ['search' => 'quokka'])->get_data();
ok($mm['total'] === 0 && $mm['media'] === [], 'an attachment of someone else\'s draft is left out of the rows and the total');
$own1 = wp_insert_post(['post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'okapi one', 'post_mime_type' => 'image/png', 'post_author' => $lim]);
$own2 = wp_insert_post(['post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => 'okapi two', 'post_mime_type' => 'image/png', 'post_author' => $lim]);
$pg1 = call('GET', '/mcp/media', ['search' => 'okapi', 'per_page' => 1, 'page' => 1])->get_data(); $pg2 = call('GET', '/mcp/media', ['search' => 'okapi', 'per_page' => 1, 'page' => 2])->get_data();
ok($pg1['total'] === 2 && $pg1['has_more'] === true && $pg2['has_more'] === false && $pg1['media'][0]['id'] !== $pg2['media'][0]['id'], 'paging walks the readable rows (page 2 is the other one)');
$withHidden = call('GET', '/mcp/blocks/item', ['name' => 'core/paragraph', 'post_id' => $hidden]); $without = call('GET', '/mcp/blocks/item', ['name' => 'core/paragraph']);
ok($withHidden->get_status() === $without->get_status() && $withHidden->get_data() === $without->get_data(), 'a post_id you cannot edit changes nothing in the answer');
foreach ([$limOwn, $hidden, $pw, $att, $draftOfAdmin, $own1, $own2] as $id) { wp_delete_post($id, true); }
wp_set_current_user($admin); McpAccess::revoke($lim, $admin, true, ''); wp_delete_user($lim); remove_role('mcpr_limited'); $origSettings === false ? delete_option('taipb_settings') : update_option('taipb_settings', $origSettings);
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
