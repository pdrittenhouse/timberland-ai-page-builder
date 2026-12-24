<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * The MCP switch and its settings. MCP is optional and OFF by default; it is separate from the dashboard and editor conversations.
 * Only an administrator (manage_options) can change it, from the MCP Access screen, or the host through the TAIPB_MCP constant.
 * Enabling MCP creates no credential and authorizes nobody: access is approved per person (McpAccess).
 *
 * Tables are per site (the current blog's prefix), like the conversation tables.
 */
final class McpRuntime
{
    public const OPTION = 'taipb_mcp_settings';
    /** The switch has its own option: saving notification settings can never write an old value of it back. */
    public const ENABLED_OPTION = 'taipb_mcp_enabled';
    private const SCHEMA_OPTION = 'taipb_mcp_schema';
    private const DB_VERSION = '2';
    public const AUDIT_MONTHS = 24;

    public static function accessTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'taipb_mcp_access';
    }

    public static function auditTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'taipb_mcp_audit';
    }

    public static function reviewTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'taipb_mcp_review';
    }

    /** @return array{enabled:bool,notify_enabled:bool,recipients:list<int>,notify_requester:bool} */
    public static function settings(): array
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];
        return [
            'enabled' => '1' === (string) get_option(self::ENABLED_OPTION, '0'),
            'notify_enabled' => true === ($stored['notify_enabled'] ?? false),
            'recipients' => array_values(array_unique(array_filter(array_map('intval', (array) ($stored['recipients'] ?? [])), static fn(int $id): bool => $id > 0))),
            'notify_requester' => true === ($stored['notify_requester'] ?? false),
        ];
    }

    /** Merges into the stored settings (so one form cannot erase another's keys). Callers check manage_options. The switch is not stored here (setEnabled). */
    public static function save(array $changes): void
    {
        unset($changes['enabled']);
        $now = array_merge(self::settings(), $changes);
        unset($now['enabled']);
        $now['recipients'] = array_values(array_unique(array_filter(array_map('intval', (array) $now['recipients']), static fn(int $id): bool => $id > 0)));
        update_option(self::OPTION, $now, false);
    }

    public const PATTERN_WRITES_OPTION = 'taipb_mcp_pattern_writes';

    /** Pattern writes over MCP: off by default, on only by an administrator (or the TAIPB_MCP_PATTERN_WRITES constant, which decides alone). */
    public static function patternWritesConfigured(): bool
    {
        if (defined('TAIPB_MCP_PATTERN_WRITES')) {
            return true === constant('TAIPB_MCP_PATTERN_WRITES');
        }
        return '1' === get_option(self::PATTERN_WRITES_OPTION, '0');
    }

    public static function patternWritesControlledByConstant(): bool
    {
        return defined('TAIPB_MCP_PATTERN_WRITES');
    }

    /** MCP itself must be on as well: the pattern switch never turns MCP on. */
    public static function patternWritesEnabled(): bool
    {
        return self::enabled() && self::patternWritesConfigured();
    }

    /** An administrator's choice (callers check manage_options). False when a constant decides. */
    public static function setPatternWrites(bool $on, int $actor): bool
    {
        if (self::patternWritesControlledByConstant()) {
            return false;
        }
        if ($on === self::patternWritesConfigured()) {
            return true;
        }
        update_option(self::PATTERN_WRITES_OPTION, $on ? '1' : '0', false);
        McpAccess::audit($on ? 'pattern_writes_on' : 'pattern_writes_off', 0, $actor, '');
        return true;
    }

    /** A wp-config constant, when defined, decides alone (true enables, anything else disables), so a host can lock the feature either way. */
    public static function controlled_by_constant(): bool
    {
        return defined('TAIPB_MCP');
    }

    public static function configured(): bool
    {
        if (self::controlled_by_constant()) {
            return true === constant('TAIPB_MCP');
        }
        return self::settings()['enabled'];
    }

    /** Checked server-side by every MCP route (McpGate) and again by McpDrafts::apply immediately before the draft writer runs. */
    public static function enabled(): bool
    {
        return self::configured() && did_action('init') > 0 && ConversationRuntime::missing() === [];
    }

    /** Who may ask for access: a user who can edit pages and has a role the plugin allows to generate content. Checked now, every time. */
    public static function eligible(int $userId): bool
    {
        $user = $userId > 0 ? get_userdata($userId) : false;
        if (!$user || !McpRevisions::mayUseSurface($userId)) {
            return false;
        }
        $allowed = (array) (Plugin::get_settings()['allowed_roles'] ?? ['administrator', 'editor']);
        return array_intersect($allowed, (array) $user->roles) !== [];
    }

    public static function boot(): void
    {
        if (self::configured() && ConversationRuntime::missing() === []) {
            self::install();
            ConversationStore::install(); // the reviewed draft writer keeps its request keys and receipts there
        }
    }

    public static function install(): void
    {
        global $wpdb;
        if (version_compare((string) get_option(self::SCHEMA_OPTION, ''), self::DB_VERSION, '>=')) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $access = self::accessTable();
        $audit = self::auditTable();
        dbDelta("CREATE TABLE {$access} (
  user_id bigint(20) unsigned NOT NULL,
  status varchar(12) NOT NULL,
  credential_uuid char(36) NOT NULL DEFAULT '',
  reason varchar(255) NOT NULL DEFAULT '',
  requested_at bigint(20) unsigned NOT NULL DEFAULT 0,
  decided_at bigint(20) unsigned NOT NULL DEFAULT 0,
  decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
  updated_at bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (user_id),
  KEY status (status)
) ENGINE=InnoDB {$charset};");
        dbDelta("CREATE TABLE {$audit} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  at bigint(20) unsigned NOT NULL,
  event varchar(32) NOT NULL,
  subject_id bigint(20) unsigned NOT NULL DEFAULT 0,
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  detail varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  KEY subject_id (subject_id),
  KEY at (at)
) ENGINE=InnoDB {$charset};");
        $review = self::reviewTable();
        dbDelta("CREATE TABLE {$review} (
  id char(36) NOT NULL,
  requester_id bigint(20) unsigned NOT NULL,
  kind varchar(8) NOT NULL,
  op varchar(16) NOT NULL,
  target_id bigint(20) unsigned NOT NULL DEFAULT 0,
  prepared_id char(36) NOT NULL,
  status varchar(10) NOT NULL,
  impact_digest varchar(64) NOT NULL DEFAULT '',
  detail longtext NOT NULL,
  record longtext NOT NULL,
  result longtext NOT NULL,
  note varchar(500) NOT NULL DEFAULT '',
  decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
  decided_at bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at bigint(20) unsigned NOT NULL,
  expires_at bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY requester_prepared (requester_id,prepared_id),
  KEY status_expires (status,expires_at)
) ENGINE=InnoDB {$charset};");
        if (self::tablesExist()) {
            update_option(self::SCHEMA_OPTION, self::DB_VERSION, false);
        }
    }

    public static function tablesExist(): bool
    {
        global $wpdb;
        foreach ([self::accessTable(), self::auditTable(), self::reviewTable()] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return false;
            }
        }
        return true;
    }

    /** Switching on or off is audited and never touches credentials. Returns false when the constant decides or the table could not be made. */
    public static function setEnabled(bool $on, int $actor): bool
    {
        if (self::controlled_by_constant()) {
            return false;
        }
        if ($on === self::settings()['enabled']) {
            return true;
        }
        update_option(self::ENABLED_OPTION, $on ? '1' : '0', false);
        if ($on) {
            self::install();
            ConversationStore::install();
        }
        McpAccess::audit($on ? 'mcp_enabled' : 'mcp_disabled', 0, $actor, '');
        McpRevisions::syncDeclaration();
        return true;
    }
}
