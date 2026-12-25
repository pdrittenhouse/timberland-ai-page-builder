<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Live-version diagnostics (Phase 8, S3): what one read-only request to the page's own address shows, and what is never claimed. Needs the stub server on TAIPB_STUB_PORT for the real-request part (started by the runner, mine).
 */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpAdmin;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRevisionGovernance;
use TimberlandAIPageBuilder\McpRevisions;
use TimberlandAIPageBuilder\McpLive;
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


$stub = (int) getenv('TAIPB_STUB_PORT'); // the stub is tests/integration/stub/live-stub.php, run with: php -S 127.0.0.1:PORT
if ($stub === 0 && getenv('TAIPB_EXPECT_STUB') === '1') { throw new LogicException('TAIPB_EXPECT_STUB is set but no stub server port was given'); }
echo $stub > 0 ? "STUB: real requests on 127.0.0.1:$stub\n" : "STUB: none (real-request part skipped)\n";
global $wp_rewrite; $wp_rewrite->set_permalink_structure('/%postname%/');
$ed = $mk('lv_editor', 'editor'); $co = $mk('lv_contrib', 'contributor');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
$pageOf = function (string $slug, string $status = 'publish') use ($para): int {
    return wp_insert_post(['post_type' => 'page', 'post_status' => $status, 'post_title' => 'Probe ' . $slug, 'post_name' => 'probe-' . $slug, 'post_content' => $para($slug)]);
};
$wait = fn() => delete_transient('taipb_live_wait_' . get_current_user_id());

// ---- Never a request when there is nothing live to ask about.
$draft = $pageOf('draftpage', 'draft');
$r = McpLive::check($draft, $admin);
ok(!is_wp_error($r) && $r['verdict'] === 'not_live' && $r['probe'] === null, 'a draft is not requested: not_live, no probe');
$pw = $pageOf('secret'); wp_update_post(['ID' => $pw, 'post_password' => 'x']); $wait();
$r = McpLive::check($pw, $admin);
ok($r['verdict'] === 'unknown' && $r['probe'] === null, 'a password protected page is not requested (an anonymous request would not show it): unknown');
ok(is_wp_error(McpLive::check($draft, $co)) && is_wp_error(McpLive::check(999999, $admin)), 'someone who cannot edit the page, or a missing page, gets nothing');

// ---- Off-host address: nothing requested.
$off = $pageOf('offhost'); $wait();
$offFilter = fn($link) => 'http://other.example/probe-offhost/';
add_filter('page_link', $offFilter);
$r = McpLive::check($off, $admin);
remove_filter('page_link', $offFilter);
ok($r['verdict'] === 'unknown' && $r['probe'] === null && str_contains(implode(' ', $r['reasons']), 'not on this site'), 'an address on another host is never requested');

// ---- Same scheme and port as the site, no credentials in the address.
foreach (['other port' => 'http://fixture.invalid:6379/probe-offhost/', 'other scheme' => 'https://fixture.invalid/probe-offhost/', 'a username' => 'http://user:pw@fixture.invalid/probe-offhost/'] as $what => $addr) {
    $wait(); $f = fn($link) => $addr; add_filter('page_link', $f);
    $asked = false; $spy = function ($pre) use (&$asked) { $asked = true; return $pre; }; add_filter('pre_http_request', $spy);
    $r = McpLive::check($off, $admin);
    remove_filter('page_link', $f); remove_filter('pre_http_request', $spy);
    ok($r['verdict'] === 'unknown' && $r['probe'] === null && $asked === false, "an address with $what is never requested");
}
$wait();

// ---- The verdicts, from simulated answers (the pre_http_request seam), so each branch is exact.
$answer = fn(array $headers, int $code = 200, string $body = '<title>Probe sim</title>') => fn($pre, $args, $url) => ['headers' => $headers, 'body' => $body, 'response' => ['code' => $code, 'message' => 'x'], 'cookies' => [], 'filename' => null];
$sim = $pageOf('sim');
$run = function (callable $filter) use ($sim, $wait, $admin) { $wait(); add_filter('pre_http_request', $filter, 10, 3); $r = McpLive::check($sim, $admin); remove_filter('pre_http_request', $filter, 10); return $r; };
$r = $run($answer(['x-timberland-cache' => 'MISS']));
ok($r['verdict'] === 'likely_current' && $r['probe']['title_in_response'] === true && str_contains($r['limits'], 'CDN') && str_contains(implode(' ', $r['reasons']), 'replays'), 'MISS with nothing in front: likely_current (never "fresh"), with the limits stated');
$r = $run($answer(['x-timberland-cache' => 'HIT']));
ok($r['verdict'] === 'unknown', 'HIT alone is unknown, never fresh');
$r = $run($answer([]));
ok($r['verdict'] === 'unknown' && str_contains(implode(' ', $r['reasons']), 'no X-Timberland-Cache'), 'no cache header at all is unknown');
$r = $run($answer(['x-timberland-cache' => 'MISS', 'x-cache' => 'HIT from edge']));
ok($r['verdict'] === 'unknown', 'MISS with an edge HIT is unknown (a copy in front may be old)');
foreach (['cache-status' => 'ExampleCDN; hit', 'x-kinsta-cache' => 'HIT', 'cdn-cache' => 'HIT', 'x-fastcgi-cache' => 'HIT', 'cf-cache-status' => 'STALE', 'x-litespeed-cache' => 'hit', 'x-cache-status' => 'HIT', 'x-proxy-cache' => 'STALE'] as $hn => $hv) {
    $r = $run($answer(['x-timberland-cache' => 'MISS', $hn => $hv]));
    ok($r['verdict'] === 'unknown', "MISS with $hn: $hv is unknown (a stored copy may have been served)");
}
foreach (['123 456', '123, 456'] as $v) { // Varnish ids: two ids mean a stored copy was served (one header, or two joined by a comma)
    $r = $run($answer(['x-timberland-cache' => 'MISS', 'x-varnish' => $v]));
    ok($r['verdict'] === 'unknown', "MISS with X-Varnish: $v is unknown");
}
$r = $run($answer(['x-timberland-cache' => 'MISS', 'x-varnish' => '123']));
ok($r['verdict'] === 'likely_current', 'a single Varnish id (a fresh fetch) does not count as a stored copy');
$r = $run($answer(['x-timberland-cache' => 'MISS', 'cf-cache-status' => 'DYNAMIC']));
ok($r['verdict'] === 'likely_current', 'MISS with Cloudflare DYNAMIC (not cached) stays likely_current');
$r = $run($answer(['x-timberland-cache' => 'MISS', 'age' => '1, abc']));
ok($r['verdict'] === 'unknown' && str_contains(implode(' ', $r['reasons']), 'could not be read'), 'an Age that cannot be read is never treated as no Age');
$r = $run($answer(['x-timberland-cache' => 'MISS', 'age' => '500']));
ok($r['verdict'] !== 'likely_current', 'MISS with an Age is not likely_current');
wp_update_post(['ID' => $sim, 'post_content' => $para('changed')]); $mod = (int) strtotime(get_post($sim)->post_modified_gmt . ' UTC');
$r = $run($answer(['x-timberland-cache' => 'HIT', 'age' => '86400']));
ok($r['verdict'] === 'possibly_stale' && str_contains(implode(' ', $r['reasons']), 'before the last save'), 'a cache copy older than the last save is possibly_stale');
$r = $run($answer([], 302) );
ok($r['verdict'] === 'redirected', 'a redirect is reported, not followed');
$r = $run($answer([], 503));
ok($r['verdict'] === 'error_status', 'a 503 is error_status');
$r = $run(fn($pre, $args, $url) => new WP_Error('http_request_failed', 'cURL error 6: could not resolve host'));
ok($r['verdict'] === 'unreachable' && $r['probe']['reached'] === false, 'an unreachable site is unreachable, not "fine"');
$wait(); $seen = null;
add_filter('pre_http_request', function ($pre, $args, $url) use (&$seen) { $seen = [$args['redirection'] ?? null, $args['limit_response_size'] ?? null, $url, $args['cookies'] ?? [], array_change_key_case((array) ($args['headers'] ?? []), CASE_LOWER), !empty($args['reject_unsafe_urls'])]; return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null]; }, 10, 3);
$before = [has_filter('http_request_host_is_external'), has_filter('http_allowed_safe_ports')];
McpLive::check($sim, $admin);
ok($seen !== null && $seen[0] === 0 && $seen[1] > 0 && str_starts_with($seen[2], home_url()) && $seen[3] === [] && !isset($seen[4]['cookie'], $seen[4]['authorization']) && $seen[5] === true && $before === [has_filter('http_request_host_is_external'), has_filter('http_allowed_safe_ports')], 'the request does not follow redirects, caps the body, goes to this site\'s own address, carries no cookies or credentials, is a safe-URL request, and leaves no filter behind');
remove_all_filters('pre_http_request');
$wait();
McpLive::check($sim, $admin);
ok(is_wp_error(McpLive::check($sim, $admin)) && McpLive::check($sim, $admin)->get_error_code() === 'taipb_mcp_rate_limited', 'a second check within moments is refused');

// ---- Real requests to a stub on loopback (the host is the site\'s own for this test).
if ($stub > 0) {
    $home = 'http://127.0.0.1:' . $stub;
    add_filter('pre_option_home', fn() => $home, 99); add_filter('pre_option_siteurl', fn() => $home, 99);
    $ids = [];
    foreach (['miss', 'hit', 'old', 'edge', 'redir', 'err'] as $s) { $ids[$s] = $pageOf($s); }
    foreach (['miss' => 'likely_current', 'hit' => 'unknown', 'edge' => 'unknown', 'redir' => 'redirected', 'err' => 'error_status'] as $s => $want) {
        $wait(); $r = McpLive::check($ids[$s], $admin);
        ok(!is_wp_error($r) && $r['verdict'] === $want && ($r['probe']['reached'] ?? false) === true, "real request: $s gives $want (" . ($r['verdict'] ?? json_encode($r->get_error_message())) . ')');
    }
    $wait(); $r = McpLive::check($ids['miss'], $admin);
    ok($r['probe']['title_in_response'] === true && isset($r['probe']['headers']['x-timberland-cache']) && !isset($r['probe']['body']), 'the answer carries evidence (title seen, headers), not the page body');
    $wait(); $r = McpLive::check($ids['redir'], $admin);
    ok(str_contains(implode(' ', $r['reasons']), 'not followed'), 'the redirect to another host was not followed');
    remove_all_filters('pre_option_home'); remove_all_filters('pre_option_siteurl');
}

// ---- The screen's result block escapes what the site sent (Location, titles) and is shown once.
wp_set_current_user($admin);
set_transient('taipb_mcp_live_' . $admin, ['verdict' => 'redirected', 'url' => 'http://x/<script>alert(1)</script>', 'reasons' => ['to <img src=x onerror=1>'], 'probe' => ['reached' => true, 'status' => 302, 'ms' => 3, 'headers' => ['location' => '"><svg onload=1>']], 'limits' => '<b>x</b>'], 300);
$m = new ReflectionMethod(McpAdmin::class, 'liveResult'); $m->setAccessible(true);
$html = (string) $m->invoke(null, $admin);
ok(!str_contains($html, '<script>') && !str_contains($html, '<img') && !str_contains($html, '<svg') && str_contains($html, '&lt;script&gt;'), 'the live result is escaped on the screen');
ok((string) $m->invoke(null, $admin) === '', 'and shown once');

// ---- Through the route (a connected editor) and the screen.
$sEd = $connect = (function () use ($admin, $ed) { wp_set_current_user($ed); McpAccess::request($ed); wp_set_current_user($admin); McpAccess::decide($ed, true, '', $admin); wp_set_current_user($ed); return McpAccess::createConnection($ed)['secret']; })();
add_filter('application_password_is_api_request', '__return_true');
McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'lv_editor', $sEd); wp_set_current_user($ed);
$wait();
add_filter('pre_http_request', $answer(['x-timberland-cache' => 'MISS']), 10, 3);
$rr = call('GET', "/mcp/pages/$sim/live");
ok($rr->get_status() === 200 && $rr->get_data()['verdict'] === 'likely_current' && !isset($rr->get_data()['probe']['body']), 'the tool route returns the verdict');
ok(!str_contains((string) json_encode($rr->get_data()), 'set-cookie'), 'and no cookie value');
remove_all_filters('pre_http_request');
ok(call('GET', "/mcp/pages/$draft/live")->get_data()['verdict'] === 'not_live', 'a draft through the route is not_live');
wp_set_current_user($admin);
ok(!isset(call('GET', '/mcp/pages/999999/live')->get_data()['verdict']), 'a missing page through the route gives no verdict');
echo "ALL OK\n";
