<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1). MCP draft writes (prepare / apply). */

use TimberlandAIPageBuilder\ConversationRuntime;
use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRestController;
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
$mk = fn(string $l, string $role): int => wp_insert_user(['user_login' => $l, 'user_pass' => wp_generate_password(20), 'user_email' => $l . '@example.test', 'role' => $role]);
$ed = $mk('mcpd_editor', 'editor'); $ed2 = $mk('mcpd_editor2', 'editor');
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';

ok(ConversationRuntime::configured() === false && ConversationRuntime::enabled() === false, 'conversations are off in this run');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
ok(ConversationRuntime::enabled() === false && ConversationRuntime::draftsAllowed() === true, 'MCP on lets the draft writer run without turning conversations on');
ok(TimberlandAIPageBuilder\ConversationStore::ready(), 'the draft writer\'s tables were installed by enabling MCP');

$connect = function (int $uid, string $login) use ($admin): string {
    wp_set_current_user($uid); McpAccess::request($uid); wp_set_current_user($admin); McpAccess::decide($uid, true, '', $admin);
    wp_set_current_user($uid); return McpAccess::createConnection($uid)['secret'];
};
$s1 = $connect($ed, 'mcpd_editor'); $s2 = $connect($ed2, 'mcpd_editor2');
add_filter('application_password_is_api_request', '__return_true');
$as = function (int $uid, string $login, string $secret) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, $login, $secret); wp_set_current_user($uid); };
$as($ed, 'mcpd_editor', $s1);

// Gate: an unapproved account (the administrator) is refused on both routes.
wp_set_current_user($admin); McpGate::forgetCredential();
ok(in_array(post('/mcp/drafts/prepare', ['title' => 't', 'markup' => $para('x')])->get_status(), [401, 403], true) && in_array(post('/mcp/drafts/apply', ['prepared_id' => wp_generate_uuid4(), 'token' => 'x'])->get_status(), [401, 403], true), 'both write routes are gated');
$as($ed, 'mcpd_editor', $s1);

$count = fn(): int => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status IN ('draft','publish')");
$before = $count();

// Prepare a new page: nothing is written yet.
$p = post('/mcp/drafts/prepare', ['title' => 'Made over MCP', 'markup' => $para('Hello MCP')]);
$d = $p->get_data();
ok($p->get_status() === 200 && $d['will_publish'] === false && $d['operation'] === 'create-draft' && wp_is_uuid($d['prepared_id'], 4) && $d['token'] !== '', 'prepare returns a review token and says it will not publish');
ok(str_contains($d['summary'], 'DRAFT') && str_contains($d['summary'], 'not published') && $d['diff'][0]['op'] === 'added', 'a plain-language summary and a structured diff come from the validated markup');
ok($count() === $before, 'preparing wrote no page');
ok(str_contains(strtolower((string) $p->get_headers()['Cache-Control']), 'no-store'), 'write responses are no-store too');

// Invalid markup never gets a token.
$bad = post('/mcp/drafts/prepare', ['title' => 'Bad', 'markup' => '<!-- wp:nope/none /-->']);
ok($bad->get_status() === 422 && !isset($bad->get_data()['data']['token']) && !empty($bad->get_data()['data']['errors']), 'invalid markup is refused with reasons and no token');
ok(post('/mcp/drafts/prepare', ['title' => 'Update', 'markup' => $para('x'), 'page_id' => 1])->get_status() === 400, 'changing an existing page without a fingerprint is refused');

// Apply: wrong token, then the right one, then a repeat.
ok(post('/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => 'wrong'])->get_status() === 403 && $count() === $before, 'a wrong token creates nothing');
$as($ed2, 'mcpd_editor2', $s2);
ok(post('/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']])->get_status() === 404 && $count() === $before, 'another person cannot apply someone else\'s prepared change');
$as($ed, 'mcpd_editor', $s1);
$a = post('/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']]);
$ad = $a->get_data();
$page = get_post($ad['post_id'] ?? 0);
ok($a->get_status() === 200 && $page && $page->post_status === 'draft' && $page->post_type === 'page' && $page->post_author == $ed && str_contains($page->post_content, 'Hello MCP') && $ad['published'] === false && $ad['replayed'] === false, 'apply makes one DRAFT page owned by the person');
ok(str_contains($ad['preview_url'], 'preview=true') && str_contains($ad['edit_url'], 'post=' . $ad['post_id']), 'a preview link and an edit link come back');
$again = post('/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']]);
ok($again->get_status() === 200 && $again->get_data()['post_id'] === $ad['post_id'] && $again->get_data()['replayed'] === true && $count() === $before + 1, 'applying twice returns the same draft and makes no second page');

// Audit: events recorded, no page text.
$log = array_map(fn($r) => $r['event'] . ' ' . $r['detail'], McpAccess::history(10, $ed));
ok(count(array_filter($log, fn($l) => str_starts_with($l, 'draft_prepared'))) >= 1 && count(array_filter($log, fn($l) => str_starts_with($l, 'draft_created'))) === 1 && !str_contains(implode(' ', $log), 'Hello MCP'), 'the audit records prepare and create without page text');

// A change the visible text does not show is flagged, so the person approving is not misled.
$cur0 = get('/mcp/pages/' . $ad['post_id'])->get_data();
$same = post('/mcp/drafts/prepare', ['title' => 'Made over MCP', 'markup' => '<!-- wp:paragraph {"align":"center"} --><p class="has-text-align-center">Hello MCP</p><!-- /wp:paragraph -->', 'page_id' => $ad['post_id'], 'fingerprint' => $cur0['fingerprint']]);
ok($same->get_status() === 200 && ($same->get_data()['diff'][0]['detail'] ?? '') !== '' && $same->get_data()['diff'][0]['before'] === $same->get_data()['diff'][0]['after'], 'a change that leaves the visible text the same says so');
// Applying frees a place in the waiting list.
$pendingBefore = get_transient('taipb_mcp_prepx_' . $ed);
ok(is_array($pendingBefore) && !isset($pendingBefore[$d['prepared_id']]) && get_transient('taipb_mcp_prep_' . $ed . '_' . $d['prepared_id']) === false, 'an applied change leaves the waiting list and its stored copy is dropped');
// Update an existing draft.
$cur = get('/mcp/pages/' . $ad['post_id'])->get_data();
$two = $para('Hello MCP') . $para('Second');
$u = post('/mcp/drafts/prepare', ['title' => 'Made over MCP', 'markup' => $two, 'page_id' => $ad['post_id'], 'fingerprint' => $cur['fingerprint']]);
$ud = $u->get_data();
ok($u->get_status() === 200 && $ud['operation'] === 'update-draft' && str_contains($ud['summary'], 'adds 1 block') && str_contains($ud['summary'], 'keeps 1'), 'an update summary says what is added and kept');
ok(post('/mcp/drafts/prepare', ['title' => 'x', 'markup' => $two, 'page_id' => $ad['post_id'], 'fingerprint' => 'deadbeef'])->get_status() === 409, 'a wrong fingerprint is refused as stale');
// The page changes between prepare and apply.
wp_update_post(['ID' => $ad['post_id'], 'post_content' => $para('Edited elsewhere')]);
$st = post('/mcp/drafts/apply', ['prepared_id' => $ud['prepared_id'], 'token' => $ud['token']]);
ok($st->get_status() === 409 && str_contains(get_post($ad['post_id'])->post_content, 'Edited elsewhere'), 'a page changed after prepare is refused, and left as it was');
$cur = get('/mcp/pages/' . $ad['post_id'])->get_data();
$u2 = post('/mcp/drafts/prepare', ['title' => 'Made over MCP', 'markup' => $two, 'page_id' => $ad['post_id'], 'fingerprint' => $cur['fingerprint']])->get_data();
$ua = post('/mcp/drafts/apply', ['prepared_id' => $u2['prepared_id'], 'token' => $u2['token']]);
ok($ua->get_status() === 200 && $ua->get_data()['post_id'] === $ad['post_id'] && str_contains(get_post($ad['post_id'])->post_content, 'Second') && get_post($ad['post_id'])->post_status === 'draft', 'a fresh prepare against the current fingerprint updates the draft');

// Published pages and other people's pages are never changed.
$pub = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Live', 'post_content' => $para('Live text'), 'post_author' => $admin]);
$pf = get('/mcp/pages/' . $pub)->get_data()['fingerprint'];
$r = post('/mcp/drafts/prepare', ['title' => 'Live', 'markup' => $para('Hacked'), 'page_id' => $pub, 'fingerprint' => $pf]);
ok($r->get_status() === 422 && $r->get_data()['code'] === 'taipb_mcp_not_draft' && get_post($pub)->post_content === $para('Live text') && get_post($pub)->post_status === 'publish', 'a published page cannot be changed');
ok(post('/mcp/drafts/prepare', ['title' => 'x', 'markup' => $para('x'), 'page_id' => 999999, 'fingerprint' => 'a'])->get_status() === 404, 'a missing page is 404');

// Limits.
foreach (range(1, 10) as $i) { post('/mcp/drafts/prepare', ['title' => 'P' . $i, 'markup' => $para('p' . $i)]); }
ok(post('/mcp/drafts/prepare', ['title' => 'Too many', 'markup' => $para('z')])->get_status() === 429, 'the number of waiting prepared changes is capped');
delete_transient('taipb_mcp_prepx_' . $ed);
add_filter('taipb_mcp_draft_hourly_limit', fn() => 1);
$lim = post('/mcp/drafts/prepare', ['title' => 'Rate', 'markup' => $para('rate')])->get_data();
ok(post('/mcp/drafts/apply', ['prepared_id' => $lim['prepared_id'], 'token' => $lim['token']])->get_status() === 429, 'drafts made per hour are capped');
remove_all_filters('taipb_mcp_draft_hourly_limit');

// Revoking access closes the write routes at once.
wp_set_current_user($admin); McpAccess::revoke($ed, $admin, true, '');
wp_set_current_user($ed); McpGate::forgetCredential();
ok(in_array(post('/mcp/drafts/prepare', ['title' => 'x', 'markup' => $para('x')])->get_status(), [401, 403], true), 'after revoke prepare is refused');
echo "ALL OK\n";
