<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Pattern write routes and the admin switch. */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpAdmin;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRuntime;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function post(string $route, array $params = []): WP_REST_Response {
    $r = new WP_REST_Request('POST', '/taipb/v1' . $route);
    foreach ($params as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
function get(string $route, array $params = []): WP_REST_Response {
    $r = new WP_REST_Request('GET', '/taipb/v1' . $route);
    foreach ($params as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
$GLOBALS['wp_rest_server'] = null; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$admin = get_current_user_id();
$ed = wp_insert_user(['user_login' => 'mcpr_editor', 'user_pass' => wp_generate_password(20), 'user_email' => 'mcpr_editor@example.test', 'role' => 'editor']);
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';

wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
wp_set_current_user($ed); McpAccess::request($ed); wp_set_current_user($admin); McpAccess::decide($ed, true, '', $admin);
wp_set_current_user($ed); $secret = McpAccess::createConnection($ed)['secret'];
add_filter('application_password_is_api_request', '__return_true');
$as = function () use ($ed, $secret) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'mcpr_editor', $secret); wp_set_current_user($ed); };
$as();

// Off by default: every pattern route is refused and the tool list does not offer them.
$r = post('/mcp/patterns/prepare', ['kind' => 'create', 'title' => 'A', 'sync' => 'unsynced', 'markup' => $para('x')]);
ok($r->get_status() === 403 && ($r->get_data()['code'] ?? '') === 'taipb_mcp_pattern_writes_off', 'pattern prepare is refused while the switch is off');
ok((post('/mcp/patterns/apply', ['prepared_id' => wp_generate_uuid4(), 'token' => 'x'])->get_data()['code'] ?? '') === 'taipb_mcp_pattern_writes_off', 'pattern apply is refused by the switch while off');
ok((post('/mcp/patterns/detach', ['page_id' => 1, 'fingerprint' => 'x', 'pattern_id' => 1])->get_data()['code'] ?? '') === 'taipb_mcp_pattern_writes_off', 'detach is refused by the switch while off');
ok(!in_array('prepare_pattern', get('/mcp/site')->get_data()['tools'], true), 'site_info does not list pattern tools while off');

// Admin form: refusals (success redirects and exits, so it is proved in the browser run) and the audited direct call.
set_current_screen('dashboard');
add_filter('wp_die_handler', fn() => function ($message) { throw new RuntimeException(is_string($message) ? $message : 'died'); });
$formPost = function (array $p) { $_GET['page'] = McpAdmin::SLUG; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $p; try { McpAdmin::handle(); return 'returned'; } catch (RuntimeException $e) { return 'died'; } };
$blog = get_current_blog_id();
$form = fn(string $nonce, int $b): array => ['taipb_mcp' => 'pattern_switch', 'subject' => 0, 'enabled' => '1', 'taipb_blog' => $b, '_taipb_nonce' => $nonce];
wp_set_current_user($ed);
ok($formPost($form(wp_create_nonce('taipb_mcp_pattern_switch_0'), $blog)) === 'died' && !McpRuntime::patternWritesConfigured(), 'a non-administrator cannot switch pattern writes on, even with a valid nonce');
wp_set_current_user($admin);
ok($formPost($form('bad', $blog)) === 'died' && !McpRuntime::patternWritesConfigured(), 'a bad nonce is refused');
ok($formPost($form(wp_create_nonce('taipb_mcp_pattern_switch_0'), $blog + 1)) === 'died' && !McpRuntime::patternWritesConfigured(), 'a form from another site is refused');
ok($formPost($form(wp_create_nonce('taipb_mcp_switch_0'), $blog)) === 'died' && !McpRuntime::patternWritesConfigured(), 'the main switch\'s nonce cannot flip the pattern switch');
$_POST = []; unset($_GET['page']); $_SERVER['REQUEST_METHOD'] = 'GET'; $GLOBALS['current_screen'] = null; remove_all_filters('wp_die_handler');
ok(McpRuntime::setPatternWrites(true, $admin) && McpRuntime::patternWritesEnabled(), 'an administrator can switch pattern writes on');
$as();
ok(in_array('prepare_pattern', get('/mcp/site')->get_data()['tools'], true), 'site_info lists pattern tools once on');

// Route round trip: create (draft), apply, then make available.
$p = post('/mcp/patterns/prepare', ['kind' => 'create', 'title' => 'Route pattern', 'sync' => 'unsynced', 'markup' => $para('Hello')]);
$d = $p->get_data();
ok($p->get_status() === 200 && wp_is_uuid($d['prepared_id'], 4) && $d['token'] !== '', 'create prepare returns an id and token');
ok(str_contains(strtolower((string) $p->get_headers()['Cache-Control']), 'no-store'), 'pattern responses are no-store');
ok(post('/mcp/patterns/prepare', ['kind' => 'create', 'title' => 'No sync', 'markup' => $para('x')])->get_status() >= 400, 'sync must be chosen');
ok(post('/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']])->get_status() === 404, 'the page-draft apply does not take a pattern prepared id');
$a = post('/mcp/patterns/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']]);
$ad = $a->get_data();
ok($a->get_status() === 200 && (int) ($ad['pattern_id'] ?? $ad['post_id'] ?? 0) > 0, 'apply saves the pattern');
$pid = (int) ($ad['pattern_id'] ?? $ad['post_id']);
ok(get_post_status($pid) === 'draft', 'a new pattern starts as a draft');
$rd = get('/mcp/patterns/item', ['source' => 'unsynced', 'id' => (string) $pid])->get_data();
ok(($rd['status'] ?? '') === 'draft' && ($rd['fingerprint'] ?? '') !== '' && is_array($rd['revisions']), 'read_pattern gives the fingerprint, status and revisions for a pattern you may edit');
$fp = (string) $rd['fingerprint'];
$rev = wp_save_post_revision($pid);
$auto = wp_insert_post(['post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $pid, 'post_name' => $pid . '-autosave-v1', 'post_title' => 'auto', 'post_content' => $para('auto'), 'post_author' => $ed]);
$rd2 = get('/mcp/patterns/item', ['source' => 'unsynced', 'id' => (string) $pid])->get_data();
ok(is_int($rev) && in_array($rev, array_column($rd2['revisions'], 'id'), true) && !in_array($auto, array_column($rd2['revisions'], 'id'), true), 'revisions are offered and autosaves are not');
$origSettings = get_option('taipb_settings', false); $opts = (array) $origSettings;
$opts['allowed_roles'] = array_values(array_unique(array_merge((array) TimberlandAIPageBuilder\Plugin::get_settings()['allowed_roles'], ['mcpr_limited']))); update_option('taipb_settings', $opts);
add_role('mcpr_limited', 'Limited', ['read' => true, 'edit_posts' => true, 'edit_pages' => true]);
$au = wp_insert_user(['user_login' => 'mcpr_author', 'user_pass' => wp_generate_password(20), 'user_email' => 'mcpr_author@example.test', 'role' => 'mcpr_limited']);
wp_set_current_user($au); McpAccess::request($au); wp_set_current_user($admin); McpAccess::decide($au, true, '', $admin); wp_set_current_user($au); $cc = McpAccess::createConnection($au); $asec = $cc["secret"];
McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'mcpr_author', $asec); wp_set_current_user($au);
ok(get('/mcp/patterns/item', ['source' => 'unsynced', 'id' => (string) $pid])->get_status() === 404, 'a limited account cannot read someone else\'s draft pattern');
$as();
$m = post('/mcp/patterns/prepare', ['kind' => 'available', 'pattern_id' => $pid, 'fingerprint' => $fp])->get_data();
ok(!empty($m['prepared_id']), 'make-available prepares');
ok(post('/mcp/patterns/apply', ['prepared_id' => $m['prepared_id'], 'token' => $m['token']])->get_status() === 200 && get_post_status($pid) === 'publish', 'make-available applies');

// Detach: a synced pattern used in a draft page.
$s = post('/mcp/patterns/prepare', ['kind' => 'create', 'title' => 'Shared', 'sync' => 'synced', 'markup' => $para('Shared text')])->get_data();
$sid = (int) (post('/mcp/patterns/apply', ['prepared_id' => $s['prepared_id'], 'token' => $s['token']])->get_data()['pattern_id'] ?? 0);
$pg = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Uses shared', 'post_content' => '<!-- wp:block {"ref":' . $sid . '} /-->', 'post_author' => $ed]);
$pgfp = TimberlandAIPageBuilder\McpRestController::fingerprint(get_post($pg));
$dt = post('/mcp/patterns/detach', ['page_id' => $pg, 'fingerprint' => $pgfp, 'pattern_id' => $sid]);
ok($dt->get_status() === 200 && ($dt->get_data()['detached_references'] ?? 0) === 1 && str_contains(json_encode($dt->get_data()['diff']), 'Shared text'), 'detach prepares a draft change with the pattern\'s own blocks');
ok(str_contains((string) get_post($pg)->post_content, '"ref"'), 'detach changed nothing until apply');
$ap = post('/mcp/drafts/apply', ['prepared_id' => $dt->get_data()['prepared_id'], 'token' => $dt->get_data()['token']]);
ok($ap->get_status() === 200 && !str_contains((string) get_post($pg)->post_content, '"ref"') && str_contains((string) get_post($pg)->post_content, 'Shared text'), 'apply_draft then saves the page with its own copy');
$pg2 = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => '', 'post_content' => '<!-- wp:block {"ref":' . $sid . '} /-->', 'post_author' => $ed]);
$dt2 = post('/mcp/patterns/detach', ['page_id' => $pg2, 'fingerprint' => TimberlandAIPageBuilder\McpRestController::fingerprint(get_post($pg2)), 'pattern_id' => $sid]);
ok($dt2->get_status() === 200 && str_contains((string) $dt2->get_data()['summary'], 'Untitled'), 'an untitled draft page can be detached and the summary names the title it will get');
$pg = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Again', 'post_content' => '<!-- wp:block {"ref":' . $sid . '} /-->', 'post_author' => $ed]);
ok(post('/mcp/patterns/detach', ['page_id' => $pg, 'fingerprint' => 'stale', 'pattern_id' => $sid])->get_status() === 409, 'a stale page fingerprint is refused');
wp_update_post(['ID' => $pg, 'post_status' => 'publish']);
$pubfp = TimberlandAIPageBuilder\McpRestController::fingerprint(get_post($pg));
ok(post('/mcp/patterns/detach', ['page_id' => $pg, 'fingerprint' => $pubfp, 'pattern_id' => $sid])->get_status() === 422, 'a published page is refused');

// Switch off again: refused, and the audit has both events.
wp_set_current_user($admin); McpRuntime::setPatternWrites(false, $admin); $as();
ok(post('/mcp/patterns/prepare', ['kind' => 'create', 'title' => 'A', 'sync' => 'unsynced', 'markup' => $para('x')])->get_status() === 403, 'switching off refuses at once');
$ev = $wpdb->get_col("SELECT event FROM {$wpdb->prefix}taipb_mcp_audit WHERE event LIKE 'pattern_writes_%'");
ok(in_array('pattern_writes_on', $ev, true) && in_array('pattern_writes_off', $ev, true), 'the switch changes are audited');
remove_role('mcpr_limited'); $origSettings === false ? delete_option('taipb_settings') : update_option('taipb_settings', $origSettings);
echo "ALL OK\n";
