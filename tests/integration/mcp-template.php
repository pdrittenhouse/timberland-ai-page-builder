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

// ---- The operator's switch: a live page is read-only over MCP unless it is on.
ok(code($ask($live, 'tpl-centered.php')) === 'taipb_mcp_template_published_off', 'with "Allow editing published pages" off, a live page cannot be given another template');
$offDraft = $make('Draft with template', 'draft body');
ok($ask($offDraft, 'tpl-centered.php')->get_status() === 202, 'a draft page can be, with the switch off');
McpReview::withdraw((string) $ask($offDraft, 'tpl-centered.php')->get_data()['request_id'], $ed);
wp_set_current_user($admin); McpRevisions::set(true, $admin); $as($ed, 'pd_editor', $sEd);

// filed while the switch is on, approved after it was turned off: refused at approval, nothing written
$ridOff = (string) $ask($live, 'tpl-centered.php')->get_data()['request_id']; $modOff = (string) get_post($live)->post_modified_gmt;
wp_set_current_user($admin); McpRevisions::set(false, $admin); $outOff = McpReview::decide($ridOff, true, '', $admin);
ok(!is_wp_error($outOff) && $outOff['status'] === 'failed' && str_contains(json_encode($outOff['result']), 'taipb_mcp_template_published_off') && get_page_template_slug($live) === '' && (string) get_post($live)->post_modified_gmt === $modOff, 'a live-page request approved after the switch was turned off is refused and nothing is written');
McpRevisions::set(true, $admin); $as($ed, 'pd_editor', $sEd);
$pp = (string) (call('GET', '/mcp/site')->get_data()['published_pages'] ?? '');
ok(str_contains($pp, 'request_template_change') && (McpRevisions::extendedReady()['ok'] || !str_contains($pp, 'read-only')), 'site_info says live-page template requests are accepted, and does not call published pages read-only while they are');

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

// ---- A publish request and a template request for the same page are separate, and the warning says they interact.
$pubPage = $make('Both kinds', 'x');
$qp = call('POST', "/mcp/drafts/$pubPage/request-publish");
ok($qp->get_status() === 202 && $qp->get_data()['kind'] === 'publish', 'a publish request is open for the page');
$qt = $ask($pubPage, 'tpl-simple.php');
ok($qt->get_status() === 202 && $qt->get_data()['kind'] === 'template' && $qt->get_data()['request_id'] !== $qp->get_data()['request_id'] && str_contains((string) json_encode($qt->get_data()['warnings']), 'open request to publish'), 'a template request is a separate request and warns that it will make the open publish request fail');
$qp2 = call('POST', "/mcp/drafts/$pubPage/request-publish");
ok($qp2->get_status() === 202 && $qp2->get_data()['request_id'] === $qp->get_data()['request_id'], 'and asking again to publish still returns the publish request (the kinds do not mix)');

// ---- The screen.
$screen = $render();
ok(str_contains($screen, 'This CHANGES how a page is laid out') && str_contains($screen, 'Simple') && str_contains($screen, 'Default template') && str_contains($screen, 'on a page that is LIVE') && str_contains($screen, 'Approve and change template') && str_contains($screen, 'change a page&#39;s template'), 'the screen says it changes the layout of a live page, shows before and after, and offers Approve and change template');
$bt = strpos($screen, 'id="review-' . $rid . '"'); $ct = substr($screen, $bt, (int) (strpos($screen, 'class="taipb-review"', $bt + 10) ?: strlen($screen)) - $bt);
ok($ct !== '' && !str_contains($ct, 'taipb-compare') && !str_contains($ct, '<iframe'), 'a template request shows no side-by-side frames (there is nothing to compare before approving)');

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

// ---- Values that are not a template of this theme, and pages that are left alone.
$as($ed, 'pd_editor', $sEd);
foreach (['../header.php', '/etc/passwd', 'tpl-centered.php/../../x.php'] as $bad) { ok(code($ask($live, $bad)) === 'taipb_mcp_template_unknown', 'the template "' . $bad . '" is refused: only a file the theme offers is accepted'); }
ok($ask($live, str_repeat('a', 300))->get_status() === 400, 'a template name over 200 characters is refused by the route');
wp_set_current_user($admin);
$postObj = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'A post', 'post_content' => $para('x')]);
$sched = wp_insert_post(['post_type' => 'page', 'post_status' => 'future', 'post_title' => 'Scheduled page', 'post_date' => gmdate('Y-m-d H:i:s', time() - 3600), 'post_date_gmt' => gmdate('Y-m-d H:i:s', time() - 3600), 'post_content' => $para('x')]);
global $wpdb; $wpdb->update($wpdb->posts, ['post_status' => 'future'], ['ID' => $sched]); clean_post_cache($sched); // a schedule that was missed: still "future", date in the past
$as($ed, 'pd_editor', $sEd);
ok(code($ask($postObj, 'tpl-simple.php')) === 'taipb_mcp_page_missing', 'a post is not offered (pages only)');
ok(get_post_status($sched) === 'future' && code($ask($sched, 'tpl-simple.php')) === 'taipb_mcp_template_state' && get_post_status($sched) === 'future', 'a scheduled page, even one whose time was missed, is left alone: asking is refused and it is not published');
wp_set_current_user($admin); update_post_meta($live, '_wp_page_template', 'gone-from-theme.php'); $as($ed, 'pd_editor', $sEd);
$qg = $ask($live, 'tpl-simple.php');
ok($qg->get_status() === 202 && str_contains((string) json_encode($qg->get_data()['warnings']), 'not offered by the active theme any more'), 'a page whose current template the theme no longer offers can be moved to one it does, with a warning');
McpReview::withdraw((string) $qg->get_data()['request_id'], $ed); wp_set_current_user($admin); update_post_meta($live, '_wp_page_template', 'default'); $as($ed, 'pd_editor', $sEd);
// a second requester cannot file over an open request of someone else
$sEd2 = $connect($ed2); $as($ed, 'pd_editor', $sEd);
$first = $ask($live, 'tpl-centered.php'); $as($ed2, 'pd_editor2', $sEd2);
ok($first->get_status() === 202 && code($ask($live, 'tpl-simple.php')) === 'taipb_mcp_request_open', 'another person cannot file a different template request over an open one');
$as($ed, 'pd_editor', $sEd); McpReview::withdraw((string) $first->get_data()['request_id'], $ed);
// the theme keeps the file name but changes its label (a different theme, say): the approval is not given on the old label
$as($ed, 'pd_editor', $sEd); $ridl = (string) $ask($live, 'tpl-centered.php')->get_data()['request_id'];
remove_filter('theme_page_templates', $tpl); $tpl2 = static fn(array $x): array => $x + ['tpl-centered.php' => 'Centered (other theme)', 'tpl-simple.php' => 'Simple']; add_filter('theme_page_templates', $tpl2);
wp_set_current_user($admin); $outl = McpReview::decide($ridl, true, '', $admin);
remove_filter('theme_page_templates', $tpl2); add_filter('theme_page_templates', $tpl);
ok(!is_wp_error($outl) && $outl['status'] === 'failed' && str_contains(json_encode($outl['result']), 'taipb_mcp_template_changed') && get_page_template_slug($live) === '', 'a template whose label changed between asking and approving is not applied');
// the editing lock: nothing written, the request stays waiting
$as($ed, 'pd_editor', $sEd); $ridk = (string) $ask($live, 'tpl-centered.php')->get_data()['request_id'];
update_post_meta($live, '_edit_lock', time() . ':' . $ed);
wp_set_current_user($admin); $outk = McpReview::decide($ridk, true, '', $admin);
ok(!is_wp_error($outk) && $outk['status'] === 'pending' && get_page_template_slug($live) === '' && str_contains(json_encode($outk['result']), 'taipb_mcp_locked'), 'a page someone else is editing is not changed, and the request stays waiting');
delete_post_meta($live, '_edit_lock'); $wd = McpReview::withdraw($ridk, $ed);
ok(!is_wp_error($wd), 'the waiting request can be withdrawn by its requester');
// a person without the unfiltered_html right would have the page's HTML stripped by the save: refused, nothing written
$as($ed, 'pd_editor', $sEd); $keepContent = (string) get_post($live)->post_content;
wp_set_current_user($admin); wp_update_post(['ID' => $live, 'post_content' => $keepContent . '<script>window.keep=1</script>']);
$as($ed, 'pd_editor', $sEd); $ridf = (string) $ask($live, 'tpl-centered.php')->get_data()['request_id'];
$noRaw = static function (array $caps): array { $caps['unfiltered_html'] = false; return $caps; }; add_filter('user_has_cap', $noRaw, 99);
wp_set_current_user($ed2); $outf = McpReview::decide($ridf, true, '', $ed2);
remove_filter('user_has_cap', $noRaw, 99);
ok(!is_wp_error($outf) && $outf['status'] === 'pending' && str_contains(json_encode($outf['result']), 'taipb_mcp_content_filtered') && get_page_template_slug($live) === '' && str_contains((string) get_post($live)->post_content, '<script>'), 'a reviewer who could not keep the page\'s HTML cannot approve a template change that would strip it');
wp_set_current_user($admin); $outf2 = McpReview::decide($ridf, true, '', $admin);
ok(!is_wp_error($outf2) && $outf2['status'] === 'approved' && get_page_template_slug($live) === 'tpl-centered.php' && str_contains((string) get_post($live)->post_content, '<script>'), 'the same request stays waiting and a person with the unfiltered_html right can approve it');
update_post_meta($live, '_wp_page_template', 'default'); wp_update_post(['ID' => $live, 'post_content' => $keepContent]);
// a published page that carries a future date would go offline on this write: refused
global $wpdb; $dateGmt = (string) get_post($live)->post_date_gmt; $dateLoc = (string) get_post($live)->post_date;
$wpdb->update($wpdb->posts, ['post_date_gmt' => gmdate('Y-m-d H:i:s', time() + 86400 * 3)], ['ID' => $live]); clean_post_cache($live);
$as($ed, 'pd_editor', $sEd);
ok(code($ask($live, 'tpl-centered.php')) === 'taipb_mcp_template_state', 'a published page with a future date is left alone, not taken offline');
$wpdb->update($wpdb->posts, ['post_date_gmt' => $dateGmt, 'post_date' => $dateLoc], ['ID' => $live]); clean_post_cache($live);
$as($ed, 'pd_editor', $sEd); $authorBefore = (int) get_post($live)->post_author; $dateBefore = (string) get_post($live)->post_date_gmt;

// ---- Approval.
$as($ed, 'pd_editor', $sEd); $rid = (string) $ask($live, 'tpl-simple.php')->get_data()['request_id'];
$contentNow = (string) get_post($live)->post_content; $nameNow = (string) get_post($live)->post_name;
wp_set_current_user($ed2); $out = McpReview::decide($rid, true, '', $ed2);
ok(!is_wp_error($out) && $out['status'] === 'approved' && ($out['result']['changed'] ?? false) === true && $out['result']['template'] === 'tpl-simple.php' && $out['result']['previous'] === 'default' && ($out['result']['live'] ?? false) === true, 'a person who can edit the page approves; the outcome names the new and the previous template');
ok(get_page_template_slug($live) === 'tpl-simple.php' && get_post($live)->post_status === 'publish' && (string) get_post($live)->post_content === $contentNow && get_post($live)->post_name === $nameNow && (int) get_post($live)->post_author === $authorBefore && (string) get_post($live)->post_date_gmt === $dateBefore, 'the page uses the template; its status, content, address, author and publish date are unchanged');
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
