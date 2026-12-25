<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Editing PUBLISHED pages over MCP through
 * Timberland Extended's revision drafts, and the governance service Extended asks. Run with Extended available and with it absent.
 */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRevisionGovernance;
use TimberlandAIPageBuilder\McpRevisions;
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

add_role('rv_limited', 'Limited', ['read' => true, 'edit_posts' => true, 'edit_pages' => true]);
$opts = (array) get_option('taipb_settings', []); $origSettings = get_option('taipb_settings', false);
$opts['allowed_roles'] = array_values(array_unique(array_merge((array) TimberlandAIPageBuilder\Plugin::get_settings()['allowed_roles'], ['rv_limited']))); update_option('taipb_settings', $opts);
$ed = $mk('rev_editor', 'editor'); $lim = $mk('rev_limited_user', 'rv_limited');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
$connect = function (int $uid) use ($admin): string {
    wp_set_current_user($uid); McpAccess::request($uid); wp_set_current_user($admin); McpAccess::decide($uid, true, '', $admin);
    wp_set_current_user($uid); return McpAccess::createConnection($uid)['secret'];
};
$s1 = $connect($ed); $s2 = $connect($lim);
add_filter('application_password_is_api_request', '__return_true');
$as = function (int $uid, string $login, string $secret) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, $login, $secret); wp_set_current_user($uid); };
$as($ed, 'rev_editor', $s1);
wp_set_current_user($admin);
$live = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Live page', 'post_content' => $para('Live text')]);
$draftPage = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Only a draft', 'post_content' => $para('Draft text')]);
$as($ed, 'rev_editor', $s1);

// ---- Admin form: refusals (success redirects and exits, so it is proved in the browser run).
set_current_screen('dashboard');
add_filter('wp_die_handler', fn() => function ($message) { throw new RuntimeException(is_string($message) ? $message : 'died'); });
$formPost = function (array $p) { $_GET['page'] = TimberlandAIPageBuilder\McpAdmin::SLUG; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $p; try { TimberlandAIPageBuilder\McpAdmin::handle(); return 'returned'; } catch (RuntimeException $e) { return 'died'; } };
$blog = get_current_blog_id();
$form = fn(string $nonce, int $b): array => ['taipb_mcp' => 'revision_switch', 'subject' => 0, 'enabled' => '1', 'taipb_blog' => $b, '_taipb_nonce' => $nonce];
wp_set_current_user($ed);
ok($formPost($form(wp_create_nonce('taipb_mcp_revision_switch_0'), $blog)) === 'died' && !McpRevisions::configured(), 'a non-administrator cannot switch editing of published pages on, even with a valid nonce');
wp_set_current_user($admin);
ok($formPost($form('bad', $blog)) === 'died' && !McpRevisions::configured(), 'a bad nonce is refused');
ok($formPost($form(wp_create_nonce('taipb_mcp_revision_switch_0'), $blog + 1)) === 'died' && !McpRevisions::configured(), 'a form from another site is refused');
ok($formPost($form(wp_create_nonce('taipb_mcp_pattern_switch_0'), $blog)) === 'died' && !McpRevisions::configured(), 'the pattern switch\'s nonce cannot flip this switch');
$_POST = []; unset($_GET['page']); $_SERVER['REQUEST_METHOD'] = 'GET'; $GLOBALS['current_screen'] = null; remove_all_filters('wp_die_handler');
ob_start(); TimberlandAIPageBuilder\McpAdmin::render(); $screen = (string) ob_get_clean();
ok(str_contains($screen, 'Allow editing published pages over MCP'), 'the screen offers the switch');
$pagesBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page'");
$as($ed, 'rev_editor', $s1);

// ---- Off by default, whatever else is installed.
ok(McpRevisions::configured() === false && McpRevisions::enabled() === false && McpRevisions::usable() === false, 'editing published pages is off by default');
ok(code(call('POST', '/mcp/revisions/prepare', ['page_id' => $live])) === 'taipb_mcp_revisions_off' && code(call('GET', '/mcp/revisions/' . $live)) === 'taipb_mcp_revisions_off', 'both routes are refused while the switch is off');
ok(!in_array('prepare_revision', call('GET', '/mcp/site')->get_data()['tools'], true) && str_contains((string) call('GET', '/mcp/site')->get_data()['published_pages'], 'read-only'), 'site_info offers no revision tools and says published pages are read-only');
wp_set_current_user($admin); ok(McpRevisions::set(true, $admin) === true && McpRevisions::enabled() === true, 'an administrator turns the switch on');
$as($ed, 'rev_editor', $s1);

if (!$extended) {
    $r = call('POST', '/mcp/revisions/prepare', ['page_id' => $live]);
    ok(code($r) === 'taipb_mcp_revisions_unavailable' && $r->get_status() === 409 && str_contains((string) $r->get_data()['message'], 'Timberland Extended is not active'), 'without Extended the answer says so and nothing is created');
    ok(McpRevisions::usable() === false && !in_array('prepare_revision', call('GET', '/mcp/site')->get_data()['tools'], true), 'and no revision tool is offered');
    ok(str_contains((string) call('GET', '/mcp/site')->get_data()['published_pages'], 'Timberland Extended is not active'), 'site_info explains why');
    ok(get_post($live)->post_content === $para('Live text') && get_post($live)->post_status === 'publish', 'the live page is untouched');
    $svc = apply_filters('timberland_extended/governance/service', null);
    ok($svc instanceof McpRevisionGovernance, 'our governance service is registered (and is only ever called by Extended)');
    ok((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page'") === $pagesBefore, 'no extra posts appeared');
    wp_set_current_user($admin); remove_role('rv_limited'); McpRevisions::set(false, $admin); $origSettings === false ? delete_option('taipb_settings') : update_option('taipb_settings', $origSettings);
    echo "ALL OK\n";
    return;
}

// ---- Extended present but revision drafts switched off in Extended.
$extOpt = (array) get_option('timberland_extended_revisions', []);
update_option('timberland_extended_revisions', array_merge($extOpt, ['enabled' => false]));
$r = call('POST', '/mcp/revisions/prepare', ['page_id' => $live]);
ok(code($r) === 'taipb_mcp_revisions_unavailable' && str_contains((string) $r->get_data()['message'], 'Revision drafts are turned off'), 'with Extended\'s revision drafts off the answer says so');
ok(get_post_meta($live, '_tlx_rev_state', true) === '' && $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_tlx_rev_original'") === '0', 'nothing was created');
update_option('timberland_extended_revisions', array_merge($extOpt, ['enabled' => true]));
ok(McpRevisions::usable() === true && in_array('prepare_revision', call('GET', '/mcp/site')->get_data()['tools'], true), 'with both on the tools are offered');

// ---- Opening a revision draft.
$r = call('POST', '/mcp/revisions/prepare', ['page_id' => $live]); $d = $r->get_data();
ok($r->get_status() === 200 && $d['created'] === true && $d['state'] === 'draft' && $d['editable'] === true && $d['page_id'] === $live && $d['revision_id'] > 0 && $d['revision_id'] !== $live, 'a revision draft of a published page is opened');
$cid = (int) $d['revision_id'];
ok(get_post($cid)->post_status === 'draft' && get_post($cid)->post_content === $para('Live text') && (int) get_post($cid)->post_author === $ed, 'it is a draft copy owned by the requester');
ok(get_post($live)->post_status === 'publish' && get_post($live)->post_content === $para('Live text'), 'the live page is untouched');
ok(McpRevisions::touchedBy($cid) === $ed, 'it is marked as touched by MCP, for this person');
$again = call('POST', '/mcp/revisions/prepare', ['page_id' => $live])->get_data();
ok($again['created'] === false && $again['revision_id'] === $cid, 'asking again resumes the same draft');
ok(str_contains((string) $d['next'], 'You cannot make it live') && str_contains((string) $d['next'], 'request_publish_revision'), 'the answer tells the client it cannot make the change live, and how to ask');

// ---- What cannot be opened.
ok(code(call('POST', '/mcp/revisions/prepare', ['page_id' => $draftPage])) === 'taipb_mcp_not_published', 'a draft page is not a revision target (use prepare_draft)');
ok(code(call('POST', '/mcp/revisions/prepare', ['page_id' => $cid])) === 'taipb_mcp_is_revision', 'a revision draft itself is not a target; the answer points to prepare_draft');
ok(code(call('POST', '/mcp/revisions/prepare', ['page_id' => 999999])) === 'taipb_mcp_page_missing', 'a missing page is not found');
$post = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'A post']);
$pr = call('POST', '/mcp/revisions/prepare', ['page_id' => $post]);
ok($pr->get_status() === 200 && get_post_type((int) $pr->get_data()['revision_id']) === 'post', 'posts are covered too (parity with Extended); the post flow is tested in mcp-revision-posts.php');
wp_delete_post((int) $pr->get_data()['revision_id'], true);
$as($lim, 'rev_limited_user', $s2);
ok(code(call('POST', '/mcp/revisions/prepare', ['page_id' => $live])) === 'taipb_mcp_page_missing' && code(call('GET', '/mcp/revisions/' . $cid)) === 'taipb_mcp_page_missing', 'someone who may not edit the page cannot open or read its revision draft, and learns nothing about it');
$as($ed, 'rev_editor', $s1);

// ---- Reading it.
$rd = call('GET', '/mcp/revisions/' . $cid)->get_data();
ok($rd['revision_id'] === $cid && $rd['state'] === 'draft' && $rd['live_page_changed_since'] === false && $rd['changes'] === [] && !array_key_exists('preview_url', $rd) && $rd['page_fingerprint'] !== '', 'read_revision reports a draft with no changes yet');

// ---- Editing the copy through the ordinary draft tools.
$fp = $rd['page_fingerprint'];
$prep = call('POST', '/mcp/drafts/prepare', ['title' => 'Live page', 'markup' => $para('New text'), 'page_id' => $cid, 'fingerprint' => $fp]);
ok($prep->get_status() === 200 && $prep->get_data()['operation'] === 'update-draft', 'prepare_draft accepts the revision draft: ' . json_encode($prep->get_data()));
$ap = call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep->get_data()['prepared_id'], 'token' => $prep->get_data()['token']]);
ok($ap->get_status() === 200 && $ap->get_data()['post_id'] === $cid && $ap->get_data()['published'] === false, 'apply_draft saves into the revision draft');
ok(get_post($cid)->post_content === $para('New text') && get_post($live)->post_content === $para('Live text') && get_post($live)->post_status === 'publish', 'the copy changed; the live page did not');
$rd = call('GET', '/mcp/revisions/' . $cid)->get_data();
ok(count($rd['changes']) >= 1 && $rd['changes'][0]['changed_in_draft'] === true && str_contains((string) json_encode($rd['changes']), 'New text') && str_contains((string) json_encode($rd['changes']), 'Live text'), 'read_revision now shows the change against the live page');
// a stale fingerprint is still refused
$stale = call('POST', '/mcp/drafts/prepare', ['title' => 'Live page', 'markup' => $para('Again'), 'page_id' => $cid, 'fingerprint' => $fp]);
ok(code($stale) === 'taipb_mcp_stale', 'the fingerprint rule still applies to the revision draft');

// ---- The conversation path does not get this door.
ok((function () use ($cid) { try { TimberlandAIPageBuilder\DraftProposal::context($cid); return false; } catch (RuntimeException $e) { return $e->getMessage() === 'Only ordinary editable page drafts are supported.'; } })(), 'the conversation draft writer still refuses a revision draft');

// ---- Switch off again, or the draft no longer editable.
wp_set_current_user($admin); McpRevisions::set(false, $admin); $as($ed, 'rev_editor', $s1);
$fpOf = fn(int $id): string => TimberlandAIPageBuilder\McpRestController::fingerprint(get_post($id));
$fp2 = $fpOf($cid);
ok(code(call('POST', '/mcp/drafts/prepare', ['title' => 'Live page', 'markup' => $para('x'), 'page_id' => $cid, 'fingerprint' => $fp2])) === 'taipb_mcp_revisions_off', 'with the switch off the revision draft cannot be edited over MCP');
wp_set_current_user($admin); McpRevisions::set(true, $admin); $as($ed, 'rev_editor', $s1);
$prep2 = call('POST', '/mcp/drafts/prepare', ['title' => 'Live page', 'markup' => $para('Third'), 'page_id' => $cid, 'fingerprint' => $fp2]);
wp_set_current_user($admin); McpRevisions::set(false, $admin); $as($ed, 'rev_editor', $s1);
ok(code(call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep2->get_data()['prepared_id'], 'token' => $prep2->get_data()['token']])) === 'taipb_mcp_revisions_off' && get_post($cid)->post_content === $para('New text'), 'a change prepared earlier is refused at apply if the switch went off meanwhile');
wp_set_current_user($admin); McpRevisions::set(true, $admin); $as($ed, 'rev_editor', $s1);
$ext = '\\TimberlandExtended\\Revisions\\Service';
$sub = $ext::submit($cid); ok(!is_wp_error($sub), 'the draft is submitted for review in Extended (a person\'s step)');
ok(code(call('POST', '/mcp/drafts/prepare', ['title' => 'Live page', 'markup' => $para('x'), 'page_id' => $cid, 'fingerprint' => $fpOf($cid)])) === 'taipb_mcp_revision_state', 'while it is in review it cannot be edited over MCP');
ok(call('GET', '/mcp/revisions/' . $cid)->get_data()['editable'] === false, 'read_revision says it is not editable');

// ---- Review 59: marks are set only after every check, never on a bare resume, and the flag cannot outlive the revision draft.
wp_set_current_user($admin);
$handLive = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Hand page', 'post_content' => $para('Hand live')]);
$handCid = (int) $ext::create_or_resume($handLive)['candidate'];
$as($ed, 'rev_editor', $s1);
$res = call('POST', '/mcp/revisions/prepare', ['page_id' => $handLive])->get_data();
ok($res['created'] === false && $res['revision_id'] === $handCid && McpRevisions::touchedBy($handCid) === 0, 'resuming someone else\'s revision draft over MCP does not mark it');
$hp = call('POST', '/mcp/drafts/prepare', ['title' => 'Hand page', 'markup' => $para('By MCP'), 'page_id' => $handCid, 'fingerprint' => $fpOf($handCid)])->get_data();
ok(McpRevisions::touchedBy($handCid) === 0, 'preparing a change does not mark it either');
ok(code(call('POST', '/mcp/drafts/apply', ['prepared_id' => $hp['prepared_id'], 'token' => str_repeat('0', 64)])) === 'taipb_mcp_token' && McpRevisions::touchedBy($handCid) === 0 && get_post($handCid)->post_content === $para('Hand live'), 'an apply with a wrong token neither writes nor marks');
ok(call('POST', '/mcp/drafts/apply', ['prepared_id' => $hp['prepared_id'], 'token' => $hp['token']])->get_status() === 200 && McpRevisions::touchedBy($handCid) === $ed, 'a real apply writes and then marks it');
// a stored revision flag on something that is no longer a revision draft is refused at apply
$hp2 = call('POST', '/mcp/drafts/prepare', ['title' => 'Hand page', 'markup' => $para('Again'), 'page_id' => $handCid, 'fingerprint' => $fpOf($handCid)])->get_data();
$savedOrig = get_post_meta($handCid, '_tlx_rev_original', true);
delete_post_meta($handCid, '_tlx_rev_original');
$stale = call('POST', '/mcp/drafts/apply', ['prepared_id' => $hp2['prepared_id'], 'token' => $hp2['token']]);
ok(in_array(code($stale), ['taipb_mcp_stale', 'taipb_mcp_refused'], true) && get_post($handCid)->post_content === $para('By MCP'), 'a prepared revision change is refused once the post is no longer a revision draft');
update_post_meta($handCid, '_tlx_rev_original', $savedOrig);
// reading needs the live page too
$block = function ($caps, $cap, $user, $args) use ($live, $ed) { return ($cap === 'edit_post' && (int) ($args[0] ?? 0) === $live && (int) $user === $ed) ? ['do_not_allow'] : $caps; };
add_filter('map_meta_cap', $block, 10, 4);
$as($ed, 'rev_editor', $s1);
ok(code(call('GET', '/mcp/revisions/' . $cid)) === 'taipb_mcp_page_missing' && code(call('POST', '/mcp/revisions/prepare', ['page_id' => $live])) === 'taipb_mcp_page_missing', 'someone who can still edit the copy but lost the live page cannot read it or reopen it');
remove_filter('map_meta_cap', $block, 10);
$as($ed, 'rev_editor', $s1);
// odd values are shown as text, not as errors
update_post_meta($cid, 'weird', ['a' => ['b' => 1]]);
ok(is_array(call('GET', '/mcp/revisions/' . $cid)->get_data()['changes']), 'a revision draft with array-valued data still reads');
delete_post_meta($cid, 'weird');
// the clean-up query removes the marks and nothing else
update_option('taipb_mcp_rev_777', 1, false);
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('taipb_mcp_rev_') . '%'));
ok(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/uninstall.php'), "esc_like('taipb_mcp_rev_')"), 'the real uninstall file uses the same query');
$unin = (string) file_get_contents(dirname(__DIR__, 2) . '/uninstall.php');
foreach (['taipb_figma_token', 'taipb_design_reader_key', 'taipb_gap_log', 'taipb_curated_overrides', 'taipb_trusted_build_records', 'taipb_settings', 'taipb_mcp_settings'] as $optName) {
    ok(str_contains($unin, "'" . $optName . "'"), 'uninstall removes the option ' . $optName);
}
$left = fn(string $like): int => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $like));
ok($left($wpdb->esc_like('taipb_mcp_rev_') . '%') === 0 && $left('taipb_mcp_revision_writes') === 1, 'the uninstall query removes the marks and leaves the switch alone');
wp_cache_flush();
McpRevisions::touch($cid, $ed);
wp_set_current_user($admin);

// A refusal under the write lock leaves no mark that this call added.
wp_set_current_user($admin);
$fresh = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Fresh page', 'post_content' => $para('Fresh live')]);
$freshC = (int) $ext::create_or_resume($fresh)['candidate'];
$as($ed, 'rev_editor', $s1);
$fp3 = $fpOf($freshC);
$pp = call('POST', '/mcp/drafts/prepare', ['title' => 'Fresh page', 'markup' => $para('Fresh new'), 'page_id' => $freshC, 'fingerprint' => $fp3])->get_data();
$wpdb->insert(TimberlandAIPageBuilder\ConversationStore::draftTable(), ['request_key' => hash('sha256', $ed . ':' . strtolower($pp['prepared_id'])), 'digest' => 'someone-elses-digest', 'created_at' => time()]);
$rj = call('POST', '/mcp/drafts/apply', ['prepared_id' => $pp['prepared_id'], 'token' => $pp['token']]);
ok(code($rj) === 'taipb_request_reused' && McpRevisions::touchedBy($freshC) === 0 && get_post($freshC)->post_content === $para('Fresh live'), 'a refusal under the write lock leaves no mark and no change');
// the state changing between prepare and apply
$pq = call('POST', '/mcp/drafts/prepare', ['title' => 'Fresh page', 'markup' => $para('Fresh newer'), 'page_id' => $freshC, 'fingerprint' => $fp3])->get_data();
$ext::submit($freshC);
ok(code(call('POST', '/mcp/drafts/apply', ['prepared_id' => $pq['prepared_id'], 'token' => $pq['token']])) === 'taipb_mcp_revision_state' && McpRevisions::touchedBy($freshC) === 0 && get_post($freshC)->post_content === $para('Fresh live'), 'a draft sent to review after it was prepared is refused at apply, unmarked and unchanged');
// through the review queue, with the switch turned off before a person decides
wp_set_current_user($admin); ok(!is_wp_error($ext::request_changes($freshC, 'back to draft')), 'a reviewer sends it back for changes');
$as($ed, 'rev_editor', $s1);
$pr = call('POST', '/mcp/drafts/prepare', ['title' => 'Fresh page', 'markup' => $para('Fresh queued'), 'page_id' => $freshC, 'fingerprint' => $fpOf($freshC)])->get_data();
wp_set_current_user($admin); TimberlandAIPageBuilder\McpReview::setRequired(true, $admin); $as($ed, 'rev_editor', $s1);
$filed = call('POST', '/mcp/drafts/apply', ['prepared_id' => $pr['prepared_id'], 'token' => $pr['token']]);
ok($filed->get_status() === 202 && get_post($freshC)->post_content === $para('Fresh live'), 'with review required a revision change is filed, not written');
wp_set_current_user($admin); McpRevisions::set(false, $admin);
$decided = TimberlandAIPageBuilder\McpReview::decide((string) $filed->get_data()['request_id'], true, '', $admin);
ok(!is_wp_error($decided) && $decided['status'] === 'failed' && get_post($freshC)->post_content === $para('Fresh live') && McpRevisions::touchedBy($freshC) === 0, 'approving it after the switch went off fails safely: nothing written, nothing marked');
McpRevisions::set(true, $admin); TimberlandAIPageBuilder\McpReview::setRequired(false, $admin); $as($ed, 'rev_editor', $s1);

// ---- The governance service.
$svc = apply_filters('timberland_extended/governance/service', null);
ok($svc instanceof McpRevisionGovernance && $svc->contract_version() === 1 && $svc->policy_version() === McpRevisionGovernance::POLICY, 'our service is registered, contract version 1, fixed policy version');
ok($svc->covers(['original_id' => $live, 'candidate_id' => $cid, 'post_type' => 'page']) === true, 'it covers a revision draft MCP touched while the switch is on');
wp_set_current_user($admin); McpRevisions::set(false, $admin);
ok($svc->covers(['original_id' => $live, 'candidate_id' => $cid, 'post_type' => 'page']) === false, 'and covers nothing while the switch is off');
McpRevisions::set(true, $admin);
$q = ['original_id' => $live, 'candidate_id' => $cid, 'candidate_fingerprint' => 'abc', 'policy_version' => McpRevisionGovernance::POLICY];
ok($svc->approval_valid($q) === false, 'no approval is valid by default');
$yes = fn(array $query, int $user, string $fp = 'abc') => McpRevisionGovernance::granting($live, $cid, $fp, $user, fn() => $svc->approval_valid($query));
ok($yes($q, $ed) === false, 'a grant for another person is not valid for the signed-in one');
wp_set_current_user($admin);
ok($yes($q, $admin) === true, 'a grant is valid for the exact original, revision draft, fingerprint and signed-in person');
ok($yes(array_merge($q, ['candidate_fingerprint' => 'abd']), $admin) === false && $yes(array_merge($q, ['candidate_id' => $cid + 1]), $admin) === false && $yes(array_merge($q, ['original_id' => $live + 1]), $admin) === false && $yes(array_merge($q, ['policy_version' => 'other']), $admin) === false, 'any other fingerprint, id or policy version is refused');
ok($svc->approval_valid($q) === false, 'and the grant is gone once the step ends');
ok(McpRevisionGovernance::granting($live, $cid, '', $admin, fn() => $svc->approval_valid(array_merge($q, ['candidate_fingerprint' => '']))) === false, 'an empty fingerprint is never valid');

// ---- Extended's final gate with our service (the review step wires the person's approval to this in the next slice).
wp_set_current_user($admin);
$g = $ext::get($cid); ok(!is_wp_error($g), 'the review draft reads');
$ap2 = $ext::approve($cid, 'ok', (string) $g['fingerprint']); ok(!is_wp_error($ap2), 'a person approves it in Extended (administrator)');
$fail = $ext::apply($cid);
ok(err($fail) === 'tlx_revision_governance_approval_missing' && get_post($live)->post_content === $para('Live text'), 'applying without our approval on record is refused and the live page is untouched');
$fpFull = (string) $ext::get($cid)['fingerprint'];
$done = McpRevisionGovernance::granting($live, $cid, $fpFull, $admin, fn() => $ext::apply($cid));
ok(!is_wp_error($done) && get_post($live)->post_content === $para('New text') && get_post($live)->post_status === 'publish', 'with exactly that approval on record the change goes live');
$ev = array_map(fn($r) => $r['event'], '\\TimberlandExtended\\Revisions\\Ledger'::for_candidate($cid));
ok(in_array('apply_refused', $ev, true) && in_array('applied', $ev, true), 'Extended\'s evidence holds both the refusal and the apply');

// ---- A revision draft made by hand in Extended keeps Extended's own review (and today's blocked state is repaired).
wp_set_current_user($admin);
$hand = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'By hand', 'post_content' => $para('Hand live')]);
$made = $ext::create_or_resume($hand); $hid = (int) $made['candidate'];
wp_update_post(['ID' => $hid, 'post_content' => $para('Hand new')]);
ok(McpRevisions::touchedBy($hid) === 0 && $svc->covers(['original_id' => $hand, 'candidate_id' => $hid, 'post_type' => 'page']) === false, 'a revision draft nobody opened through MCP is not covered');
ok(!is_wp_error($ext::submit($hid)) && !is_wp_error($ext::approve($hid, 'ok', (string) $ext::get($hid)['fingerprint'])), 'it is submitted and approved by people in Extended');
$byHand = $ext::apply($hid);
ok(!is_wp_error($byHand) && get_post($hand)->post_content === $para('Hand new'), 'and Extended\'s own review applies it: with our service present, people are no longer blocked');

// ---- Housekeeping.
$mark = $cid;
wp_delete_post($cid, true);
ok(McpRevisions::touchedBy($mark) === 0, 'deleting a revision draft forgets its mark');
$ev2 = $wpdb->get_col("SELECT event FROM " . McpRuntime::auditTable() . " WHERE event LIKE 'revision_%'");
ok(count(array_diff(['revision_writes_on', 'revision_writes_off', 'revision_prepared'], $ev2)) === 0, 'the switch and opening a revision draft are audited');
ok(!str_contains(implode(' ', $wpdb->get_col("SELECT detail FROM " . McpRuntime::auditTable() . " WHERE event LIKE 'revision_%'")), 'Live text'), 'the audit holds ids only, never content');

wp_set_current_user($admin); remove_role('rv_limited'); McpRevisions::set(false, $admin); update_option('timberland_extended_revisions', $extOpt); $origSettings === false ? delete_option('taipb_settings') : update_option('taipb_settings', $origSettings);
echo "ALL OK\n";
