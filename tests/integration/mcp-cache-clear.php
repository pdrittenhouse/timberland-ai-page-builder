<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Human-only cache clear (Phase 8, S3b): the framework's own invalidation, what is observed before and after, who may do it, and that no MCP route or tool can.
 */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpAdmin;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRevisionGovernance;
use TimberlandAIPageBuilder\McpRevisions;
use TimberlandAIPageBuilder\McpCacheClear;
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



const C = '\\Timberland\\Framework\\Cache';
if (!class_exists(C)) { echo "SKIPPED: the framework cache is not available in this run\n"; return; }
global $wp_rewrite; $wp_rewrite->set_permalink_structure('/%postname%/');
$ed = $mk('cc_editor', 'editor'); $au = $mk('cc_author', 'author'); $co = $mk('cc_contrib', 'contributor');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
$mkpage = fn(string $t, string $s = 'publish') => wp_insert_post(['post_type' => 'page', 'post_status' => $s, 'post_title' => $t, 'post_content' => $para($t)]);
$p = $mkpage('Cache page'); $q = $mkpage('Other cache page'); $draft = $mkpage('Cache draft', 'draft');
$loc = get_locale();
$seed = function (int $id) use ($loc) {
    call_user_func([C, 'set'], "page_{$id}_{$loc}", ['html' => 'x', 'created_at' => time(), 'policy_version' => 2], 'timberland_page_cache', 3600);
    call_user_func([C, 'set'], 'post_blocks_' . $id, ['b'], 'timberland_blocks', 3600);
    call_user_func([C, 'set'], 'page_styles_' . $id, 'css', 'timberland_templates', 3600);
    update_option('_transient_timberland_block_' . $id . '_abc', 'rendered', false); // as the framework stores block renderings in the database
};
$has = fn(string $k, string $g) => call_user_func([C, 'get'], $k, $g) !== false;
$seed($p); $seed($q);
// The framework runs each post's clear once per request and modified time; the pages above were just saved in THIS request, so make it look like a later request (as on the screen).
$wpdb->update($wpdb->posts, ['post_modified_gmt' => gmdate('Y-m-d H:i:s', time() + 60)], ['ID' => $p]); clean_post_cache($p);
ok($has("page_{$p}_{$loc}", 'timberland_page_cache') && $has('post_blocks_' . $p, 'timberland_blocks'), 'the layers are populated before the clear');

// ---- Who may.
ok(McpCacheClear::mayClear($ed, $p) && McpCacheClear::mayClear($admin, $p), 'an editor and an administrator may clear a published page');
ok(!McpCacheClear::mayClear($co, $p) && !McpCacheClear::mayClear($au, $p), 'a contributor and an author (who cannot publish pages) may not');
ok(!McpCacheClear::mayClear($ed, $draft) && !McpCacheClear::mayClear($ed, 999999), 'a draft or a missing page is not cleared');
wp_set_current_user($co);
ok(code2(McpCacheClear::clear($p, $co)) === 'taipb_cache_forbidden' && $has("page_{$p}_{$loc}", 'timberland_page_cache'), 'a refused person clears nothing');
function code2($v): string { return is_wp_error($v) ? (string) $v->get_error_code() : ''; }
wp_set_current_user($ed);
ok(code2(McpCacheClear::clear($p, $admin)) === 'taipb_cache_forbidden', 'one person cannot clear in another person\'s name');

// ---- The clear itself.
$r = McpCacheClear::clear($p, $ed);
ok(!is_wp_error($r), 'the editor clears the page\'s cache: ' . json_encode(is_wp_error($r) ? $r->get_error_message() : 'ok'));
$byLayer = array_column($r['layers'], null, 'layer');
ok($byLayer['stored page copies for this page']['before'] === 1 && $byLayer['stored page copies for this page']['after'] === 0 && $byLayer['stored page copies for this page']['result'] === 'cleared', 'the page copy was seen stored and then gone');
ok($byLayer['stored block list']['after'] === 0 && $byLayer['stored page styles']['after'] === 0 && $byLayer['stored block renderings (in the database)']['after'] === 0, 'the block list, styles and renderings are gone');
ok(!$has("page_{$p}_{$loc}", 'timberland_page_cache') && !$has('post_blocks_' . $p, 'timberland_blocks') && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = '_transient_timberland_block_{$p}_abc'") === 0, 'and really read as gone through the framework');
ok($r['every_stored_page_made_cold'] === true && !$has("page_{$q}_{$loc}", 'timberland_page_cache') && str_contains($r['note'], 'cold'), 'the framework makes every stored page cold, and the result says so (another page\'s copy is gone too)');
ok(str_contains($r['not_touched'], 'CDN') && str_contains($r['not_touched'], 'cannot be verified'), 'a CDN, host cache or browser is reported as not touched and not verifiable');
ok(!str_contains(json_encode($r), 'rendered') && !str_contains(json_encode($r), '"html"'), 'the report holds counts, never stored contents');
ok(code2(McpCacheClear::clear($p, $ed)) === 'taipb_cache_rate_limited', 'a second clear of the same page within moments is refused');
$wpdbRow = $wpdb->get_row("SELECT event, subject_id, actor_id, detail FROM {$wpdb->prefix}taipb_mcp_audit WHERE event = 'cache_cleared' ORDER BY id DESC LIMIT 1", ARRAY_A);
ok(is_array($wpdbRow) && (int) $wpdbRow['subject_id'] === $p && (int) $wpdbRow['actor_id'] === $ed && str_contains($wpdbRow['detail'], 'stored page copies for this page 1->0'), 'the clear is recorded in the audit log with what was observed');

// ---- Nothing stored: reported as such, not as cleared.
delete_transient('taipb_cache_wait_' . $p);
wp_set_current_user($admin);
$r2 = McpCacheClear::clear($p, $admin);
ok(!is_wp_error($r2) && array_column($r2['layers'], 'result')[0] === 'nothing stored', 'when nothing was stored the result says "nothing stored", not "cleared"');

// ---- No way for MCP: no route, no tool, no connection.
$routes = array_keys(rest_get_server()->get_routes('taipb/v1'));
ok([] === array_filter($routes, fn($r) => preg_match('/cache|clear|purge|flush/i', $r)), 'no REST route of this plugin names a cache clear: ' . implode(' ', array_filter($routes, fn($r) => preg_match('/cache|clear|purge|flush/i', $r))));
$bridge = (string) file_get_contents(dirname(__DIR__, 2) . '/mcp-bridge/server.mjs');
ok(!preg_match("/tool\\('[a-z_]*(cache|clear|purge|flush)/i", $bridge), 'and no MCP tool does');
$sEd = (function () use ($admin, $ed) { wp_set_current_user($ed); McpAccess::request($ed); wp_set_current_user($admin); McpAccess::decide($ed, true, '', $admin); wp_set_current_user($ed); return McpAccess::createConnection($ed)['secret']; })();
add_filter('application_password_is_api_request', '__return_true');
McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'cc_editor', $sEd); wp_set_current_user($ed);
foreach (['/mcp/cache/clear', '/mcp/pages/' . $p . '/cache', '/mcp/pages/' . $p . '/clear-cache'] as $route) {
    ok(in_array(call('POST', $route)->get_status(), [404, 405], true) && call('GET', $route)->get_status() === 404, "a connected editor cannot reach $route");
}

// ---- The screen: only a signed-in person's form, escaped output, shown once.
wp_set_current_user($admin);
set_transient('taipb_mcp_cache_' . $admin, ['cleared_for' => 5, 'layers' => [['layer' => '<b>x</b>', 'before' => 1, 'after' => 0, 'result' => '<script>1</script>']], 'note' => '<img src=x>', 'not_touched' => 'n'], 300);
$m = new ReflectionMethod(McpAdmin::class, 'cacheResult'); $m->setAccessible(true);
$html = (string) $m->invoke(null, $admin);
ok(!str_contains($html, '<script>') && !str_contains($html, '<img') && !str_contains($html, '<b>') && str_contains($html, '&lt;script&gt;'), 'the result on the screen is escaped');
ok((string) $m->invoke(null, $admin) === '', 'and shown once');

// ---- The screen handler, through McpAdmin::handle().
set_current_screen('dashboard');
add_filter('wp_die_handler', fn() => function ($m) { throw new RuntimeException(is_string($m) ? $m : 'died'); });
add_filter('wp_redirect', function ($l) { throw new RuntimeException('redirected'); });
$form = function (array $p) { $_GET['page'] = McpAdmin::SLUG; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $p; try { McpAdmin::handle(); return 'returned'; } catch (RuntimeException $e) { return $e->getMessage() === 'redirected' ? 'redirected' : 'died'; } };
$blog = get_current_blog_id();
$table = McpTables();
function McpTables(): string { return TimberlandAIPageBuilder\McpRuntime::reviewTable(); }
$file = function (int $page, string $status, int $by) use ($wpdb, $table): string {
    $r = McpReview::filePublish($by, $page, 'fp', ['title' => 'T', 'summary' => 's', 'diff' => [], 'warnings' => []]);
    $wpdb->update($table, ['status' => $status], ['id' => $r['request_id']]);
    return (string) $r['request_id'];
};
$audits = fn() => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}taipb_mcp_audit WHERE event = 'cache_cleared'");
$post = fn(string $request, string $nonce, int $b): array => ['taipb_mcp' => 'cache_clear', 'request' => $request, 'note' => '', 'taipb_blog' => $b, '_taipb_nonce' => $nonce];
$nonce = fn(string $rid) => wp_create_nonce('taipb_mcp_cache_clear_' . $rid);
$page2 = $mkpage('Handler page'); $seed($page2);
$wpdb->update($wpdb->posts, ['post_modified_gmt' => gmdate('Y-m-d H:i:s', time() + 120)], ['ID' => $page2]); clean_post_cache($page2);
$stored = fn(int $id) => $has("page_{$id}_{$loc}", 'timberland_page_cache');
$approved = $file($page2, 'approved', $ed); $pendingR = $file($page2, 'pending', $ed); $declined = $file($page2, 'declined', $ed);
$before = $audits();
wp_set_current_user($ed);
ok($form($post($approved, 'bad', $blog)) === 'died' && $stored($page2) && $audits() === $before, 'a bad nonce is refused and nothing is cleared');
ok($form($post($approved, $nonce($approved), $blog + 1)) === 'died' && $stored($page2), 'a form from another site is refused');
ok($form($post($approved, wp_create_nonce('taipb_mcp_live_check_' . $approved), $blog)) === 'died' && $stored($page2), 'a nonce for another action is refused');
ok($form($post($pendingR, $nonce($pendingR), $blog)) === 'redirected' && $stored($page2) && get_transient('taipb_mcp_notice_' . $ed)['ok'] === false && $audits() === $before, 'a request that is not approved cannot be used (an error notice, nothing cleared)');
ok($form($post($declined, $nonce($declined), $blog)) === 'redirected' && $stored($page2) && $audits() === $before, 'neither can a declined one');
wp_set_current_user($co);
ok($form($post($approved, $nonce($approved), $blog)) === 'redirected' && $stored($page2) && $audits() === $before, 'someone who cannot see the request cannot clear from it');
wp_set_current_user($ed);
$wpdb->update($wpdb->posts, ['post_status' => 'trash'], ['ID' => $page2]); clean_post_cache($page2);
ok($form($post($approved, $nonce($approved), $blog)) === 'redirected' && $stored($page2) && $audits() === $before, 'a page trashed after approval is refused');
$wpdb->update($wpdb->posts, ['post_status' => 'publish'], ['ID' => $page2]); clean_post_cache($page2);
$kindOther = $file($page2, 'approved', $ed); $wpdb->update($table, ['kind' => 'draft'], ['id' => $kindOther]);
ok($form($post($kindOther, $nonce($kindOther), $blog)) === 'redirected' && $stored($page2) && $audits() === $before, 'an approved request of another kind is refused');
// A requester who can see their own approved request but cannot publish the page (a contributor): refused, nothing cleared.
wp_set_current_user($co);
$mine = $file($page2, 'approved', $co);
ok($form($post($mine, $nonce($mine), $blog)) === 'redirected' && $stored($page2) && $audits() === $before && get_transient('taipb_mcp_notice_' . $co)['ok'] === false, 'a requester who cannot publish the page cannot clear its cache from their own request');
wp_set_current_user($ed);
ok($form($post($approved, $nonce($approved), $blog)) === 'redirected' && !$stored($page2) && $audits() === $before + 1 && get_transient('taipb_mcp_notice_' . $ed)['ok'] === true && is_array(get_transient('taipb_mcp_cache_' . $ed)), 'the right person, with a good form on an approved publish, clears: the result is kept for the screen and one audit row written');
ob_start(); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen, 'cache invalidation ran for page #' . $page2) && str_contains($screen, 'at least one layer was seen to be cleared') && !str_contains($screen, 'Cache cleared'), 'the screen words the outcome from what was seen');
wp_set_current_user($admin);
ob_start(); $_GET['page'] = McpAdmin::SLUG; McpAdmin::render(); $screen = (string) ob_get_clean(); unset($_GET['page']);
ok(str_contains($screen, 'Page cache clear run') && str_contains($screen, 'post #' . $page2), 'the audit log names the page, not a person');
echo "ALL OK\n";
