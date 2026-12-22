<?php

/**
 * Cleanup on plugin uninstall.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Remove plugin options
delete_option('taipb_settings');
delete_option('taipb_manifest');
delete_option('taipb_usage_notes');

// Remove transient cache
delete_transient('taipb_manifest_cache');

// Conversation records are private per-site data. Ordinary deactivation retains them.
wp_clear_scheduled_hook('taipb_expire_conversations');
delete_option('taipb_conversation_schema');
if (is_multisite()) {
    delete_site_option('taipb_conversation_network');
}

// Drop history table
global $wpdb;
foreach (['taipb_history', 'taipb_conversations', 'taipb_draft_keys', 'taipb_receipts'] as $suffix) {
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $suffix));
}
