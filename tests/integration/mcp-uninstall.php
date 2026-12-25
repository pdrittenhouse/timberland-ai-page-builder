<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Runs the real uninstall.php: what it removes, and that it leaves other plugins' data alone.
 */

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
global $wpdb;
$admin = get_current_user_id();
$hash = str_repeat('a', 64);
$mine = ['taipb_settings', 'taipb_figma_token', 'taipb_design_reader_key', 'taipb_gap_log', 'taipb_curated_overrides', 'taipb_trusted_build_records', 'taipb_mcp_settings', 'taipb_mcp_enabled',
    'taipb_design_receipt_' . $hash, 'taipb_promotion_nonce_' . $hash, '_taipb_promotion_target_' . $hash, 'taipb_edit_plan_x1', '_transient_taipb_edit_plan_x2', 'taipb_mcp_rev_55', 'taipb_live_wait_abc'];
foreach ($mine as $o) { update_option($o, 'seed', false); }
$theirs = ['timberland_other_setting', 'some_other_plugin_option', 'taipb_not_ours_prefixless'];
foreach ($theirs as $o) { update_option($o, 'keep', false); }
update_option('timberland_governance_declaration', ['by' => 'another-plugin'], false);
update_user_option($admin, 'taipb_handoff_pending', ['x' => 1]);
update_user_option($admin, 'taipb_handoff_abandoned', ['x' => 1]);
update_user_option($admin, 'someone_elses_user_option', 'keep');
ok(get_user_option('taipb_handoff_pending', $admin) !== false, 'the seeded hand-off record exists before uninstall');
define('WP_UNINSTALL_PLUGIN', 'timberland-ai-page-builder/timberland-ai-page-builder.php');
include dirname(__DIR__, 2) . '/uninstall.php';
wp_cache_flush();
foreach ($mine as $o) {
    $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $o));
    ok($n === 0, 'uninstall removed ' . $o);
}
foreach ($theirs as $o) {
    $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $o));
    ok($n === 1, 'uninstall left ' . $o . ' alone');
}
$decl = get_option('timberland_governance_declaration');
ok(is_array($decl) && ($decl['by'] ?? '') === 'another-plugin', 'another plugin\'s governance declaration is kept');
ok(get_user_option('taipb_handoff_pending', $admin) === false && get_user_option('taipb_handoff_abandoned', $admin) === false, 'the hand-off user records are gone');
ok(get_user_option('someone_elses_user_option', $admin) === 'keep', 'other user options are kept');
$tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'taipb_') . '%'));
ok($tables === [], 'the plugin\'s tables are gone');
echo "ALL OK\n";
