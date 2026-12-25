<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Changing the PAGE TEMPLATE of an existing page over MCP by request (Phase 10, S2): a person sees the old and the new template and approves. Works with or without Timberland Extended.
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


// The theme offers two extra templates (injected, so this does not depend on the theme's files).
$tpl = static function (array $t): array { return $t + ['tpl-centered.php' => 'Centered', 'tpl-simple.php' => 'Simple']; };
add_filter('theme_page_templates', $tpl);
wp_set_current_user($admin);
$live = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Template target', 'post_content' => $para('body one')]);
$ask = fn(int $id, string $t) => call('POST', "/mcp/pages/$id/request-template", ['template' => $t]);
$render = function () use ($admin): string { wp_set_current_user($admin); ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $s = (string) ob_get_clean(); unset($_GET['page']); return $s; };
$as($ed, 'pd_editor', $sEd);
$modBefore = (string) get_post($live)->post_modified_gmt; $contentBefore = (string) get_post($live)->post_content;

// ---- What the client can see and ask for.
$rp = call('GET', '/mcp/pages/' . $live)->get_data();
ok(($rp['template_now'] ?? '') === 'default' && isset($rp['templates_offered']['tpl-centered.php']) && ($rp['templates_offered']['default'] ?? '') !== '', 'read_page says which template the page uses and which ones the theme offers');
ok(code($ask($live, 'tpl-nope.php')) === 'taipb_mcp_template_unknown' && str_contains((string) json_encode(call('POST', "/mcp/pages/$live/request-template", ['template' => 'tpl-nope.php'])->get_data()), 'tpl-centered.php'), 'a template the theme does not offer is refused, and the ones it offers are named');
ok(code($ask($live, 'default')) === 'taipb_mcp_template_same', 'asking for the template the page already uses is refused');
ok(code($ask(999999, 'tpl-simple.php')) === 'taipb_mcp_page_missing', 'a missing page is refused');
ok(code(call('POST', "/mcp/pages/$live/request-template", ['template' => ''])) !== '' && get_page_template_slug($live) === '', 'an empty template is refused');
wp_set_current_user($admin); $trashed = wp_insert_post(['post_type' => 'page', 'post_status' => 'trash', 'post_title' => 'Gone', 'post_content' => $para('x')]);
$as($ed, 'pd_editor', $sEd);
ok(code($ask($trashed, 'tpl-simple.php')) === 'taipb_mcp_template_state', 'a trashed page is refused');

// ---- Filing: a request, nothing changed.
$q = $ask($live, 'tpl-centered.php'); $d = $q->get_data();
ok($q->get_status() === 202 && $d['status'] === 'pending' && $d['kind'] === 'template' && $d['template'] === 'tpl-centered.php' && $d['template_before'] === 'default' && str_contains((string) $d['summary'], 'Centered') && str_contains((string) $d['summary'], 'Default template'), 'asking files a request that names the old and the new template');
ok(get_page_template_slug($live) === '' && (string) get_post($live)->post_modified_gmt === $modBefore, 'filing changes nothing on the page');
$rid = (string) $d['request_id'];
ok($ask($live, 'tpl-centered.php')->get_data()['request_id'] === $rid, 'asking again returns the same request');
$q2 = $ask($live, 'tpl-simple.php');
ok($q2->get_data()['request_id'] !== $rid && McpReview::get($rid, $ed)['status'] === 'withdrawn', 'a different template is a different request; the earlier one is taken back');
$rid = (string) $q2->get_data()['request_id'];
foreach (['/mcp/reviews/' . $rid . '/approve', '/mcp/reviews/' . $rid . '/decide'] as $route) { ok(in_array(call('POST', $route)->get_status(), [404, 405], true), "no MCP route approves ($route)"); }
ok(is_wp_error(McpReview::decide($rid, true, '', $co)) && McpReview::listFor($co, 10) === [], 'a contributor cannot see or approve it');

// ---- A plain publish request and a template request on the same page do not collide.
$pubPage = $make('Both kinds', 'x'); wp_set_current_user($admin); wp_update_post(['ID' => $pubPage, 'post_status' => 'publish']); $as($ed, 'pd_editor', $sEd);
ok($ask($pubPage, 'tpl-simple.php')->get_status() === 202, 'a template request can be filed for a page that MCP wrote and that is now live');

// ---- The screen.
$screen = $render();
ok(str_contains($screen, 'This CHANGES how a page is laid out') && str_contains($screen, 'Simple') && str_contains($screen, 'Default template') && str_contains($screen, 'on a page that is LIVE') && str_contains($screen, 'Approve and change template') && str_contains($screen, 'change a page&#39;s template'), 'the screen says it changes the layout of a live page, shows before and after, and offers Approve and change template');
ok(!str_contains($screen, 'taipb-compare') || substr_count($screen, 'taipb-compare') === 0, 'a template change shows no side-by-side frames (there is nothing to compare before approving)');

// ---- Changes between asking and approving: nothing is written.
$as($ed, 'pd_editor', $sEd);
$prep = call('POST', '/mcp/drafts/prepare', ['title' => 'Template target', 'markup' => $para('body two'), 'page_id' => $live, 'fingerprint' => call('GET', '/mcp/pages/' . $live)->get_data()['fingerprint']]);
wp_set_current_user($admin); wp_update_post(['ID' => $live, 'post_content' => $para('body two')]); // the page changes after the request
$out = McpReview::decide($rid, true, '', $admin);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'taipb_mcp_template_changed') && get_page_template_slug($live) === '', 'a page changed after the request is not given the template');
$as($ed, 'pd_editor', $sEd); $rid = (string) $ask($live, 'tpl-simple.php')->get_data()['request_id'];
remove_filter('theme_page_templates', $tpl); // the theme stops offering it
wp_set_current_user($admin); $out = McpReview::decide($rid, true, '', $admin);
add_filter('theme_page_templates', $tpl);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'taipb_mcp_template_unknown') && get_page_template_slug($live) === '', 'a template the theme no longer offers is not applied');

// ---- Approval.
$as($ed, 'pd_editor', $sEd); $rid = (string) $ask($live, 'tpl-simple.php')->get_data()['request_id'];
$contentNow = (string) get_post($live)->post_content; $nameNow = (string) get_post($live)->post_name;
wp_set_current_user($ed2); $out = McpReview::decide($rid, true, '', $ed2);
ok(!is_wp_error($out) && $out['status'] === 'approved' && ($out['result']['changed'] ?? false) === true && $out['result']['template'] === 'tpl-simple.php' && $out['result']['previous'] === 'default' && ($out['result']['live'] ?? false) === true, 'a person who can edit the page approves; the outcome names the new and the previous template');
ok(get_page_template_slug($live) === 'tpl-simple.php' && get_post($live)->post_status === 'publish' && (string) get_post($live)->post_content === $contentNow && get_post($live)->post_name === $nameNow, 'the page uses the template and nothing else about it changed (status, content, address)');
$screen2 = $render();
ok(str_contains($screen2, 'Template changed.') && str_contains($screen2, 'Check what visitors see') && str_contains($screen2, 'live_check') && str_contains($screen2, 'Page template changed') && str_contains($screen2, 'post #' . $live), 'afterwards the screen says so, offers the live check, and the audit log names the page');
ok(is_wp_error(McpReview::decide($rid, true, '', $ed2)) && get_page_template_slug($live) === 'tpl-simple.php', 'approving twice does nothing more');

// ---- Going back.
$as($ed, 'pd_editor', $sEd); $rid = (string) $ask($live, 'default')->get_data()['request_id'];
wp_set_current_user($ed2); $out = McpReview::decide($rid, true, '', $ed2);
ok(!is_wp_error($out) && $out['status'] === 'approved' && get_page_template_slug($live) === '' && in_array(get_post_meta($live, '_wp_page_template', true), ['', 'default'], true), 'asking for "default" puts the page back on the theme default (WordPress stores the word "default")');

// ---- A page that is not live yet.
$as($ed, 'pd_editor', $sEd); $dr = $make('Draft with layout', 'draft body');
$qd = $ask($dr, 'tpl-centered.php');
ok($qd->get_status() === 202 && str_contains((string) json_encode($qd->get_data()['warnings']), 'not live'), 'a draft page can have its template changed too, and the warning says it is not live');
wp_set_current_user($admin); $scr = $render(); ok(str_contains($scr, 'The page is not live, so the new layout shows when it is published'), 'the screen says the layout shows when it is published');
$outd = McpReview::decide((string) $qd->get_data()['request_id'], true, '', $admin);
ok(!is_wp_error($outd) && ($outd['result']['live'] ?? true) === false && ($outd['result']['live_url'] ?? 'x') === '' && get_page_template_slug($dr) === 'tpl-centered.php' && get_post($dr)->post_status === 'draft', 'approving changes the draft page\'s template and it stays a draft');
$scr = $render(); $bit = strpos($scr, 'id="review-' . $outd['request_id'] . '"'); $chunk = substr($scr, $bit, (int) (strpos($scr, 'class="taipb-review"', $bit + 10) ?: strlen($scr)) - $bit);
ok(!str_contains($chunk, 'live_check') && str_contains($chunk, 'Template changed.'), 'and no "check what visitors see" is offered for a page that is not live');

// ---- Timberland Extended: an open revision draft is named, and a revision draft itself is refused.
if (class_exists('\\TimberlandExtended\\Revisions\\Service')) {
    wp_set_current_user($admin); McpRevisions::set(true, $admin);
    update_option('timberland_extended_revisions', array_merge((array) get_option('timberland_extended_revisions', []), ['enabled' => true]));
    $ready = McpRevisions::extendedReady();
    $rv = ($ready['ok'] ?? false) ? McpRevisions::prepare($live) : null;
    if (is_array($rv) && !empty($rv['revision_id'])) {
        $as($ed, 'pd_editor', $sEd);
        $qr = $ask($live, 'tpl-centered.php');
        ok($qr->get_status() === 202 && str_contains((string) json_encode($qr->get_data()['warnings']), 'open revision draft'), 'with Timberland Extended, an open revision draft for the page is named in a warning');
        ok(code($ask((int) $rv['revision_id'], 'tpl-simple.php')) === 'taipb_mcp_template_candidate', 'a revision draft itself is refused: its template is part of the revision');
    } else { echo 'NOTE the Extended revision checks did not run: ' . json_encode([$ready, is_wp_error($rv) ? $rv->get_error_code() : (is_array($rv) ? 'array' : $rv)]) . "\n"; }
}
remove_filter('theme_page_templates', $tpl);
echo "ALL OK\n";
