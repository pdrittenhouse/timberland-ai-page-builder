<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Revision drafts of POSTS over MCP (parity with Timberland Extended, which covers pages and posts): finding a post, opening a revision draft, editing it,
 * asking for it to go live, and the approval by someone who may publish that post (an author may approve their own post). Needs Extended.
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
$extended = class_exists('\\TimberlandExtended\\Revisions\\Service');
echo $extended ? "MODE: Extended available\n" : "MODE: Extended absent\n";



if (!$extended) { echo "SKIPPED: Timberland Extended is not available in this run\n"; return; }
// authors may use MCP only if an administrator allows their role (as before); this test does that.
$st = (array) get_option('taipb_settings', []); $origSettings = get_option('taipb_settings', false);
$st['allowed_roles'] = array_values(array_unique(array_merge((array) TimberlandAIPageBuilder\Plugin::get_settings()['allowed_roles'], ['author'])));
update_option('taipb_settings', $st);
update_option('timberland_extended_revisions', array_merge((array) get_option('timberland_extended_revisions', []), ['enabled' => true, 'separate_reviewer' => false]));
$ed = $mk('pp_editor', 'editor'); $au = $mk('pp_author', 'author'); $au2 = $mk('pp_author2', 'author'); $co = $mk('pp_contrib', 'contributor');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin); McpRevisions::set(true, $admin);
$connect = function (int $uid) use ($admin): string {
    wp_set_current_user($uid); McpAccess::request($uid); wp_set_current_user($admin); McpAccess::decide($uid, true, '', $admin);
    wp_set_current_user($uid); return McpAccess::createConnection($uid)['secret'];
};
add_filter('application_password_is_api_request', '__return_true');
$as = function (int $uid, string $login, string $secret) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, $login, $secret); wp_set_current_user($uid); };
$sEd = $connect($ed); $sAu = $connect($au);
ok(is_string($sAu) && McpRuntime::eligible($au) === true, 'an author whose role is allowed is eligible for MCP while posts are open');
wp_set_current_user($admin); McpRevisions::set(false, $admin); // posts are only offered with the switch on
ok(McpRuntime::eligible($au) === false && McpRevisions::mayUseSurface($au) === false, 'and is not eligible once the switch is off: authors never get the surface for pages alone');
wp_set_current_user($admin);
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';
$edPost = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Editor post', 'post_content' => $para('Editor post live'), 'post_author' => $ed]);
$auPost = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Author post', 'post_content' => $para('Author post live'), 'post_author' => $au]);
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'A page', 'post_content' => $para('Page live')]);

// ---- Posts are not offered while the switch is off.
$as($ed, 'pp_editor', $sEd);
ok(code(call('GET', '/mcp/pages', ['type' => 'post'])) === 'taipb_mcp_type_off' && McpRevisions::postsOpen() === false, 'with the switch off, posts are not offered (find_pages type=post is refused)');
wp_set_current_user($admin); McpRevisions::set(true, $admin);
ok(McpRevisions::types() === ['page', 'post'] && McpRevisions::postsOpen() === true, 'with it on, Extended\'s types (page, post) are ours too');
$as($ed, 'pp_editor', $sEd);
$found = call('GET', '/mcp/pages', ['type' => 'post', 'status' => 'publish'])->get_data();
ok(in_array($edPost, array_column($found['pages'], 'id'), true) && str_contains((string) $found['scope'], 'Posts'), 'an editor finds published posts');

// ---- An editor: open, edit, ask, and a different person approves.
$r = call('POST', '/mcp/revisions/prepare', ['page_id' => $edPost]); $d = $r->get_data();
ok($r->get_status() === 200 && $d['created'] === true && get_post_type($d['revision_id']) === 'post', 'a revision draft of a post is opened');
$cid = (int) $d['revision_id'];
$rp = call('GET', '/mcp/pages/' . $cid);
ok($rp->get_status() === 200 && str_contains((string) json_encode($rp->get_data()), 'Editor post live'), 'read_page reads the revision draft of a post');
ok(code(call('GET', '/mcp/pages/' . $edPost)) === 'taipb_mcp_page_missing', 'but read_page still refuses the live post itself (pages and revision drafts only)');
$fp = $rp->get_data()['fingerprint'];
$prep = call('POST', '/mcp/drafts/prepare', ['title' => 'Editor post', 'markup' => $para('Editor post new'), 'page_id' => $cid, 'fingerprint' => $fp]);
ok($prep->get_status() === 200, 'prepare_draft accepts a post\'s revision draft: ' . json_encode($prep->get_data()));
$ap = call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep->get_data()['prepared_id'], 'token' => $prep->get_data()['token']]);
ok($ap->get_status() === 200 && get_post($cid)->post_content === $para('Editor post new') && get_post($edPost)->post_content === $para('Editor post live'), 'apply_draft saves into the copy; the live post is untouched: ' . json_encode($ap->get_data()));
$q = call('POST', '/mcp/revisions/' . $cid . '/request-publish');
ok($q->get_status() === 202 && $q->get_data()['status'] === 'pending' && $q->get_data()['target_id'] === $edPost, 'asking files a request for the post');
$rid = (string) $q->get_data()['request_id'];
wp_set_current_user($au);
ok(is_wp_error(McpReview::decide($rid, true, '', $au)), 'an author cannot approve an editor\'s post (no edit-others)');
wp_set_current_user($co);
ok(is_wp_error(McpReview::decide($rid, true, '', $co)), 'a contributor cannot approve it either');
wp_set_current_user($admin);
$out = McpReview::decide($rid, true, '', $admin);
ok(!is_wp_error($out) && $out['status'] === 'approved' && get_post($edPost)->post_content === $para('Editor post new') && get_post($edPost)->post_status === 'publish', 'an administrator approves; the post goes live: ' . json_encode($out['result'] ?? $out));

// ---- An author: their own post, requested and approved by themselves; pages stay out of reach.
$as($au, 'pp_author', $sAu);
ok(McpRevisions::mayUseSurface($au) === true && McpAdmin::mayOpen($au) === true, 'an author (allowed by role) may use MCP and open the screen once posts are open');
ok(code(call('POST', '/mcp/revisions/prepare', ['page_id' => $page])) === 'taipb_mcp_page_missing', 'an author cannot open a revision draft of a page');
ok(code(call('POST', '/mcp/revisions/prepare', ['page_id' => $edPost])) === 'taipb_mcp_page_missing', 'nor of someone else\'s post');
$r = call('POST', '/mcp/revisions/prepare', ['page_id' => $auPost]); $d = $r->get_data();
ok($r->get_status() === 200 && get_post_type($d['revision_id']) === 'post', 'an author opens a revision draft of their own post');
$acid = (int) $d['revision_id'];
$fp = call('GET', '/mcp/pages/' . $acid)->get_data()['fingerprint'];
$prep = call('POST', '/mcp/drafts/prepare', ['title' => 'Author post', 'markup' => $para('Author post new'), 'page_id' => $acid, 'fingerprint' => $fp]);
$ap = call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep->get_data()['prepared_id'], 'token' => $prep->get_data()['token']]);
ok($prep->get_status() === 200 && $ap->get_status() === 200 && get_post($acid)->post_content === $para('Author post new'), 'the author edits their copy: ' . json_encode($ap->get_data()));
$q = call('POST', '/mcp/revisions/' . $acid . '/request-publish'); $arid = (string) $q->get_data()['request_id'];
ok($q->get_status() === 202, 'and asks for it to go live: ' . json_encode($q->get_data()));
wp_set_current_user($au2);
ok(is_wp_error(McpReview::decide($arid, true, '', $au2)) && McpReview::listFor($au2, 10) === [], 'another author cannot see or approve it');
wp_set_current_user($au);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen, 'Approve and publish') && str_contains($screen, 'Author post new'), 'the author sees their own request on the screen with Approve and publish');
ok(str_contains($screen, 'class="taipb-compare"') && substr_count($screen, '<iframe') === 2 && str_contains($screen, 'sandbox="allow-scripts"') && !str_contains($screen, 'allow-same-origin') && str_contains($screen, 'Live page (what visitors get now)') && str_contains($screen, 'Nothing here compares the two for you'), 'the screen offers the live page and the revision draft side by side, in sandboxed frames, saying nothing is compared for the person');
$listed = call('GET', '/mcp/reviews')->get_data(); $one = call('GET', '/mcp/reviews/' . $arid)->get_data();
$rows = (array) ($listed['requests'] ?? []);
ok(str_contains($screen, '_tlxp') && str_contains($screen, 'tlx_revpreview'), 'positive control: the person\'s screen does carry the signed preview address');
ok($rows !== [] && ($one['request_id'] ?? '') === $arid && !isset($q->get_data()['live_url']) && !isset($q->get_data()['preview_url']) && !isset($rows[0]['preview_url']) && !isset($rows[0]['live_url']) && !isset($one['preview_url']) && !isset($one['live_url']) && !str_contains(json_encode([$q->get_data(), $listed, $one]), '_tlxp') && !str_contains(json_encode([$q->get_data(), $listed, $one]), 'tlx_revpreview'), 'and neither address reaches the AI client (request, list or single review)');
$rv = call('GET', '/mcp/revisions/' . $acid)->get_data();
ok(($rv['revision_id'] ?? 0) === $acid && !array_key_exists('preview_url', $rv) && !str_contains(json_encode($rv), '_tlxp'), 'read_revision leaves the signed preview address out too');
$tid = (int) McpReview::listFor($au, 5)[0]['target_id']; $was = get_post_status($tid); $fp0 = (string) (call('GET', '/mcp/revisions/' . $acid)->get_data()['page_fingerprint'] ?? '');
wp_update_post(['ID' => $tid, 'post_status' => 'draft']); $v = McpReview::listFor($au, 5)[0];
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $scr2 = (string) ob_get_clean(); unset($_GET['page']);
wp_update_post(['ID' => $tid, 'post_status' => $was]);
ok(($v['live_url'] ?? 'x') === '' && str_contains($scr2, 'no longer published') && !str_contains($scr2, 'Live page (what visitors get now)'), 'a target that is not published has no live address or live frame, and the screen says approving will not work');
ok($fp0 !== '' && get_post_status($tid) === $was && call('GET', '/mcp/revisions/' . $acid)->get_data()['page_fingerprint'] === $fp0, 'and putting it back leaves the revision draft unchanged');

$out = McpReview::decide($arid, true, 'self', $au);
ok(!is_wp_error($out) && $out['status'] === 'approved' && get_post($auPost)->post_content === $para('Author post new'), 'an author may approve their own post (WordPress lets them publish it): ' . json_encode($out['result'] ?? $out));
$m = (array) $wpdb->get_results('SELECT actor FROM ' . TimberlandExtended\Revisions\Ledger::table() . " WHERE candidate_id = $acid AND event = 'approved'", ARRAY_A);
ok((int) ($m[0]['actor'] ?? 0) === $au, 'Extended records the author as the approver');

// ---- The wider surface is for post revisions only: an allowed author gets nothing else.
$as($au, 'pp_author', $sAu);
foreach (['/mcp/patterns', '/mcp/media', '/mcp/blocks', '/mcp/patterns/item'] as $route) {
    ok(code(call('GET', $route, ['source' => 'synced', 'id' => '1'])) === 'taipb_mcp_pages_only', "an author is refused $route (needs edit_pages)");
}
foreach (['/mcp/patterns/prepare' => ['kind' => 'create'], '/mcp/patterns/apply' => ['prepared_id' => 'x', 'token' => 'y'], '/mcp/figma/inspect' => ['url' => 'https://www.figma.com/design/abc/x'], '/mcp/validate' => ['markup' => $para('x')]] as $route => $params) {
    ok(code(call('POST', $route, $params)) === 'taipb_mcp_pages_only', "an author is refused $route (needs edit_pages)");
}
$np = call('POST', '/mcp/drafts/prepare', ['title' => 'New page by author', 'markup' => $para('x')]);
ok($np->get_status() >= 400, 'an author cannot prepare a new page draft: ' . json_encode($np->get_data()));
$lp = call('GET', '/mcp/pages', ['type' => 'page'])->get_data();
ok(($lp['pages'] ?? []) === [], 'find_pages type=page lists nothing for an author');
ok(code(call('GET', '/mcp/pages/' . $page)) !== '' , 'read_page of a page is refused for an author');
$rowPat = ['kind' => 'pattern', 'op' => 'create', 'requester_id' => $ed, 'target_id' => 0];
ok(McpReview::canDecide($au, ['kind' => 'pattern', 'op' => 'create', 'requester_id' => $au, 'target_id' => 0, 'status' => 'pending']) === false && McpReview::canDecide($au, ['kind' => 'draft', 'op' => 'create', 'requester_id' => $au, 'target_id' => 0]) === false, 'an author cannot decide a pattern or page-draft request, not even their own');
// Extended's revision drafts off: authors lose the surface.
wp_set_current_user($admin);
update_option('timberland_extended_revisions', array_merge((array) get_option('timberland_extended_revisions', []), ['enabled' => false]));
ok(McpRevisions::postsOpen() === false && McpRuntime::eligible($au) === false, 'with Extended\'s revision drafts off, an author is not eligible');
update_option('timberland_extended_revisions', array_merge((array) get_option('timberland_extended_revisions', []), ['enabled' => true]));

// ---- With Extended's "different reviewer" rule on, an author cannot approve what they submitted.
update_option('timberland_extended_revisions', array_merge((array) get_option('timberland_extended_revisions', []), ['separate_reviewer' => true]));
$as($au, 'pp_author', $sAu);
$cid3 = (int) call('POST', '/mcp/revisions/prepare', ['page_id' => $auPost])->get_data()['revision_id'];
$fp = call('GET', '/mcp/pages/' . $cid3)->get_data()['fingerprint'];
$prep = call('POST', '/mcp/drafts/prepare', ['title' => 'Author post', 'markup' => $para('Author post again'), 'page_id' => $cid3, 'fingerprint' => $fp]);
call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep->get_data()['prepared_id'], 'token' => $prep->get_data()['token']]);
$rid3 = (string) call('POST', '/mcp/revisions/' . $cid3 . '/request-publish')->get_data()['request_id'];
wp_set_current_user($au);
$out = McpReview::decide($rid3, true, '', $au);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'tlx_revision_self_review') && get_post($auPost)->post_content === $para('Author post new'), 'Extended\'s different-reviewer rule still applies to an author (the live post is unchanged)');

// ---- Contributors and pages stay as they were.
$as($ed, 'pp_editor', $sEd);
ok(call('GET', '/mcp/pages', ['type' => 'post'])->get_status() === 200, 'an editor still lists posts');
ok(McpRevisions::mayUseSurface($co) === false, 'a contributor cannot use the surface (cannot edit published posts)');

// ---- Housekeeping.
wp_set_current_user($admin); McpRevisions::set(false, $admin);
$origSettings === false ? delete_option('taipb_settings') : update_option('taipb_settings', $origSettings);
echo "ALL OK\n";
