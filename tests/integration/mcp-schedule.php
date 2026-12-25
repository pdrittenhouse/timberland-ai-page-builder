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
ok(code($ask($page, '')) === 'taipb_mcp_bad_time' && code($ask($page, '   ')) === 'taipb_mcp_bad_time', 'a blank publish_at is refused, not read as "publish now"');
ok(code($ask($page, gmdate('Y-m-d\TH:i:s\Z', time() + 90))) === 'taipb_mcp_time_soon', 'a time less than 5 minutes ahead is refused');
ok(code($ask($page, gmdate('Y-m-d\TH:i:s\Z', time() + 3 * 365 * 86400))) === 'taipb_mcp_time_far', 'a time more than two years ahead is refused');
ok(get_post($page)->post_status === 'draft' && (string) get_post($page)->post_date_gmt === $gmtBefore && McpReview::listFor($admin, 10) === [], 'refusals file nothing and write nothing');

// ---- Fractions, seconds and offsets all land on the same minute, in UTC.
$fr = $ask($page, gmdate('Y-m-d\TH:i', $at) . ':59.900Z');
ok($fr->get_status() === 202 && $fr->get_data()['publish_at'] === gmdate('Y-m-d\TH:i:00\Z', $at), 'seconds and a fraction are floored to the minute');
$in = $ask($page, $iso($at, '+05:30'));
ok($in->get_status() === 202 && $in->get_data()['publish_at'] === gmdate('Y-m-d\TH:i:s\Z', $at) && $in->get_data()['request_id'] === $fr->get_data()['request_id'], 'a +05:30 offset names the same instant, so it is the same request');
McpReview::withdraw((string) $in->get_data()['request_id'], $ed);
// ---- How a time is shown: DST boundary and a plain offset.
ok(str_contains(TimberlandAIPageBuilder\McpPublish::describeWhen(strtotime('2027-03-14T06:30:00Z')), '01:30') && str_contains(TimberlandAIPageBuilder\McpPublish::describeWhen(strtotime('2027-03-14T07:30:00Z')), '03:30'), 'across the US spring-forward the site time skips from 01:30 to 03:30 (06:30 and 07:30 UTC)');
update_option('timezone_string', ''); update_option('gmt_offset', 5.5);
$shown = TimberlandAIPageBuilder\McpPublish::describeWhen($at);
ok(str_contains($shown, '+05:30') && str_contains($shown, gmdate('H:i', $at + 19800)) && str_contains($shown, gmdate('H:i', $at) . ' UTC'), 'a site on a plain +05:30 offset shows that local time and UTC');
delete_option('gmt_offset'); update_option('timezone_string', 'America/New_York');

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

$old = $make('Has a past date', 'old');
$oldGmt = gmdate('Y-m-d H:i:s', time() - 86400 * 20);
wp_update_post(['ID' => $old, 'post_date' => get_date_from_gmt($oldGmt), 'post_date_gmt' => $oldGmt, 'post_status' => 'draft', 'edit_date' => true]);
$as($ed, 'pd_editor', $sEd);
$rold = $ask($old, gmdate('Y-m-d\TH:i:s\Z', $at));
ok($rold->get_status() === 202 && str_contains((string) json_encode($rold->get_data()['warnings']), 'replaces it'), 'a draft that carries a date in the past can be scheduled; the warning says its date is replaced');
McpReview::withdraw((string) $rold->get_data()['request_id'], $ed);

// ---- A time that passes before approval: nothing is done.
$as($ed, 'pd_editor', $sEd); $late = $make('Passes before approval', 'late');
$rl = $ask($late, gmdate('Y-m-d\TH:i:s\Z', time() + 420)); $ridLate = (string) $rl->get_data()['request_id'];
ok($rl->get_status() === 202, 'a request 7 minutes ahead is accepted');
global $wpdb;
$row = $wpdb->get_row($wpdb->prepare('SELECT record FROM %i WHERE id = %s', McpRuntime::reviewTable(), $ridLate), ARRAY_A);
$rec = unserialize($row['record'], ['allowed_classes' => false]); $rec['publish_at'] = time() + 100; // inside the 2-minute margin
$wpdb->update(McpRuntime::reviewTable(), ['record' => serialize($rec)], ['id' => $ridLate]);
$det = json_decode((string) $wpdb->get_var($wpdb->prepare('SELECT detail FROM %i WHERE id = %s', McpRuntime::reviewTable(), $ridLate)), true); $det['publish_at'] = $rec['publish_at'];
$wpdb->update(McpRuntime::reviewTable(), ['detail' => wp_json_encode($det)], ['id' => $ridLate]); // the clock moving on, as far as the approval and the screen can tell
wp_set_current_user($admin);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screenLate = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screenLate, 'This time has passed or is too close to schedule') && str_contains($screenLate, 'Decline'), 'a pending request whose time is inside the margin says so on the screen');
$bit = strpos($screenLate, 'id="review-' . $ridLate . '"'); $chunk = substr($screenLate, $bit, (int) (strpos($screenLate, 'class="taipb-review"', $bit + 10) ?: strlen($screenLate)) - $bit);
ok(!str_contains($chunk, 'Approve and schedule') && str_contains($chunk, 'review_decline'), 'and offers no Approve button for it, only Decline');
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

$as($ed, 'pd_editor', $sEd);
$rpS = call('GET', '/mcp/pages/' . $page)->get_data();
$prepS = call('POST', '/mcp/drafts/prepare', ['title' => 'Spring campaign', 'markup' => $para('sneaky change after scheduling'), 'page_id' => $page, 'fingerprint' => (string) ($rpS['fingerprint'] ?? 'x')]);
ok($prepS->get_status() >= 400 && get_post($page)->post_content !== $para('sneaky change after scheduling'), 'the client cannot change a page once it is scheduled (prepare_draft is refused)');
// ---- A schedule that is changed in WordPress is not reported as scheduled any more.
$cx = $make('Cancelled in WordPress', 'cx'); $ridc = (string) $ask($cx, gmdate('Y-m-d\TH:i:s\Z', $at))->get_data()['request_id'];
wp_set_current_user($ed2); McpReview::decide($ridc, true, '', $ed2);
wp_update_post(['ID' => $cx, 'post_status' => 'draft']);
wp_set_current_user($admin);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screenCx = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screenCx, 'The page was changed in WordPress after it was approved') && str_contains($screenCx, '&quot;draft&quot;'), 'when a person cancels a schedule in WordPress the screen says so instead of still saying scheduled');
// ---- A page rescheduled to another time in WordPress is not reported as scheduled for the approved time.
$as($ed, 'pd_editor', $sEd); $mv = $make('Moved in WordPress', 'mv'); $ridm = (string) $ask($mv, gmdate('Y-m-d\TH:i:s\Z', $at))->get_data()['request_id'];
wp_set_current_user($ed2); McpReview::decide($ridm, true, '', $ed2);
$other = $at + 86400; wp_update_post(['ID' => $mv, 'post_status' => 'future', 'post_date' => get_date_from_gmt(gmdate('Y-m-d H:i:s', $other)), 'post_date_gmt' => gmdate('Y-m-d H:i:s', $other), 'edit_date' => true]);
wp_set_current_user($admin);
ob_start(); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screenMv = (string) ob_get_clean(); unset($_GET['page']);
$bitM = strpos($screenMv, 'id="review-' . $ridm . '"'); $chunkM = substr($screenMv, $bitM, (int) (strpos($screenMv, 'class="taipb-review"', $bitM + 10) ?: strlen($screenMv)) - $bitM);
ok(str_contains($chunkM, 'still scheduled, but for a different time than was approved') && !str_contains($chunkM, 'live_check') && !str_contains($chunkM, 'cache_clear'), 'a page rescheduled in WordPress is not shown as scheduled for the approved time, and no live check is offered for a page that is not live');
// ---- Too close at the moment of approval: WordPress would publish at once, and the answer must say so.
$as($ed, 'pd_editor', $sEd);
$ea = $make('Published early by WordPress', 'early'); $ride = (string) $ask($ea, gmdate('Y-m-d\TH:i:s\Z', $at))->get_data()['request_id'];
$early = static function (array $d): array { if (($d['post_status'] ?? '') === 'future') { $d['post_status'] = 'publish'; } return $d; };
add_filter('wp_insert_post_data', $early, 99);
wp_set_current_user($ed2); $oute = McpReview::decide($ride, true, '', $ed2);
remove_filter('wp_insert_post_data', $early, 99);
ok(!is_wp_error($oute) && $oute['status'] === 'approved' && ($oute['result']['published'] ?? false) === true && ($oute['result']['early'] ?? false) === true && get_post($ea)->post_status === 'publish' && str_contains((string) $oute['result']['message'], 'immediately'), 'if WordPress publishes at once anyway the outcome says published immediately, never "nothing was published"');
wp_set_current_user($admin);
ob_start(); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screenEa = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screenEa, 'time too close: published at once'), 'and the audit log records a publish');

// ---- A reviewer who cannot keep the page's HTML (no unfiltered_html) cannot publish or schedule it: nothing written, request waits.
$as($ed, 'pd_editor', $sEd);
$kp = $make('Script page', 'kp'); $ks = $make('Script page scheduled', 'ks'); $kt = $make('Title tags', 'kt');
wp_set_current_user($admin); wp_update_post(['ID' => $kp, 'post_content' => get_post($kp)->post_content . '<script>window.keep=1</script>']); wp_update_post(['ID' => $ks, 'post_content' => get_post($ks)->post_content . '<script>window.keep=2</script>']); wp_update_post(['ID' => $kt, 'post_title' => 'H<sub>2</sub>O guide']);
$as($ed, 'pd_editor', $sEd);
$rKp = (string) $ask($kp, null)->get_data()['request_id']; $rKs = (string) $ask($ks, gmdate('Y-m-d\TH:i:s\Z', $at))->get_data()['request_id'];
$rKt = (string) $ask($kt, null)->get_data()['request_id'];
$noRaw = static function (array $caps): array { $caps['unfiltered_html'] = false; return $caps; }; add_filter('user_has_cap', $noRaw, 99);
wp_set_current_user($ed2); $oKp = McpReview::decide($rKp, true, '', $ed2); $oKt = McpReview::decide($rKt, true, '', $ed2); $oKs = McpReview::decide($rKs, true, '', $ed2);
remove_filter('user_has_cap', $noRaw, 99);
ok(!is_wp_error($oKp) && $oKp['status'] === 'pending' && str_contains(json_encode($oKp['result']), 'taipb_mcp_content_filtered') && get_post($kp)->post_status === 'draft' && str_contains((string) get_post($kp)->post_content, '<script>'), 'publish by a reviewer who would strip the page\'s HTML is refused and the request waits');
ok(!is_wp_error($oKs) && $oKs['status'] === 'pending' && get_post($ks)->post_status === 'draft' && str_contains(json_encode($oKs['result']), 'taipb_mcp_content_filtered'), 'scheduling by such a reviewer is refused too');
ok(!is_wp_error($oKt) && $oKt['status'] === 'pending' && get_post($kt)->post_status === 'draft' && get_post($kt)->post_title === 'H<sub>2</sub>O guide', 'a title the save would change (tags kses removes from titles) is refused too');
wp_set_current_user($ed2); ob_start(); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screenKp = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screenKp, 'Last attempt:') && str_contains($screenKp, 'stays waiting for a person who has that right'), 'a waiting request shows why the last approval did not go through');
// a reviewer who may keep the HTML approves the same script page: it publishes with the script intact
wp_set_current_user($admin); $oKp2 = McpReview::decide($rKp, true, '', $admin);
ok(!is_wp_error($oKp2) && $oKp2['status'] === 'approved' && get_post($kp)->post_status === 'publish' && str_contains((string) get_post($kp)->post_content, '<script>'), 'a person with the unfiltered_html right publishes the same page, script intact');
// another plugin rewrites the title during the save: the page is live, so the outcome is a success with a note, not "not published"
$as($ed, 'pd_editor', $sEd); $tx = $make('Text rewritten', 'tx'); $rTx = (string) $ask($tx, null)->get_data()['request_id'];
$rew = static function (array $d): array { $d['post_title'] .= ' (rewritten)'; return $d; }; add_filter('wp_insert_post_data', $rew, 99);
wp_set_current_user($admin); $oTx = McpReview::decide($rTx, true, '', $admin);
remove_filter('wp_insert_post_data', $rew, 99);
ok(!is_wp_error($oTx) && $oTx['status'] === 'approved' && get_post($tx)->post_status === 'publish' && str_contains((string) $oTx['result']['message'], 'changed the text of the page'), 'if a filter changes the text while publishing, the page is reported live with a note');
// the real clock: WordPress publishes at the approved time itself, the date stays as approved
$as($ed, 'pd_editor', $sEd); $ar = $make('Arrived on time', 'ar'); $rAr = (string) $ask($ar, gmdate('Y-m-d\TH:i:s\Z', $at))->get_data()['request_id'];
wp_set_current_user($ed2); McpReview::decide($rAr, true, '', $ed2);
$wpdb->update($wpdb->posts, ['post_status' => 'publish'], ['ID' => $ar]); clean_post_cache($ar);
wp_set_current_user($admin); ob_start(); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screenAr = (string) ob_get_clean(); unset($_GET['page']);
$bitA = strpos($screenAr, 'id="review-' . $rAr . '"'); $chunkA = substr($screenAr, $bitA, (int) (strpos($screenAr, 'class="taipb-review"', $bitA + 10) ?: strlen($screenAr)) - $bitA);
ok(str_contains($chunkA, 'The scheduled time arrived and WordPress published the page'), 'when the page is published with the approved date the screen says the time arrived');
// ---- WordPress itself performs the publish when the time comes.
$wpdb->update($wpdb->posts, ['post_date' => gmdate('Y-m-d H:i:s', time() - 120), 'post_date_gmt' => gmdate('Y-m-d H:i:s', time() - 120)], ['ID' => $page]); // the moment arrives
clean_post_cache($page);
do_action('publish_future_post', $page); // what WP-Cron runs at that moment
clean_post_cache($page);
ok(get_post($page)->post_status === 'publish', 'when the time arrives WordPress itself publishes the page (this plugin does nothing at that moment)');

wp_set_current_user($admin);
ob_start(); set_current_screen('dashboard'); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screenPub = (string) ob_get_clean(); unset($_GET['page']);
$bitp = strpos($screenPub, 'id="review-' . $rid . '"'); $chunkp = substr($screenPub, $bitp, (int) (strpos($screenPub, 'class="taipb-review"', $bitp + 10) ?: strlen($screenPub)) - $bitp);
// the test backdates the page to simulate the clock, so its date differs from the approved time and the screen says so; a real run keeps the approved date
ok(str_contains($chunkp, 'The page was published in WordPress at a different time than was approved') && !str_contains($chunkp, 'Scheduled, not live yet') && str_contains($chunkp, 'live_check'), 'once WordPress has published it the screen stops saying "scheduled" and offers the live check');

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
