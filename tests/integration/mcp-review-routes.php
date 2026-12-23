<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Phase 6a slice 2: review through the routes and the admin form. */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpAdmin;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpReview;
use TimberlandAIPageBuilder\McpRuntime;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function call(string $m, string $route, array $params = []): WP_REST_Response {
    $r = new WP_REST_Request($m, '/taipb/v1' . $route);
    foreach ($params as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
$GLOBALS['wp_rest_server'] = null; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$admin = get_current_user_id();
$mk = fn(string $l, string $role): int => wp_insert_user(['user_login' => $l, 'user_pass' => wp_generate_password(20), 'user_email' => $l . '@example.test', 'role' => $role]);
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';
$ed = $mk('rr_editor', 'editor'); $ed2 = $mk('rr_editor2', 'editor'); $sub = $mk('rr_sub', 'subscriber');
McpRuntime::setEnabled(true, $admin); McpRuntime::setPatternWrites(true, $admin);
wp_set_current_user($ed); McpAccess::request($ed); wp_set_current_user($admin); McpAccess::decide($ed, true, '', $admin);
wp_set_current_user($ed); $secret = McpAccess::createConnection($ed)['secret'];
wp_set_current_user($ed2); McpAccess::request($ed2); wp_set_current_user($admin); McpAccess::decide($ed2, true, '', $admin);
wp_set_current_user($ed2); $secret2 = McpAccess::createConnection($ed2)['secret'];
add_filter('application_password_is_api_request', '__return_true');
$as = function (int $uid, string $login, string $sec) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, $login, $sec); wp_set_current_user($uid); };
$as($ed, 'rr_editor', $secret);
$pages = fn(): int => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'draft'");

// Review off: an apply writes directly (unchanged behaviour).
$d = call('POST', '/mcp/drafts/prepare', ['title' => 'Direct', 'markup' => $para('direct')])->get_data();
$n = $pages(); $a = call('POST', '/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']]);
ok($a->get_status() === 200 && $pages() === $n + 1 && !isset($a->get_data()['pending_review']), 'with review off an apply writes directly');
ok(call('GET', '/mcp/site')->get_data()['review_required'] === false && in_array('check_review', call('GET', '/mcp/site')->get_data()['tools'], true), 'site_info says review is not required and lists the review tools');

// Review on.
wp_set_current_user($admin); McpReview::setRequired(true, $admin); $as($ed, 'rr_editor', $secret);
$site = call('GET', '/mcp/site')->get_data();
ok($site['review_required'] === true && str_contains($site['writes'], 'REVIEW IS REQUIRED'), 'site_info says review is required');
$d = call('POST', '/mcp/drafts/prepare', ['title' => 'Needs review', 'markup' => $para('review me')])->get_data();
$n = $pages(); $a = call('POST', '/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']]);
$ad = $a->get_data();
ok($a->get_status() === 202 && $ad['pending_review'] === true && $ad['status'] === 'pending' && $pages() === $n && str_contains($ad['next'], 'cannot approve'), 'with review on an apply saves nothing and answers pending_review');
ok(str_contains(strtolower((string) $a->get_headers()['Cache-Control']), 'no-store'), 'the answer is no-store');
$rid = $ad['request_id'];
$again = call('POST', '/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']]);
ok($again->get_data()['request_id'] === $rid && $pages() === $n, 'applying again returns the same request');
$chk = call('GET', '/mcp/reviews/' . $rid);
ok($chk->get_status() === 200 && $chk->get_data()['status'] === 'pending' && $chk->get_data()['summary'] === $d['summary'], 'check_review shows the request and the summary the client saw');
ok(call('GET', '/mcp/reviews')->get_data()['requests'][0]['request_id'] === $rid, 'list_reviews lists it');

// Another connection sees it only as a possible reviewer and still cannot decide through MCP.
$as($ed2, 'rr_editor2', $secret2);
$list2 = call('GET', '/mcp/reviews')->get_data();
ok(count($list2['requests']) === 1 && $list2['requests'][0]['can_decide'] === true, 'an editor with a connection sees the request as one they could approve');
$routes = array_keys(rest_get_server()->get_routes('taipb/v1'));
ok(count(array_filter($routes, fn($r) => preg_match('#review#', $r) && preg_match('#approve|decide|decline#', $r))) === 0, 'there is no route that approves or declines anything');
foreach (['POST', 'PUT', 'DELETE'] as $m) { ok(call($m, '/mcp/reviews/' . $rid)->get_status() === 404 || call($m, '/mcp/reviews/' . $rid)->get_status() === 405, "$m on a review is not a route"); }
$as($ed, 'rr_editor', $secret);

// Approve on the screen (the service the screen calls), then the client sees the outcome.
wp_set_current_user($ed2); $done = McpReview::decide($rid, true, 'ok', $ed2); $as($ed, 'rr_editor', $secret);
$chk = call('GET', '/mcp/reviews/' . $rid)->get_data();
ok($done['status'] === 'approved' && $chk['status'] === 'approved' && ($chk['result']['post_id'] ?? 0) > 0 && $pages() === $n + 1, 'the client sees the approval and the draft it created');
$rep = call('POST', '/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']]);
ok($rep->get_status() === 200 && $rep->get_data()['status'] === 'approved' && $rep->get_data()['pending_review'] === false, 'applying again after approval answers with the approved request and its result');

// Patterns go the same way, and need their own switch as before.
$pp = call('POST', '/mcp/patterns/prepare', ['kind' => 'create', 'title' => 'Review snippet', 'sync' => 'unsynced', 'markup' => $para('snip')])->get_data();
$pa = call('POST', '/mcp/patterns/apply', ['prepared_id' => $pp['prepared_id'], 'token' => $pp['token']]);
ok($pa->get_status() === 202 && $pa->get_data()['kind'] === 'pattern' && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'wp_block' AND post_title = 'Review snippet'") === 0, 'a pattern apply files a request and saves nothing');
wp_set_current_user($admin); McpRuntime::setPatternWrites(false, $admin); $as($ed, 'rr_editor', $secret);
ok(call('POST', '/mcp/patterns/apply', ['prepared_id' => wp_generate_uuid4(), 'token' => 'x'])->get_data()['code'] === 'taipb_mcp_pattern_writes_off', 'with pattern writes off the pattern route still refuses');
wp_set_current_user($admin); McpRuntime::setPatternWrites(true, $admin);

// The admin form: refusals (success redirects, so the browser run proves the approve path).
set_current_screen('dashboard');
add_filter('wp_die_handler', fn() => function ($m) { throw new RuntimeException(is_string($m) ? $m : 'died'); });
add_filter('wp_redirect', function ($l) { throw new RuntimeException('redirected'); });
$form = function (array $p) { $_GET['page'] = McpAdmin::SLUG; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $p; try { McpAdmin::handle(); return 'returned'; } catch (RuntimeException $e) { return $e->getMessage() === 'redirected' ? 'redirected' : 'died'; } };
$blog = get_current_blog_id();
$as($ed, 'rr_editor', $secret);
$d = call('POST', '/mcp/drafts/prepare', ['title' => 'Form test', 'markup' => $para('form')])->get_data();
$rid2 = call('POST', '/mcp/drafts/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token']])->get_data()['request_id'];
$post = fn(string $verb, string $request, string $nonce, int $b): array => ['taipb_mcp' => $verb, 'request' => $request, 'note' => '', 'taipb_blog' => $b, '_taipb_nonce' => $nonce];
$state = fn(): string => McpReview::get($rid2, $ed)['status'];
wp_set_current_user($sub);
$r1 = $form($post('review_approve', $rid2, wp_create_nonce('taipb_mcp_review_approve_' . $rid2), $blog)); $notice = get_transient('taipb_mcp_notice_' . $sub);
ok($r1 === 'redirected' && $state() === 'pending' && is_array($notice) && $notice['ok'] === false && str_contains($notice['msg'], 'No such review request'), 'a person who cannot make the change cannot approve it from the form (an error notice, nothing changed)');
wp_set_current_user($ed2);
ok($form($post('review_approve', $rid2, 'bad', $blog)) === 'died' && $state() === 'pending', 'a bad nonce is refused');
ok($form($post('review_approve', $rid2, wp_create_nonce('taipb_mcp_review_decline_' . $rid2), $blog)) === 'died' && $state() === 'pending', 'a decline nonce cannot approve');
ok($form($post('review_approve', $rid2, wp_create_nonce('taipb_mcp_review_approve_' . wp_generate_uuid4()), $blog)) === 'died' && $state() === 'pending', 'a nonce for another request cannot approve this one');
ok($form($post('review_approve', $rid2, wp_create_nonce('taipb_mcp_review_approve_' . $rid2), $blog + 1)) === 'died' && $state() === 'pending', 'a form from another site is refused');
ok($form($post('review_approve', 'not-a-uuid', wp_create_nonce('taipb_mcp_review_approve_not-a-uuid'), $blog)) === 'died', 'a request id that is not a UUID is refused');
$sw = ['taipb_mcp' => 'review_switch', 'subject' => 0, 'enabled' => '0', 'days' => '30', 'taipb_blog' => $blog, '_taipb_nonce' => wp_create_nonce('taipb_mcp_review_switch_0')];
ok($form($sw) === 'died' && McpReview::configured(), 'an editor cannot switch review off');
wp_set_current_user($admin);
ok($form(['_taipb_nonce' => 'bad'] + $sw) === 'died' && McpReview::configured(), 'a bad nonce cannot switch review off');
ok($form(['_taipb_nonce' => wp_create_nonce('taipb_mcp_switch_0')] + $sw) === 'died' && McpReview::configured(), 'the main switch\'s nonce cannot flip the review switch');

// The screen shows the queue to a reviewer, with escaped text.
$_POST = []; unset($_GET['page']); $_SERVER['REQUEST_METHOD'] = 'GET'; remove_all_filters('wp_die_handler');
$wpdb->update(McpRuntime::reviewTable(), ['detail' => wp_json_encode(['title' => '<script>alert(1)</script>Title', 'summary' => 'S <b>x</b>', 'diff' => [['op' => 'added', 'block' => 'core/paragraph', 'before' => '', 'after' => '<img src=x onerror=1>']], 'warnings' => [], 'impact' => null])], ['id' => $rid2]);
wp_set_current_user($ed2); $GLOBALS['hook_suffix'] = 'x';
ob_start(); McpAdmin::render(); $html = ob_get_clean();
ok(str_contains($html, 'Review queue') && str_contains($html, 'Approve and apply') && !str_contains($html, '<script>') && !str_contains($html, '<img') && str_contains($html, '&lt;script&gt;') , 'a reviewer sees the queue with the request text escaped');
wp_set_current_user($sub);
$noAccess = false; try { add_filter('wp_die_handler', fn() => function ($m) { throw new RuntimeException('died'); }); ob_start(); McpAdmin::render(); ob_end_clean(); } catch (RuntimeException $e) { ob_end_clean(); $noAccess = true; }
ok($noAccess, 'a person with no access and nothing to review cannot open the screen');
remove_all_filters('wp_die_handler');
wp_set_current_user($ed2); ok(McpAdmin::bubble() !== '' && str_contains(McpAdmin::bubble(), 'count-'), 'the menu shows a count for a reviewer');
echo "ALL OK\n";
