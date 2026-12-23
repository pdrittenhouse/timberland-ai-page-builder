<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Restore drill: a shared pattern is changed twice and put back, as a client would. */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpRestController;
use TimberlandAIPageBuilder\McpRuntime;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function call(string $m, string $route, array $params = []): WP_REST_Response {
    $r = new WP_REST_Request($m, '/taipb/v1' . $route);
    foreach ($params as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
$GLOBALS['wp_rest_server'] = null; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$admin = get_current_user_id();
$ed = wp_insert_user(['user_login' => 'drill_editor', 'user_pass' => wp_generate_password(20), 'user_email' => 'drill@example.test', 'role' => 'editor']);
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';
McpRuntime::setEnabled(true, $admin); McpRuntime::setPatternWrites(true, $admin);
wp_set_current_user($ed); McpAccess::request($ed); wp_set_current_user($admin); McpAccess::decide($ed, true, '', $admin);
wp_set_current_user($ed); $secret = McpAccess::createConnection($ed)['secret'];
add_filter('application_password_is_api_request', '__return_true');
McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'drill_editor', $secret); wp_set_current_user($ed);

$step = function (array $prep) use (&$step): array {
    $p = call('POST', '/mcp/patterns/prepare', $prep);
    if ($p->get_status() !== 200) { throw new LogicException('prepare failed: ' . json_encode($p->get_data())); }
    $d = $p->get_data();
    $a = call('POST', '/mcp/patterns/apply', ['prepared_id' => $d['prepared_id'], 'token' => $d['token'], 'impact_digest' => (string) ($d['impact_digest'] ?? '')]);
    if ($a->get_status() !== 200) { throw new LogicException('apply failed: ' . json_encode($a->get_data())); }
    return $a->get_data();
};
$fingerprint = fn(int $id): string => (string) call('GET', '/mcp/patterns/item', ['source' => 'synced', 'id' => (string) $id])->get_data()['fingerprint'];

$made = $step(['kind' => 'create', 'title' => 'Drill pattern', 'sync' => 'synced', 'markup' => $para('Version one')]);
$pid = (int) $made['pattern_id'];
$step(['kind' => 'available', 'pattern_id' => $pid, 'fingerprint' => $fingerprint($pid)]);
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Drill page', 'post_content' => '<!-- wp:block {"ref":' . $pid . '} /-->', 'post_author' => $admin]);
$render = fn(): string => do_blocks((string) get_post($page)->post_content);
ok(str_contains($render(), 'Version one'), 'the page shows version one through the shared pattern');

$e1 = $step(['kind' => 'edit', 'pattern_id' => $pid, 'fingerprint' => $fingerprint($pid), 'markup' => $para('Version two')]);
ok(str_contains($render(), 'Version two') && !str_contains($render(), 'Version one'), 'the change shows on the page that uses the pattern');
$e2 = $step(['kind' => 'edit', 'pattern_id' => $pid, 'fingerprint' => $fingerprint($pid), 'markup' => $para('Version three')]);
ok(str_contains($render(), 'Version three'), 'a second change shows too');

// Undo the second change using the revision the apply named.
$r1 = $step(['kind' => 'restore', 'pattern_id' => $pid, 'revision_id' => (int) $e2['restore_revision_id'], 'fingerprint' => $fingerprint($pid)]);
ok(str_contains($render(), 'Version two') && !str_contains($render(), 'Version three'), 'restoring the revision the second apply named puts version two back on the page');
// Undo the first change as well: the original is recoverable.
$r2 = $step(['kind' => 'restore', 'pattern_id' => $pid, 'revision_id' => (int) $e1['restore_revision_id'], 'fingerprint' => $fingerprint($pid)]);
ok(str_contains($render(), 'Version one') && !str_contains($render(), 'Version two'), 'restoring the revision the first apply named recovers the original');
ok(!empty($r2['restore_revision_id']), 'even a restore names the revision that undoes it');
$back = $step(['kind' => 'restore', 'pattern_id' => $pid, 'revision_id' => (int) $r2['restore_revision_id'], 'fingerprint' => $fingerprint($pid)]);
ok(str_contains($render(), 'Version two'), 'a restore can itself be undone');

// A stale fingerprint after someone else edits in the editor.
$fp = $fingerprint($pid);
wp_update_post(['ID' => $pid, 'post_content' => $para('Edited in the editor')]);
$stale = call('POST', '/mcp/patterns/prepare', ['kind' => 'edit', 'pattern_id' => $pid, 'fingerprint' => $fp, 'markup' => $para('Mine')]);
ok($stale->get_status() === 409 && str_contains($render(), 'Edited in the editor'), 'a change made in the editor in between is not overwritten');
ok(count(array_filter(wp_get_post_revisions($pid), fn($r) => !wp_is_post_autosave($r))) >= 5, 'every step left a revision behind');
echo "ALL OK\n";
