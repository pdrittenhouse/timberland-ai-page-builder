<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). SCHEDULING a draft page over MCP by request (Phase 10, S1): the time is part of what a person approves. Works with or without Timberland Extended.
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

update_option('timezone_string', 'America/New_York');
$iso = fn(int $ts, string $off): string => (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone($off))->format('Y-m-d\TH:i:sP');
$min = fn(int $ts): int => $ts - ($ts % 60);
$at = $min(time() + 3 * 86400);
$page = $make('Spring campaign', 'Scheduled text');
$gmtBefore = (string) get_post($page)->post_date_gmt;
$ask = fn(int $id, ?string $when) => call('POST', "/mcp/drafts/$id/request-publish", $when === null ? [] : ['publish_at' => $when]);

// ---- Times that are not accepted.
foreach (['tomorrow', '2027-03-04 09:00', '2027-03-04T09:00:00', '2027-02-30T10:00:00Z', '2027-13-01T10:00:00Z', '2027-03-04T25:00:00Z', '2027-03-04T09:60:00Z'] as $bad) {
    ok(code($ask($page, $bad)) === 'taipb_mcp_bad_time', "publish_at \"$bad\" is refused (not a real date and time with its zone)");
}
ok(code($ask($page, gmdate('Y-m-d\TH:i:s\Z', time() + 90))) === 'taipb_mcp_time_soon', 'a time less than 5 minutes ahead is refused');
ok(code($ask($page, gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 365 * 86400))) === 'taipb_mcp_time_far', 'a time more than two years ahead is refused');
ok(get_post($page)->post_status === 'draft' && (string) get_post($page)->post_date_gmt === $gmtBefore && McpReview::listFor($admin, 10) === [], 'refusals file nothing and write nothing');

// ---- Filing: the time is part of the request, the page is not touched.
$r = $ask($page, $iso($at, '+02:00')); $d = $r->get_data();
ok($r->get_status() === 202 && $d['status'] === 'pending' && $d['kind'] === 'publish' && $d['publish_at'] === gmdate('Y-m-d\TH:i:s\Z', $at), 'a schedule request is filed with the time normalised to UTC');
ok(str_contains((string) $d['publish_at_text'], 'America/New_York') && str_contains((string) $d['publish_at_text'], gmdate('H:i', $at) . ' UTC') && str_contains((string) $d['summary'], 'Approving does not publish it now'), 'the request states the time in site time and UTC and says approving does not publish now');
ok(get_post($page)->post_status === 'draft' && (string) get_post($page)->post_date_gmt === $gmtBefore && !isset($d['preview_url']), 'filing writes nothing to the page and sends no preview link to the client');
$rid = (string) $d['request_id'];
ok($ask($page, gmdate('Y-m-d\TH:i:s\Z', $at))->get_data()['request_id'] === $rid, 'asking again for the same instant (written in another zone) returns the same request');
$r2 = $ask($page, gmdate('Y-m-d\TH:i:s\Z', $at + 3600));
ok($r2->get_data()['request_id'] !== $rid && McpReview::get($rid, $ed)['status'] === 'withdrawn', 'a different time is a different request: the earlier one is taken back');
$rid = (string) $r2->get_data()['request_id']; $at2 = $at + 3600;
$plain = $ask($page, null);
ok($plain->get_data()['request_id'] !== $rid && empty($plain->get_data()['publish_at']), 'asking without a time files a plain publish request (and replaces the scheduled one)');
$r3 = $ask($page, gmdate('Y-m-d\TH:i:s\Z', $at2)); $rid = (string) $r3->get_data()['request_id'];

// ---- The screen says what approving does.
wp_set_current_user($admin);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen, 'This SCHEDULES a page to go live on') && str_contains($screen, 'Approving does NOT publish it now') && str_contains($screen, 'Approve and schedule') && !str_contains($screen, 'This makes a page LIVE') && !str_contains($screen, 'Approve and publish'), 'the screen says it schedules, that approving does not publish now, and offers Approve and schedule');
ok(str_contains($screen, 'America/New_York') && str_contains($screen, gmdate('H:i', $at2) . ' UTC'), 'the screen shows the time in site time and UTC');

// ---- A draft that already carries its own future date.
$as($ed, 'pd_editor', $sEd); $own = $make('Has its own date', 'own date');
$ownGmt = gmdate('Y-m-d H:i:s', time() + 86400 * 9);
wp_update_post(['ID' => $own, 'post_date' => get_date_from_gmt($ownGmt), 'post_date_gmt' => $ownGmt, 'post_status' => 'draft', 'edit_date' => true]);
$as($ed, 'pd_editor', $sEd);
ok(code($ask($own, null)) === 'taipb_mcp_scheduled' && str_contains((string) json_encode(call('POST', "/mcp/drafts/$own/request-publish")->get_data()), 'publish_at'), 'a draft with its own future date is still refused without a time, and the refusal points to publish_at');
$ro = $ask($own, gmdate('Y-m-d\TH:i:s\Z', $at));
ok($ro->get_status() === 202 && str_contains((string) json_encode($ro->get_data()['warnings']), 'replaces it'), 'with a time it is accepted and a warning says the draft\'s own date is replaced');
McpReview::withdraw((string) $ro->get_data()['request_id'], $ed);

// ---- A time that passes before approval: nothing is done.
$as($ed, 'pd_editor', $sEd); $late = $make('Passes before approval', 'late');
$rl = $ask($late, gmdate('Y-m-d\TH:i:s\Z', time() + 420)); $ridLate = (string) $rl->get_data()['request_id'];
ok($rl->get_status() === 202, 'a request 7 minutes ahead is accepted');
global $wpdb;
$row = $wpdb->get_row($wpdb->prepare('SELECT record FROM %i WHERE id = %s', McpRuntime::reviewTable(), $ridLate), ARRAY_A);
$rec = unserialize($row['record'], ['allowed_classes' => false]); $rec['publish_at'] = time() - 30;
$wpdb->update(McpRuntime::reviewTable(), ['record' => serialize($rec)], ['id' => $ridLate]); // the clock moving on, as far as the approval can tell
wp_set_current_user($admin);
$out = McpReview::decide($ridLate, true, '', $admin);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'taipb_mcp_schedule_passed') && get_post($late)->post_status === 'draft', 'approving after the time has passed does nothing and says to file again');

// ---- The draft changes after the request: nothing is scheduled.
$as($ed, 'pd_editor', $sEd);
$rp = call('GET', '/mcp/pages/' . $page)->get_data();
$prep = call('POST', '/mcp/drafts/prepare', ['title' => 'Spring campaign', 'markup' => $para('Scheduled text EDITED'), 'page_id' => $page, 'fingerprint' => $rp['fingerprint']]);
call('POST', '/mcp/drafts/apply', ['prepared_id' => $prep->get_data()['prepared_id'], 'token' => $prep->get_data()['token']]);
wp_set_current_user($admin);
$out = McpReview::decide($rid, true, '', $admin);
ok(!is_wp_error($out) && $out['status'] === 'failed' && str_contains(json_encode($out['result']), 'taipb_mcp_publish_changed') && get_post($page)->post_status === 'draft', 'a draft changed after the request is not scheduled');
$as($ed, 'pd_editor', $sEd);
$rid = (string) $ask($page, gmdate('Y-m-d\TH:i:s\Z', $at2))->get_data()['request_id'];

// ---- Approval: the page is scheduled, not published.
wp_set_current_user($co);
ok(is_wp_error(McpReview::decide($rid, true, '', $co)), 'a contributor cannot approve (they cannot publish)');
wp_set_current_user($ed2);
$out = McpReview::decide($rid, true, '', $ed2);
$p = get_post($page);
ok(!is_wp_error($out) && $out['status'] === 'approved' && ($out['result']['scheduled'] ?? false) === true && ($out['result']['published'] ?? true) === false && ($out['result']['live_url'] ?? 'x') === '', 'approving reports "scheduled", not "published", and gives no live address');
ok($p->post_status === 'future' && strtotime($p->post_date_gmt . ' UTC') === $at2 && $p->post_name === 'spring-campaign', 'the page has WordPress\'s own "future" status, the approved time and the address that was shown');
ok((int) wp_next_scheduled('publish_future_post', [$page]) === $at2, 'WordPress has its own scheduled event for exactly that time');
ok(!defined('DISABLE_WP_CRON') || !DISABLE_WP_CRON || str_contains((string) $out['result']['message'], 'WP-Cron is switched off'), 'the outcome warns when WP-Cron is switched off');
ok(str_contains((string) $out['result']['message'], 'not live yet') && str_contains((string) $out['result']['message'], 'spring-campaign'), 'the outcome says it is not live yet and names the address');
$as($ed, 'pd_editor', $sEd);
ok(code($ask($page, null)) === 'taipb_mcp_already_scheduled' && code($ask($page, gmdate('Y-m-d\TH:i:s\Z', $at2 + 7200))) === 'taipb_mcp_already_scheduled', 'asking again for a scheduled page is refused (changing a schedule is done in WordPress)');
wp_set_current_user($admin);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen2 = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen2, 'Scheduled, not live yet') && !str_contains($screen2, 'live_check') && !str_contains($screen2, 'cache_clear'), 'after approval the screen says scheduled, and offers no "check what visitors see" or cache clear yet');
ok(str_contains($screen2, 'Page scheduled (goes live at a set time)') && str_contains($screen2, 'post #' . $page), 'the audit log names the scheduled page');
$as($ed, 'pd_editor', $sEd);
$view = McpReview::get($rid, $ed);
ok(!is_wp_error($view) && ($view['result']['scheduled'] ?? false) === true && $view['publish_at'] === gmdate('Y-m-d\TH:i:s\Z', $at2), 'the client sees the outcome through check_review');

// ---- WordPress itself performs the publish when the time comes.
$wpdb->update($wpdb->posts, ['post_date' => gmdate('Y-m-d H:i:s', time() - 120), 'post_date_gmt' => gmdate('Y-m-d H:i:s', time() - 120)], ['ID' => $page]); // the moment arrives
clean_post_cache($page);
do_action('publish_future_post', $page); // what WP-Cron runs at that moment
clean_post_cache($page);
ok(get_post($page)->post_status === 'publish', 'when the time arrives WordPress itself publishes the page (this plugin does nothing at that moment)');

// ---- Plain publishing is unchanged.
$as($ed, 'pd_editor', $sEd); $plainPage = $make('Plain publish still works', 'plain');
$rp = $ask($plainPage, null); $ridp = (string) $rp->get_data()['request_id'];
wp_set_current_user($admin);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen3 = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen3, 'This makes a page LIVE') && str_contains($screen3, 'Approve and publish'), 'a request without a time still reads "makes a page LIVE" with Approve and publish');
$outp = McpReview::decide($ridp, true, '', $admin);
ok(!is_wp_error($outp) && get_post($plainPage)->post_status === 'publish' && ($outp['result']['published'] ?? false) === true, 'and approving it publishes at once, as before');
delete_option('timezone_string');
echo "ALL OK\n";
