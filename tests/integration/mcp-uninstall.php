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
\TimberlandAIPageBuilder\McpRuntime::install(); // the tables the real uninstall must drop, so the check below is not satisfied by their absence
$taipbTables = ['taipb_history', 'taipb_conversations', 'taipb_draft_keys', 'taipb_receipts', 'taipb_mcp_access', 'taipb_mcp_audit', 'taipb_mcp_review'];
foreach ($taipbTables as $tb) { $wpdb->query($wpdb->prepare('CREATE TABLE IF NOT EXISTS %i (id INT)', $wpdb->prefix . $tb)); }
foreach ($taipbTables as $tb) { ok($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . $tb)) === $wpdb->prefix . $tb, 'before uninstall the table ' . $tb . ' exists'); }
$mine = ['taipb_settings', 'taipb_figma_token', 'taipb_design_reader_key', 'taipb_gap_log', 'taipb_curated_overrides', 'taipb_trusted_build_records', 'taipb_mcp_settings', 'taipb_mcp_enabled',
    'taipb_design_receipt_' . $hash, 'taipb_promotion_nonce_' . $hash, '_taipb_promotion_target_' . $hash, 'taipb_edit_plan_x1', '_transient_taipb_edit_plan_x2', '_transient_timeout_taipb_edit_plan_x2', '_transient_taipb_promotion_p1', '_transient_timeout_taipb_promotion_p1', 'taipb_mcp_rev_55', 'taipb_mcp_made_9', 'taipb_live_wait_abc', 'taipb_cache_wait_abc', '_transient_taipb_live_wait_t', '_transient_timeout_taipb_live_wait_t'];
foreach ($mine as $o) { update_option($o, 'seed', false); }
$theirs = ['timberland_other_setting', 'some_other_plugin_option', 'taipb_not_ours_prefixless', 'taipb_design_receipt', 'xtaipb_edit_plan_1', 'taipb_promotion_noncex', 'other_taipb_promotion_nonce_1', 'othertaipb_mcp_rev_1'];
foreach ($theirs as $o) { update_option($o, 'keep', false); }
update_option('timberland_governance_declaration', ['by' => 'another-plugin'], false);
update_user_option($admin, 'taipb_handoff_pending', ['x' => 1]);
update_user_option($admin, 'taipb_handoff_abandoned', ['x' => 1]);
update_user_option($admin, 'someone_elses_user_option', 'keep');
$page = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Keeps its markers']);
update_post_meta($page, '_taipb_promotion_owner', 'pkg'); update_post_meta($page, '_taipb_edit_owner', 7);
$pair = [];
if (class_exists('WP_Application_Passwords')) {
    $pair['mine'] = WP_Application_Passwords::create_new_application_password($admin, ['name' => 'plugin', 'app_id' => '6f1c1b9e-3c1d-4b7e-9a52-7c0f5e3b2a11']);
    $pair['theirs'] = WP_Application_Passwords::create_new_application_password($admin, ['name' => 'user made', 'app_id' => '']);
}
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
ok(get_post_meta($page, '_taipb_promotion_owner', true) === 'pkg' && (int) get_post_meta($page, '_taipb_edit_owner', true) === 7, 'post meta markers on content are deliberately kept');
if ($pair) {
    $left = array_column(WP_Application_Passwords::get_user_application_passwords($admin), 'name');
    ok(!in_array('plugin', $left, true) && in_array('user made', $left, true), 'the connection this plugin issued is removed and a password a person made is kept');
}
$tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'taipb_') . '%'));
ok($tables === [], 'the plugin\'s tables are gone (all seven existed before)');
echo "ALL OK\n";
