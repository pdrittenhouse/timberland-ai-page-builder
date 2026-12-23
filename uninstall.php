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

// MCP: its settings, its tables and its schema marker. Application passwords made for MCP are users' own credentials and are not touched here.
delete_option('taipb_mcp_settings');
delete_option('taipb_mcp_enabled');
delete_option('taipb_mcp_schema');

// Drop history table
global $wpdb;
foreach (['taipb_history', 'taipb_conversations', 'taipb_draft_keys', 'taipb_receipts', 'taipb_mcp_access', 'taipb_mcp_audit'] as $suffix) {
    $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $suffix));
}
