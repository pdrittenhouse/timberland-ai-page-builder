<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 1). */

use TimberlandAIPageBuilder\ConversationStore as Store;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function call(string $route, array $q = []): WP_REST_Response {
    $r = new WP_REST_Request('GET', '/taipb/v1' . $route);
    foreach ($q as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
function seed(array $usage, string $title): string {
    $uuid = wp_generate_uuid4();
    Store::save($uuid, 0, ['title' => $title, 'target' => 0, 'post_id' => 0, 'messages' => [], 'proposal' => null, 'applied' => null, 'usage' => $usage]);
    return $uuid;
}
$call = fn(?int $i, ?int $o, ?int $r = 0, ?int $w = 0) => ['input_tokens' => $i, 'output_tokens' => $o, 'cache_read_tokens' => $r, 'cache_write_tokens' => $w];

$admin = get_current_user_id();
$u = wp_generate_password(6, false);
$ed = wp_insert_user(['user_login' => 'ued-' . $u, 'user_pass' => wp_generate_password(), 'role' => 'editor']);
$sub = wp_insert_user(['user_login' => 'usub-' . $u, 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$wpdb->query("DELETE FROM {$wpdb->prefix}taipb_conversations");
$now = time();

// Admin: one Sonnet turn (2 calls) with cache figures; one Opus turn; one old turn outside a 30-day window; one unrated model; one unreported figure.
seed([
    ['at' => $now, 'model' => 'claude-sonnet-5-5', 'calls' => [$call(1000000, 100000, 500000, 200000), $call(1000000, 0)]],
    ['at' => $now, 'model' => 'claude-opus-5-5', 'calls' => [$call(1000000, 1000000)]],
    ['at' => $now - 90 * DAY_IN_SECONDS, 'model' => 'claude-opus-5-5', 'calls' => [$call(5, 5)]],
    ['at' => $now, 'model' => 'other-model', 'calls' => [$call(10, 10)]],
    ['at' => $now, 'model' => 'claude-sonnet-5-5', 'calls' => [$call(100, null)]],
], 'Admin conversation');
wp_set_current_user($ed);
seed([['at' => $now, 'model' => 'claude-sonnet-5-5', 'calls' => [$call(1000000, 0)]]], 'Editor conversation');

$tot = function (array $d) { return $d['totals']; };
// Sonnet turn: input 2,000,000 x 2 = 4.00; output 100,000 x 10/M = 1.00; cache read 500,000 x 0.10/M = 0.05; write 200,000 x 2.50/M = 0.50 -> 5.55
// Opus turn: 4 + 20 = 24.00. Editor: 2.00. Admin sonnet partial: input 100 -> 0.0002 (cost incomplete).
wp_set_current_user($admin);
$r = call('/conversations/usage', ['days' => 30]);
$d = $r->get_data();
ok($r->get_status() === 200 && ($r->get_headers()['Cache-Control'] ?? '') === 'private, no-store', 'admin gets usage, no-store');
ok($d['scope'] === 'site' && count($d['by_user']) === 2, 'admin sees the site with a row per user');
$T = $tot($d);
ok($T['turns'] === 5 && $T['calls'] === 6, 'turns and calls counted; the 90-day-old turn is outside the window');
ok($T['input_tokens'] === 4000110 && $T['output_tokens'] === 1100010 && $T['cache_read_tokens'] === 500000 && $T['cache_write_tokens'] === 200000, 'token categories summed as reported');
ok($T['unknown_figures'] === 1 && $T['cost_complete'] === false, 'an unreported figure is unknown (not zero) and marks the cost incomplete');
$sonnet = array_values(array_filter($d['by_model'], fn($m) => $m['model'] === 'claude-sonnet-5-5'))[0];
ok(abs($sonnet['cost'] - (5.55 + 0.0002 + 2.0)) < 1e-9, 'sonnet estimate matches the rate schedule');
$opus = array_values(array_filter($d['by_model'], fn($m) => $m['model'] === 'claude-opus-5-5'))[0];
ok(abs($opus['cost'] - 24.0) < 1e-9 && $opus['cost_complete'] === true, 'opus estimate matches the rate schedule');
$other = array_values(array_filter($d['by_model'], fn($m) => $m['model'] === 'other-model'))[0];
ok($other['rated'] === false && $other['cost'] == 0 && $other['cost_complete'] === false && $other['input_tokens'] === 10, 'a model without a rate shows tokens but no guessed cost');
ok(is_string($d['rates']['effective']) && $d['currency'] === 'USD' && count($d['notes']) >= 3, 'rate basis and coverage notes are reported');
ok($d['top_conversations'][0]['title'] === 'Admin conversation', 'top conversations ordered by cost');
ok(call('/conversations/usage', ['days' => 365])->get_data()['totals']['turns'] === 6, 'a wider window includes the older turn');

wp_set_current_user($ed);
$e = call('/conversations/usage')->get_data();
ok($e['scope'] === 'own' && $e['by_user'] === [] && $e['totals']['turns'] === 1 && abs($e['totals']['cost'] - 2.0) < 1e-9, 'an editor sees only their own usage and no per-user table');
ok(call('/conversations/usage', ['days' => 0])->get_status() === 400 && call('/conversations/usage', ['days' => 9999])->get_status() === 400, 'days is bounded');

add_filter('taipb_usage_rates', fn($r) => ['currency' => 'EUR', 'source' => 'test', 'effective' => '2030-01-01', 'models' => ['claude-sonnet-5-5' => ['input' => 1.0, 'output' => 1.0, 'cache_read' => 1.0, 'cache_write' => 1.0]]]);
$f = call('/conversations/usage')->get_data();
ok($f['currency'] === 'EUR' && abs($f['totals']['cost'] - 1.0) < 1e-9 && $f['rates']['effective'] === '2030-01-01', 'a replaced rate schedule changes the estimate and is labelled');
add_filter('taipb_usage_rates', fn($r) => ['currency' => 'USD', 'source' => 't', 'effective' => '2030-01-01', 'models' => ['claude-sonnet-5-5' => ['input' => 1.0, 'output' => 1.0]]]);
$g = call('/conversations/usage')->get_data();
ok($g['totals']['cost_complete'] === false, 'a rate schedule missing a category is not treated as free');
remove_all_filters('taipb_usage_rates');
// Expired rows are not counted even before the daily prune removes them.
$wpdb->query("UPDATE {$wpdb->prefix}taipb_conversations SET updated_at = 1000");
ok(call('/conversations/usage', ['days' => 365])->get_data()['totals']['turns'] === 0, 'expired or out-of-window rows are not counted');

wp_set_current_user($sub);
ok(call('/conversations/usage')->get_status() === 403, 'a subscriber is refused');
wp_set_current_user($admin);
$wpdb->query("DELETE FROM {$wpdb->prefix}taipb_conversations");
wp_delete_user($ed); wp_delete_user($sub);
echo "ALL OK\n";
