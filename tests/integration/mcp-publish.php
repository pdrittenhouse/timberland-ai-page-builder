<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Publishing a DRAFT page over MCP by request (Phase 8, S2). Works with or without Timberland Extended.
 */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpAdmin;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRevisionGovernance;
use TimberlandAIPageBuilder\McpRevisions;
use TimberlandAIPageBuilder\McpReview;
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
function code(WP_REST_Response $r): string { $d = $r->get_data(); return is_array($d) ? (string) ($d['code'] ?? '') : ''; }
function err($v): string { return is_wp_error($v) ? (string) $v->get_error_code() : ''; }
$GLOBALS['wp_rest_server'] = null; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$admin = get_current_user_id();
$mk = fn(string $l, string $role): int => wp_insert_user(['user_login' => $l, 'user_pass' => wp_generate_password(20), 'user_email' => $l . '@example.test', 'role' => $role]);
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';
echo "MODE: " . (class_exists('\\TimberlandExtended\\Revisions\\Service') ? 'Extended available' : 'Extended absent') . "\n";

global $wp_rewrite; $wp_rewrite->set_permalink_structure('/%postname%/');
$ed = $mk('pd_editor', 'editor'); $ed2 = $mk('pd_editor2', 'editor'); $co = $mk('pd_contrib', 'contributor');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin); McpRevisions::set(false, $admin);
$connect = function (int $uid) use ($admin): string {
    wp_set_current_user($uid); McpAccess::request($uid); wp_set_current_user($admin); McpAccess::decide($uid, true, '', $admin);
    wp_set_current_user($uid); return McpAccess::createConnection($uid)['secret'];
};
add_filter('application_password_is_api_request', '__return_true');
$as = function (int $uid, string $login, string $secret) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, $login, $secret); wp_set_current_user($uid); };
$sEd = $connect($ed);
ok(McpReview::required() === false, 'general review is OFF (publishing is reviewed regardless)');
$as($ed, 'pd_editor', $sEd);
$make = function (string $title, string $text) use ($para): int {
    $prep = call('POST', '/mcp/drafts/prepare', ['title' => $title, 'markup' => $para($text)]);
    if ($prep->get_status() !== 200) { throw new LogicException('prepare failed ' . json_encode($prep->get_data())); }
    $ap = call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep->get_data()['prepared_id'], 'token' => $prep->get_data()['token']]);
    if ($ap->get_status() !== 200) { throw new LogicException('apply failed ' . json_encode($ap->get_data())); }
    return (int) $ap->get_data()['post_id'];
};
$pid = $make('Fresh launch page', 'Launch text');
ok(get_post($pid)->post_status === 'draft' && McpTouched($pid), 'a draft the client wrote is marked as written over MCP');
function McpTouched(int $id): bool { return TimberlandAIPageBuilder\McpPublish::madeBy($id) > 0; }

// ---- Hand-made drafts and other kinds are refused.
wp_set_current_user($admin);
$hand = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Hand made', 'post_content' => $para('x')]);
$live = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Already live', 'post_content' => $para('x')]);
$as($ed, 'pd_editor', $sEd);
ok(code(call('POST', "/mcp/drafts/$hand/request-publish")) === 'taipb_mcp_not_touched', 'a draft nobody wrote over MCP cannot be put up from here');
ok(code(call('POST', "/mcp/drafts/$live/request-publish")) === 'taipb_mcp_not_touched', 'a live page nobody wrote over MCP is refused');
ok(code(call('POST', '/mcp/drafts/999999/request-publish')) === 'taipb_mcp_page_missing', 'a missing page is refused');

// ---- Scheduling is refused.
$future = $make('Scheduled page', 'later');
wp_update_post(['ID' => $future, 'post_date' => gmdate('Y-m-d H:i:s', time() + 86400 * 5), 'post_date_gmt' => gmdate('Y-m-d H:i:s', time() + 86400 * 5), 'post_status' => 'draft', 'edit_date' => true]);
$rs = call('POST', "/mcp/drafts/$future/request-publish");
ok(code($rs) === 'taipb_mcp_scheduled', 'a draft with a future date is refused (no scheduling)');
wp_update_post(['ID' => $future, 'post_date_gmt' => '0000-00-00 00:00:00', 'post_date' => current_time('mysql'), 'edit_date' => true]);

// ---- A taken address is refused, naming what it would become.
wp_set_current_user($admin);
$taken = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Same name', 'post_content' => $para('x')]);
$as($ed, 'pd_editor', $sEd);
$clash = $make('Same name', 'clashing');
$r = call('POST', "/mcp/drafts/$clash/request-publish");
ok(code($r) === 'taipb_mcp_slug_taken' && str_contains((string) json_encode($r->get_data()), 'same-name-2'), 'an address that is taken is refused and the would-be address is named');
ok(get_post($clash)->post_status === 'draft', 'and nothing was published');

// ---- Asking: files a request, publishes nothing; asking twice gives the same one.
$q = call('POST', "/mcp/drafts/$pid/request-publish"); $d = $q->get_data();
ok($q->get_status() === 202 && $d['status'] === 'pending' && $d['kind'] === 'publish' && $d['target_id'] === $pid && str_contains((string) json_encode($d), 'fresh-launch-page'), 'asking files a request that names the final address');
ok(get_post($pid)->post_status === 'draft' && !isset($d['preview_url']), 'nothing is published and no preview link goes to the client');
$rid = (string) $d['request_id'];
$q2 = call('POST', "/mcp/drafts/$pid/request-publish");
ok($q2->get_data()['request_id'] === $rid, 'asking again returns the same request');
// the client cannot decide it
foreach (['/mcp/reviews/' . $rid . '/approve', '/mcp/reviews/' . $rid . '/decide'] as $route) {
    ok(in_array(call('POST', $route)->get_status(), [404, 405], true), "no MCP route approves ($route)");
}
// a contributor cannot see or decide it
ok(is_wp_error(McpReview::decide($rid, true, '', $co)) && McpReview::listFor($co, 10) === [], 'a contributor cannot see or approve it');

// ---- The reviewer's screen.
wp_set_current_user($admin);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen, 'This makes a page LIVE') && str_contains($screen, 'fresh-launch-page') && str_contains($screen, 'Approve and publish'), 'the screen says it makes a page live, shows the address, and offers Approve and publish');
ok(substr_count($screen, '<iframe') === 1 && str_contains($screen, 'Look at the draft here') && str_contains($screen, 'Draft (what approving publishes)') && !str_contains($screen, 'Live page (what visitors get now)') && str_contains($screen, 'Preview the draft') && strpos($screen, 'Preview the draft') < strpos($screen, 'taipb-compare'), 'a new page gets one frame (the draft), after its own preview link, and no live frame');

// ---- A change after the request: nothing is published.
$as($ed, 'pd_editor', $sEd);
$rp = call('GET', '/mcp/pages/' . $pid)->get_data();
$prep = call('POST', '/mcp/drafts/prepare', ['title' => 'Fresh launch page', 'markup' => $para('Launch text CHANGED'), 'page_id' => $pid, 'fingerprint' => $rp['fingerprint']]);
$ap = call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep->get_data()['prepared_id'], 'token' => $prep->get_data()['token']]);
ok($ap->get_status() === 200, 'the client edits the draft after asking');
wp_set_current_user($admin);
$out = McpReview::decide($rid, true, '', $admin);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'taipb_mcp_publish_changed') && get_post($pid)->post_status === 'draft', 'approving the old request publishes nothing: the draft changed');
// ---- Ask again after a change while another is open: the old one is taken back, a new one filed.
$as($ed, 'pd_editor', $sEd);
$q = call('POST', "/mcp/drafts/$pid/request-publish"); $rid2 = (string) $q->get_data()['request_id'];
ok($q->get_status() === 202 && $rid2 !== $rid, 'asking again files a new request for the new version');
$rp = call('GET', '/mcp/pages/' . $pid)->get_data();
$prep = call('POST', '/mcp/drafts/prepare', ['title' => 'Fresh launch page', 'markup' => $para('Launch text CHANGED AGAIN'), 'page_id' => $pid, 'fingerprint' => $rp['fingerprint']]);
call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep->get_data()['prepared_id'], 'token' => $prep->get_data()['token']]);
$q = call('POST', "/mcp/drafts/$pid/request-publish"); $rid3 = (string) $q->get_data()['request_id'];
ok($q->get_status() === 202 && $rid3 !== $rid2 && McpReview::get($rid2, $ed)['status'] === 'withdrawn', 'a request made stale by a later edit is taken back and replaced');

// ---- A scheduled date appearing before approval: refused at approval too.
wp_update_post(['ID' => $pid, 'post_date' => gmdate('Y-m-d H:i:s', time() + 86400 * 3), 'post_date_gmt' => gmdate('Y-m-d H:i:s', time() + 86400 * 3), 'post_status' => 'draft', 'edit_date' => true]);
wp_set_current_user($admin);
$out = McpReview::decide($rid3, true, '', $admin);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'taipb_mcp_scheduled') && get_post($pid)->post_status === 'draft', 'a date set after the request is refused at approval (nothing scheduled)');
wp_update_post(['ID' => $pid, 'post_date_gmt' => '0000-00-00 00:00:00', 'post_date' => current_time('mysql'), 'edit_date' => true]);

// ---- A person approves: it goes live at the shown address.
$as($ed, 'pd_editor', $sEd);
$q = call('POST', "/mcp/drafts/$pid/request-publish"); $rid4 = (string) $q->get_data()['request_id'];
ok($q->get_status() === 202, 'asked again');
wp_set_current_user($co);
ok(is_wp_error(McpReview::decide($rid4, true, '', $co)), 'a contributor cannot approve (they cannot publish)');
// the address becomes taken between asking and approving
wp_set_current_user($admin);
$thief = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Fresh launch page', 'post_name' => 'fresh-launch-page', 'post_content' => $para('x')]);
$out = McpReview::decide($rid4, true, '', $admin);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'taipb_mcp_slug_taken') && get_post($pid)->post_status === 'draft', 'an address taken after the request is refused at approval; nothing published');
wp_delete_post($thief, true);
$as($ed, 'pd_editor', $sEd);
$q = call('POST', "/mcp/drafts/$pid/request-publish"); $rid5 = (string) $q->get_data()['request_id'];
wp_set_current_user($ed2);
ok(McpReview::get($rid5, $ed2)['request_id'] === $rid5 && McpReview::get($rid5, $ed2)['can_decide'] === true, 'another editor sees it and may decide it');
$out = McpReview::decide($rid5, true, '', $ed2);
ok(!is_wp_error($out) && $out['status'] === 'approved' && get_post($pid)->post_status === 'publish' && get_post($pid)->post_name === 'fresh-launch-page' && ($out['result']['published'] ?? false) === true, 'a person who can publish approves; the page is live at the shown address: ' . json_encode($out['result'] ?? $out));
ok(str_contains((string) ($out['result']['live_url'] ?? ''), 'fresh-launch-page'), 'the result carries the live address');
wp_set_current_user($admin);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen2 = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen2, 'Check what visitors see') && str_contains($screen2, 'live_check'), 'an approved publish offers the read-only live check on the screen');
ok(str_contains($screen2, 'Clear this page') && str_contains($screen2, 'cache_clear') && str_contains($screen2, 'A CDN or host cache is not touched'), 'and the human-only cache clear, saying what it does not touch');
wp_set_current_user($ed2);
wp_set_current_user($admin);
ob_start(); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen3 = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen3, 'Page published (draft made live)') && str_contains($screen3, 'post #' . $pid), 'the audit log names the published page (post #id), not a person');
wp_set_current_user($ed2);
$again = McpReview::decide($rid5, true, '', $ed2);
ok(is_wp_error($again) && get_post($pid)->post_status === 'publish', 'approving twice does nothing more');
$as($ed, 'pd_editor', $sEd);
ok(code(call('POST', "/mcp/drafts/$pid/request-publish")) === 'taipb_mcp_already_live', 'asking again for a live page is refused');

// ---- MCP off or the person no longer allowed: nothing.
wp_set_current_user($admin); McpRuntime::setEnabled(false, $admin);
$as($ed, 'pd_editor', $sEd);
ok(code(call('POST', "/mcp/drafts/$clash/request-publish")) === 'taipb_mcp_disabled', 'with MCP off the route refuses');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
echo "ALL OK\n";
