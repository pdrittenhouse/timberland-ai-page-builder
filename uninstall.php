<?php

/**
 * Cleanup on plugin uninstall.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// MCP: the connections this plugin issued (they are only restricted while the plugin runs), its settings, tables and schema marker.
// Application passwords people made themselves (any other app id) are not touched.
if (class_exists('WP_Application_Passwords')) {
    foreach (get_users(['meta_key' => WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, 'fields' => 'ID', 'number' => -1, 'blog_id' => 0]) as $taipb_user) {
        foreach (WP_Application_Passwords::get_user_application_passwords((int) $taipb_user) as $taipb_item) {
            if (($taipb_item['app_id'] ?? '') === '6f1c1b9e-3c1d-4b7e-9a52-7c0f5e3b2a11') {
                WP_Application_Passwords::delete_application_password((int) $taipb_user, (string) $taipb_item['uuid']);
            }
        }
    }
}
// Everything below is per site: on a network every site has its own options and tables, and WordPress runs this file once, so it visits each site.
$taipbClean = static function (): void {
    // Remove plugin options
    delete_option('taipb_settings');
    delete_option('taipb_manifest');
    delete_option('taipb_usage_notes');
    // Stored credentials and working records this plugin wrote: gone with the plugin.
    foreach (['taipb_figma_token', 'taipb_design_reader_key', 'taipb_gap_log', 'taipb_curated_overrides', 'taipb_trusted_build_records'] as $taipbOpt) {
        delete_option($taipbOpt);
    }

    // Remove transient cache
    delete_transient('taipb_manifest_cache');

    // Conversation records are private per-site data. Ordinary deactivation retains them.
    wp_clear_scheduled_hook('taipb_expire_conversations');
    delete_option('taipb_conversation_schema');

    delete_option('taipb_mcp_settings');
    delete_option('taipb_mcp_enabled');
    delete_option('taipb_mcp_pattern_writes');
    delete_option('taipb_mcp_revision_writes');
    // Our governance record (a record left switched on would make Timberland Extended refuse revision applies). Only our own record.
    if (is_array($taipbDeclaration = get_option('timberland_governance_declaration', null)) && ($taipbDeclaration['by'] ?? '') === 'timberland-ai-page-builder') {
        delete_option('timberland_governance_declaration');
    }
    delete_option('taipb_mcp_review');
    delete_option('taipb_mcp_review_days');
    delete_option('taipb_mcp_schema');

    // Drop history table
    global $wpdb;
    // Per-user hand-off records (stored per site, as user options) and the option families the design and promotion paths write.
    foreach (['taipb_handoff_pending', 'taipb_handoff_abandoned'] as $taipbUserKey) {
        delete_metadata('user', 0, $wpdb->get_blog_prefix() . $taipbUserKey, '', true);
    }
    foreach (['taipb_design_receipt_', 'taipb_promotion_nonce_', '_taipb_promotion_target_', 'taipb_edit_plan_', '_transient_taipb_edit_plan_', '_transient_timeout_taipb_edit_plan_', '_transient_taipb_promotion_', '_transient_timeout_taipb_promotion_'] as $taipbFamily) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($taipbFamily) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time uninstall clean-up
    }
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('taipb_mcp_rev_') . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time uninstall clean-up
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('taipb_mcp_made_') . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time uninstall clean-up
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('taipb_live_wait_') . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time uninstall clean-up
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('taipb_cache_wait_') . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time uninstall clean-up
    foreach (['taipb_live_wait_', 'taipb_cache_wait_'] as $taipbWait) { // now transients: the value row and its timeout row
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like('_transient_' . $taipbWait) . '%', $wpdb->esc_like('_transient_timeout_' . $taipbWait) . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time uninstall
    }
    wp_cache_flush(); // rows above were removed with raw SQL: do not leave copies (promotion transients live only in a persistent object cache) behind
    foreach (['taipb_history', 'taipb_conversations', 'taipb_draft_keys', 'taipb_receipts', 'taipb_mcp_access', 'taipb_mcp_audit', 'taipb_mcp_review'] as $suffix) {
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $suffix));
    }
};
if (function_exists('is_multisite') && is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $taipbSite) {
        switch_to_blog((int) $taipbSite);
        $taipbClean();
        restore_current_blog();
    }
} else {
    $taipbClean();
}
