<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Asking for a revision draft to go live over MCP,
 * and the reviewer's Approve that makes it live through Timberland Extended. Run with Extended available and with it absent.
 */

use TimberlandAIPageBuilder\McpAccess;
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
$extended = class_exists('\\TimberlandExtended\\Revisions\\Service');
echo $extended ? "MODE: Extended available\n" : "MODE: Extended absent\n";


$ed = $mk('pub_editor', 'editor'); $ed2 = $mk('pub_editor2', 'editor'); $lim = $mk('pub_contrib', 'contributor');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
$connect = function (int $uid) use ($admin): string {
    wp_set_current_user($uid); McpAccess::request($uid); wp_set_current_user($admin); McpAccess::decide($uid, true, '', $admin);
    wp_set_current_user($uid); return McpAccess::createConnection($uid)['secret'];
};
$s1 = $connect($ed);
add_filter('application_password_is_api_request', '__return_true');
$as = function (int $uid, string $login, string $secret) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, $login, $secret); wp_set_current_user($uid); };
wp_set_current_user($admin);
$live = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Live page', 'post_content' => $para('Live text')]);
McpRevisions::set(true, $admin);
$as($ed, 'pub_editor', $s1);
ok(McpReview::required() === false, 'the general review switch is OFF for this whole run: review of a live change must not depend on it');

if (!$extended) {
    $r = call('POST', '/mcp/revisions/' . $live . '/request-publish');
    ok(in_array(code($r), ['taipb_mcp_revisions_unavailable'], true) && !in_array('request_publish_revision', call('GET', '/mcp/site')->get_data()['tools'], true), 'without Extended there is nothing to ask for, and the tool is not offered');
    ok(get_post($live)->post_content === $para('Live text'), 'the live page is untouched');
    wp_set_current_user($admin); McpRevisions::set(false, $admin);
    echo "ALL OK\n";
    return;
}
// ---- Matrix: Extended present but its revision drafts off, then our switch off.
$extOpt = (array) get_option('timberland_extended_revisions', []);
update_option('timberland_extended_revisions', array_merge($extOpt, ['enabled' => false]));
$r = call('POST', '/mcp/revisions/' . $live . '/request-publish');
ok(code($r) === 'taipb_mcp_revisions_unavailable' && !in_array('request_publish_revision', call('GET', '/mcp/site')->get_data()['tools'], true) && get_post($live)->post_content === $para('Live text'), 'with Extended\'s revision drafts off the request is refused, the tool is not offered and nothing changes');
wp_set_current_user($admin); McpRevisions::set(false, $admin); $as($ed, 'pub_editor', $s1);
ok(code(call('POST', '/mcp/revisions/' . $live . '/request-publish')) === 'taipb_mcp_revisions_off', 'with our switch off the request is refused');
wp_set_current_user($admin); McpRevisions::set(true, $admin); $as($ed, 'pub_editor', $s1);
update_option('timberland_extended_revisions', array_merge($extOpt, ['enabled' => true]));

$open = function (int $page) use ($as, $ed, $s1): int { $as($ed, 'pub_editor', $s1); return (int) call('POST', '/mcp/revisions/prepare', ['page_id' => $page])->get_data()['revision_id']; };
$fpOf = fn(int $id): string => (string) call('GET', '/mcp/revisions/' . $id)->get_data()['page_fingerprint'];
$edit = function (int $cid, string $text, string $title) use ($para, $fpOf): void {
    $p = call('POST', '/mcp/drafts/prepare', ['title' => $title, 'markup' => $para($text), 'page_id' => $cid, 'fingerprint' => $fpOf($cid)])->get_data();
    $a = call('POST', '/mcp/drafts/apply', ['prepared_id' => $p['prepared_id'], 'token' => $p['token']]);
    if ($a->get_status() !== 200) { throw new LogicException('edit failed: ' . json_encode($a->get_data())); }
};
$state = fn(int $cid): string => (string) TimberlandExtended\Revisions\Candidates::state_fresh($cid);
$row = fn(string $id): array => (array) $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . McpRuntime::reviewTable() . ' WHERE id = %s', $id), ARRAY_A);

// ---- Asking: nothing to ask yet, then a real request.
$cid = $open($live);
$r = call('POST', '/mcp/revisions/' . $cid . '/request-publish');
ok(code($r) === 'taipb_mcp_no_changes' && $state($cid) === 'draft', 'a revision draft with no change cannot be put up for review, and nothing moves');
$edit($cid, 'Published by review', 'Live page');
ok(in_array('request_publish_revision', call('GET', '/mcp/site')->get_data()['tools'], true), 'site_info offers the tool');
$r = call('POST', '/mcp/revisions/' . $cid . '/request-publish'); $d = $r->get_data();
ok($r->get_status() === 202 && $d['status'] === 'pending' && $d['kind'] === 'revision' && $d['operation'] === 'publish' && $d['pending_review'] === true && $d['target_id'] === $live, 'asking files a pending request (202) with the review switch off: ' . json_encode($d));
$rid = (string) $d['request_id'];
ok($state($cid) === 'in_review' && get_post($live)->post_content === $para('Live text') && get_post($live)->post_status === 'publish', 'the revision draft is in review and the live page is untouched');
ok(str_contains((string) $d['next'], 'do not try to approve') && str_contains(json_encode($d['diff']), 'Published by review') && str_contains(json_encode($d['diff']), 'Live text'), 'the answer tells the client it cannot approve, and the request shows live versus new text');
ok(call('POST', '/mcp/revisions/' . $cid . '/request-publish')->get_data()['request_id'] === $rid && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . McpRuntime::reviewTable() . " WHERE kind = 'revision'") === 1, 'asking again returns the same request, not a second one');
$edited = call('POST', '/mcp/drafts/prepare', ['title' => 'Live page', 'markup' => $para('Sneaky'), 'page_id' => $cid, 'fingerprint' => $fpOf($cid)]);
ok(code($edited) === 'taipb_mcp_revision_state', 'while it waits for a person the client cannot edit it');
ok(call('GET', '/mcp/reviews/' . $rid)->get_data()['status'] === 'pending' && count(array_filter(call('GET', '/mcp/reviews')->get_data()['requests'], fn($x) => $x['request_id'] === $rid)) === 1, 'check_review and list_reviews show it');
foreach (['approve', 'apply', 'decide', 'publish'] as $verb) {
    ok(in_array(call('POST', '/mcp/reviews/' . $rid . '/' . $verb)->get_status(), [404, 403], true) && call('POST', '/mcp/revisions/' . $cid . '/' . $verb)->get_status() === 404, "there is no MCP route that does '$verb'");
}
$routes = array_keys(rest_get_server()->get_routes('taipb/v1'));
ok([] === array_filter($routes, fn($x) => preg_match('/approve|decide|publish(?!-)|apply-revision/', $x) === 1 && !str_contains($x, 'request-publish')), 'no MCP route approves, decides or publishes a revision');

// ---- Who may decide.
wp_set_current_user($lim);
ok(is_wp_error(McpReview::decide($rid, true, '', $lim)) && $state($cid) === 'in_review' && get_post($live)->post_content === $para('Live text'), 'someone who cannot publish that page cannot approve it, and cannot tell it exists');
wp_set_current_user($ed);
$own = McpReview::decide($rid, true, '', $ed);
ok(!is_wp_error($own) && $own['status'] === 'failed' && str_contains(json_encode($own['result']), 'tlx_revision_self_review') && get_post($live)->post_content === $para('Live text'), 'the requester is allowed to try, but Extended\'s "different reviewer" rule stops a non-administrator approving what they submitted: ' . json_encode($own['result'] ?? $own));
ok($state($cid) === 'changes_requested', 'and the revision draft is sent back for changes, not left stuck');

// ---- Approved by a person who can publish: it goes live, as that person.
$edit($cid, 'Published by review', 'Live page');
wp_set_current_user($admin); wp_update_post(['ID' => $cid, 'post_title' => 'Live page<sub>x</sub>']); $as($ed, 'pub_editor', $s1); // a title the save filters would change for a reviewer without unfiltered_html
$d = call('POST', '/mcp/revisions/' . $cid . '/request-publish')->get_data(); $rid = (string) $d['request_id'];
ok($d['status'] === 'pending', 'asked again after the refusal');
$fpAtRequest = (string) unserialize($row($rid)['record'], ['allowed_classes' => false])['fingerprint'];
wp_set_current_user($ed2);
$noRaw = static function (array $caps): array { $caps['unfiltered_html'] = false; return $caps; };
add_filter('user_has_cap', $noRaw, 99); wp_set_current_user($admin); wp_set_current_user($ed2); /* kses filters are attached when the current user changes */ $outF = McpReview::decide($rid, true, '', $ed2); remove_filter('user_has_cap', $noRaw, 99); wp_set_current_user($admin); wp_set_current_user($ed2);
ok(!is_wp_error($outF) && $outF['status'] === 'pending' && str_contains(json_encode($outF['result']), 'taipb_mcp_content_filtered') && get_post($live)->post_content === $para('Live text') && $state($cid) === 'in_review', 'a reviewer who would have the page\'s HTML changed cannot approve a revision publish; the request waits and nothing is written');
$out = McpReview::decide($rid, true, '', $ed2);
ok(!is_wp_error($out) && $out['status'] === 'approved' && $out['result']['published'] === true && $out['result']['page_id'] === $live, 'a different person who can publish approves: ' . json_encode($out['result'] ?? $out));
ok(get_post($live)->post_content === $para('Published by review') && get_post($live)->post_status === 'publish' && $state($cid) === 'applied', 'the live page now carries the new text and Extended records it as applied');
$led = $wpdb->get_results('SELECT event, actor FROM ' . TimberlandExtended\Revisions\Ledger::table() . ' WHERE candidate_id = ' . $cid, ARRAY_A);
ok(in_array('approved', array_column($led, 'event'), true) && in_array('apply_started', array_column($led, 'event'), true), 'Extended holds the approval and the apply evidence');
$approver = array_values(array_filter($led, fn($e) => $e['event'] === 'approved'));
ok((int) ($approver[0]['actor'] ?? 0) === $ed2, 'the approval is recorded as the reviewer, not the requester');
ok($row($rid)['record'] === '' && McpReview::decide($rid, true, '', $ed2) instanceof WP_Error, 'the stored request is cleared and a second approval is refused');
$as($ed, 'pub_editor', $s1);
ok(call('GET', '/mcp/reviews/' . $rid)->get_data()['status'] === 'approved', 'the requester sees it as approved');

$cid2 = $open($live); $edit($cid2, 'Second change', 'Live page');
$d = call('POST', '/mcp/revisions/' . $cid2 . '/request-publish')->get_data(); $rid2 = (string) $d['request_id'];

// ---- The screen shows what will happen, with a preview, and offers Approve and publish only to someone who can.
wp_set_current_user($ed2);
set_current_screen('dashboard'); $_GET['page'] = TimberlandAIPageBuilder\McpAdmin::SLUG;
ob_start(); TimberlandAIPageBuilder\McpAdmin::render(); $screen = (string) ob_get_clean();
ok(str_contains($screen, 'This replaces a LIVE page') && str_contains($screen, 'Approve and publish') && str_contains($screen, 'Preview the revision draft') && str_contains($screen, 'Second change') && str_contains($screen, 'Published by review'), 'the screen says it replaces a live page, shows the change and a preview, and offers Approve and publish');
ok(McpReview::listFor($lim, 30) === [] && is_wp_error(McpReview::get($rid2, $lim)) && McpReview::pendingFor($lim) === 0, 'someone who cannot publish sees no such request and no waiting count');
unset($_GET['page']);

// ---- Declined: the live page is untouched and the copy is editable again.
wp_set_current_user($ed2);
$no = McpReview::decide($rid2, false, 'Not yet', $ed2);
ok(!is_wp_error($no) && $no['status'] === 'declined' && get_post($live)->post_content === $para('Published by review') && $state($cid2) === 'changes_requested', 'declining leaves the live page alone and sends the copy back');
$as($ed, 'pub_editor', $s1);
ok(call('GET', '/mcp/revisions/' . $cid2)->get_data()['editable'] === true, 'and the client can edit it again');

// ---- An administrator may approve their own request, when WordPress permissions allow it.
wp_set_current_user($admin);
$cidA = $open($live); $as($ed, 'pub_editor', $s1);
$edit($cidA, 'Admin change', 'Live page');
$ridA = (string) call('POST', '/mcp/revisions/' . $cidA . '/request-publish')->get_data()['request_id'];
$wpdb->update(McpRuntime::reviewTable(), ['requester_id' => $admin], ['id' => $ridA]); // the administrator is the requester here
wp_set_current_user($admin);
$self = McpReview::decide($ridA, true, '', $admin);
ok(!is_wp_error($self) && $self['status'] === 'approved' && get_post($live)->post_content === $para('Admin change'), 'an administrator can approve a request they filed themselves, and it goes live: ' . json_encode($self['result'] ?? $self));
wp_update_post(['ID' => $live, 'post_content' => $para('Published by review')]);
$cid2 = $open($live);

// ---- Changed after it was requested.
$edit($cid2, 'Third change', 'Live page');
$rid3 = (string) call('POST', '/mcp/revisions/' . $cid2 . '/request-publish')->get_data()['request_id'];
wp_update_post(['ID' => $cid2, 'post_content' => $para('Changed behind the back')]);
wp_set_current_user($ed2);
$out = McpReview::decide($rid3, true, '', $ed2);
ok(!is_wp_error($out) && $out['status'] === 'failed' && get_post($live)->post_content === $para('Published by review'), 'a copy changed after it was requested is not published: ' . json_encode($out['result'] ?? $out));
ok(in_array($state($cid2), ['changes_requested', 'draft'], true), 'and it is sent back');

// ---- The live page changed since the copy was made.
$as($ed, 'pub_editor', $s1);
$edit($cid2, 'Fourth change', 'Live page');
$rid4 = (string) call('POST', '/mcp/revisions/' . $cid2 . '/request-publish')->get_data()['request_id'];
wp_update_post(['ID' => $live, 'post_content' => $para('Live edited by someone else')]);
wp_set_current_user($ed2);
$out = McpReview::decide($rid4, true, '', $ed2);
ok(!is_wp_error($out) && $out['status'] === 'failed' && get_post($live)->post_content === $para('Live edited by someone else'), 'if the live page changed meanwhile, nothing overwrites it: ' . json_encode($out['result'] ?? $out));
wp_update_post(['ID' => $live, 'post_content' => $para('Published by review')]);

// ---- Withdrawn and expired requests leave the copy usable.
$cid3 = $open($live);
$as($ed, 'pub_editor', $s1);
if (get_post($cid3)->post_content === get_post($live)->post_content) { $edit($cid3, 'Withdraw me', 'Live page'); }
$rid5 = (string) call('POST', '/mcp/revisions/' . $cid3 . '/request-publish')->get_data()['request_id'];
$w = McpReview::withdraw($rid5, $ed);
ok(!is_wp_error($w) && $w['status'] === 'withdrawn' && $state($cid3) === 'changes_requested', 'withdrawing sends the copy back');
$rid6 = (string) call('POST', '/mcp/revisions/' . $cid3 . '/request-publish')->get_data()['request_id'];
$wpdb->query($wpdb->prepare('UPDATE ' . McpRuntime::reviewTable() . ' SET expires_at = %d WHERE id = %s', time() - 5, $rid6));
McpReview::expireDue();
ok($row($rid6)['status'] === 'expired' && $state($cid3) === 'in_review', 'an expired request leaves Extended in review (nobody was there to send it back)');
ok(call('GET', '/mcp/revisions/' . $cid3)->get_data()['editable'] === true, 'but our own expired request does not lock the copy');
$again = call('POST', '/mcp/revisions/' . $cid3 . '/request-publish');
ok($again->get_status() === 202 && $again->get_data()['request_id'] !== $rid6, 'and it can be requested again');
$rid7 = (string) $again->get_data()['request_id'];
ok(!array_key_exists('preview_url', $again->get_data()) && !str_contains(json_encode(call('GET', '/mcp/reviews')->get_data()), '_tlxp'), 'the signed preview link is never sent to the AI client');

// ---- A copy a person submitted in Extended is theirs: not ours to edit, send back or request over.
$as($ed, 'pub_editor', $s1);
$rid8 = call('POST', '/mcp/revisions/' . $cid3 . '/request-publish')->get_data(); $ridE = (string) $rid8['request_id'];
$wpdb->query($wpdb->prepare('UPDATE ' . McpRuntime::reviewTable() . ' SET status = %s, record = %s WHERE id = %s', 'expired', '', $ridE)); // our request ran out again
wp_set_current_user($admin);
TimberlandExtended\Revisions\Service::request_changes($cid3, 'human sends it back');
$hs = TimberlandExtended\Revisions\Service::submit($cid3); // a person submits it themselves
ok(!is_wp_error($hs) && $state($cid3) === 'in_review', 'setup: a person submitted the copy in Extended');
$as($ed, 'pub_editor', $s1);
$rv = call('GET', '/mcp/revisions/' . $cid3)->get_data();
ok($rv['editable'] === false, 'a copy a person submitted is not editable over MCP, even though an earlier request of ours expired');
ok(code(call('POST', '/mcp/revisions/' . $cid3 . '/request-publish')) === 'taipb_mcp_revision_state' && $state($cid3) === 'in_review', 'and asking does not send it back or take it over');
wp_set_current_user($admin); TimberlandExtended\Revisions\Service::request_changes($cid3, 'back to draft for the next step'); $as($ed, 'pub_editor', $s1);
// a copy that nothing was written to over MCP
wp_set_current_user($admin);
$other = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Other page', 'post_content' => $para('Other')]);
$byHand = (int) TimberlandExtended\Revisions\Service::create_or_resume($other, ['request_id' => 'hand-made'])['candidate'];
$as($ed, 'pub_editor', $s1);
ok($byHand > 0 && McpRevisions::touchedBy($byHand) === 0 && code(call('POST', '/mcp/revisions/' . $byHand . '/request-publish')) === 'taipb_mcp_not_touched', 'a copy MCP never wrote to is not put up for review from here');

// ---- Switches pulled after the request.
$as($ed, 'pub_editor', $s1);
$edit($cid3, 'Switch test', 'Live page');
$rid7 = (string) call('POST', '/mcp/revisions/' . $cid3 . '/request-publish')->get_data()['request_id'];
add_role('pub_nopublish', 'No publish', ['read' => true, 'edit_posts' => true, 'edit_pages' => true, 'edit_others_pages' => true, 'edit_published_pages' => true]);
$np = $mk('pub_nopublish_user', 'pub_nopublish');
ok(user_can($np, 'edit_post', $live) && !user_can($np, 'publish_pages'), 'setup: a role that can edit others\' published pages but not publish');
wp_set_current_user($np);
ok(is_wp_error(McpReview::decide($rid7, true, '', $np)) && McpReview::get($rid7, $np) instanceof WP_Error && $row($rid7)['status'] === 'pending', 'someone who can edit the page but not publish it cannot approve, or even see the request');
wp_set_current_user($ed2);
wp_set_current_user($admin); McpRevisions::set(false, $admin); wp_set_current_user($ed2);
$out = McpReview::decide($rid7, true, '', $ed2);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'taipb_mcp_revisions_off') && get_post($live)->post_content === $para('Published by review'), 'with the switch turned off a waiting request cannot make anything live');
wp_set_current_user($admin); McpRevisions::set(true, $admin);

// ---- Audit holds ids, never content.
$audit = (string) $wpdb->get_var('SELECT GROUP_CONCAT(detail) FROM ' . McpRuntime::auditTable() . " WHERE event LIKE 'review_%'");
ok(!str_contains($audit, 'Published by review') && !str_contains($audit, 'Live text'), 'the audit log holds no page content');

// ---- Housekeeping.
wp_set_current_user($admin); McpRevisions::set(false, $admin); remove_role('pub_nopublish');
echo "ALL OK\n";
