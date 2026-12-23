<?php
declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

final class ConversationStore
{
    private const DB_VERSION = '2';
    private const VERSION_OPTION = 'taipb_conversation_schema';
    public const MAX_BYTES = 131072;
    private const PRUNE_BATCH = 1000;

    /** Call from an explicit trusted init hook. Creates/upgrades tables only when opted in. */
    public static function install(): void
    {
        global $wpdb;
        $current = get_option(self::VERSION_OPTION, '');
        if (version_compare((string) $current, self::DB_VERSION, '>=')) {
            return;
        }
        // Both first install and schema upgrades require opt-in.
        if (!ConversationRuntime::draftsAllowed()) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $conv = self::table();
        $draft = self::draftTable();
        $receipts = self::receiptTable();

        dbDelta("CREATE TABLE {$conv} (
  owner_id bigint(20) unsigned NOT NULL,
  uuid char(36) NOT NULL,
  revision bigint(20) unsigned NOT NULL DEFAULT 1,
  payload longtext NOT NULL,
  updated_at bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (owner_id,uuid),
  KEY updated_at (updated_at)
) ENGINE=InnoDB {$charset};");

        dbDelta("CREATE TABLE {$draft} (
  request_key char(64) NOT NULL,
  digest char(64) NOT NULL,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  receipt char(48) NOT NULL DEFAULT '',
  created_at bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (request_key),
  KEY created_at (created_at)
) ENGINE=InnoDB {$charset};");

        dbDelta("CREATE TABLE {$receipts} (
  receipt_id char(48) NOT NULL,
  payload longtext NOT NULL,
  expires_at bigint(20) unsigned NOT NULL,
  PRIMARY KEY  (receipt_id),
  KEY expires_at (expires_at)
) ENGINE=InnoDB {$charset};");

        if (self::exists($conv) && self::exists($draft) && self::exists($receipts)
            && !$wpdb->last_error && self::columns($conv, ['owner_id', 'uuid', 'revision', 'payload', 'updated_at'])
            && self::columns($draft, ['request_key', 'digest', 'post_id', 'receipt', 'created_at'])
            && self::columns($receipts, ['receipt_id', 'payload', 'expires_at'])) {
            update_option(self::VERSION_OPTION, self::DB_VERSION, false);
        }
    }

    /** Returns the new revision, or 0 on rejection, conflict, or failure. $expected 0 creates. */
    public static function save(string $uuid, int $expected, array $payload): int
    {
        global $wpdb;
        $owner = self::owner(true);
        $uuid = self::uuid($uuid);
        if ($owner === 0 || $uuid === '' || $expected < 0) {
            return 0;
        }
        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32);
        if (!is_string($json) || strlen($json) > self::MAX_BYTES) {
            return 0;
        }
        $table = self::table();
        $now = time();
        $cutoff = self::cutoff();

        if ($expected === 0) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- optimistic-concurrency INSERT on the plugin's own table; a cache cannot arbitrate the duplicate key.
            $rows = $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (owner_id, uuid, revision, payload, updated_at) VALUES (%d, %s, 1, %s, %d) ON DUPLICATE KEY UPDATE revision = revision',
                $table, $owner, $uuid, $json, $now
            ));
            return $rows === 1 ? 1 : 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-set on revision, owner and expiry; the database row is the only authority.
        $rows = $wpdb->query($wpdb->prepare(
            'UPDATE %i SET payload = %s, revision = revision + 1, updated_at = %d
             WHERE owner_id = %d AND uuid = %s AND revision = %d AND updated_at > %d',
            $table, $json, $now, $owner, $uuid, $expected, $cutoff
        ));
        return $rows === 1 ? $expected + 1 : 0;
    }

    /** @return array{revision:int,payload:array}|null */
    public static function load(string $uuid): ?array
    {
        global $wpdb;
        $owner = self::owner(true);
        $uuid = self::uuid($uuid);
        if ($owner === 0 || $uuid === '') {
            return null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- authorization (owner), expiry and revision must come from the live row; a cached read could serve expired or stale history.
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT revision, payload, updated_at FROM %i WHERE owner_id = %d AND uuid = %s',
            self::table(), $owner, $uuid
        ), ARRAY_A);
        if (!is_array($row)) {
            return null;
        }
        if ((int) $row['updated_at'] <= self::cutoff()) {
            return null;
        }
        $payload = json_decode((string) $row['payload'], true, 32);
        return is_array($payload) ? ['revision' => (int) $row['revision'], 'payload' => $payload] : null;
    }

    /**
     * The caller's own conversations, newest first. Payloads are decoded only to pick out a title and counts.
     *
     * @return list<array{uuid:string,revision:int,updated_at:int,title:string,messages:int,has_proposal:bool,post_id:int}>
     */
    public static function summaries(int $limit = 50, int $offset = 0, int $postId = 0): array
    {
        global $wpdb;
        $owner = self::owner(true);
        if ($owner === 0) {
            return [];
        }
        // Conversations linked to one page: ConversationRestController writes title, target, post_id, messages in that order and every later write keeps it
        // (tests/integration/conversation-rest.php pins this), so a LIKE narrows the rows; the decoded value still decides.
        $like = $postId > 0 ? '%' . $wpdb->esc_like('"post_id":' . $postId . ',"messages"') . '%' : '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- authorization (owner) and expiry must come from live rows.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT uuid, revision, payload, updated_at FROM %i WHERE owner_id = %d AND updated_at > %d AND payload LIKE %s ORDER BY updated_at DESC LIMIT %d OFFSET %d',
            self::table(), $owner, self::cutoff(), $like, max(1, min(100, $limit)), max(0, $offset)
        ), ARRAY_A);
        $out = [];
        foreach ((array) $rows as $row) {
            $payload = json_decode((string) $row['payload'], true, 32);
            if (!is_array($payload)) {
                continue;
            }
            if ($postId > 0 && (int) ($payload['post_id'] ?? 0) !== $postId) {
                continue;
            }
            $out[] = [
                'uuid' => (string) $row['uuid'],
                'revision' => (int) $row['revision'],
                'updated_at' => (int) $row['updated_at'],
                'title' => is_string($payload['title'] ?? null) ? $payload['title'] : '',
                'messages' => is_array($payload['messages'] ?? null) ? count($payload['messages']) : 0,
                'has_proposal' => is_array($payload['proposal'] ?? null),
                'post_id' => (int) ($payload['post_id'] ?? 0),
            ];
        }
        return $out;
    }

    /** Allowed even when the runtime is disabled, so users can remove their data. */
    public static function delete(string $uuid): void
    {
        $owner = self::owner(false);
        $uuid = self::uuid($uuid);
        if ($owner !== 0 && $uuid !== '') {
            self::remove($owner, $uuid);
        }
    }

    /** Delete only if the row is still at `$revision` (nothing changed since it was read). Returns whether a row was removed. */
    public static function deleteAtRevision(string $uuid, int $revision): bool
    {
        global $wpdb;
        $owner = self::owner(false);
        $uuid = self::uuid($uuid);
        if ($owner === 0 || $uuid === '') {
            return false;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-delete on the caller's own row; nothing is cached.
        return 1 === $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE owner_id = %d AND uuid = %s AND revision = %d', self::table(), $owner, $uuid, $revision));
    }

    /** Daily cron callback; works regardless of the runtime enabled state. */
    public static function prune(): void
    {
        global $wpdb;
        self::pruneReceipts();
        $cutoff = self::cutoff();
        for ($i = 0; $i < 50; ++$i) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- retention deletion must act on live rows; the plugin's own table has no WordPress API.
            $rows = $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE updated_at <= %d LIMIT %d',
                self::table(), $cutoff, self::PRUNE_BATCH
            ));
            if ($rows < self::PRUNE_BATCH) {
                break;
            }
        }
    }

    /** Removes expired receipt rows (transients expire by themselves; table rows do not). */
    public static function pruneReceipts(): void
    {
        global $wpdb;
        if (!self::ready()) {
            return;
        }
        for ($i = 0; $i < 50; ++$i) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- retention deletion acts on live rows of the plugin's own table.
            $rows = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE expires_at <= %d LIMIT %d', self::receiptTable(), time(), self::PRUNE_BATCH));
            if ($rows < self::PRUNE_BATCH) {
                break;
            }
        }
    }

    public static function exporters(array $exporters): array
    {
        $exporters['taipb-conversations'] = [
            'exporter_friendly_name' => 'AI Page Builder conversations',
            'callback' => static function (string $email, int $page = 1): array {
                $user = get_user_by('email', $email);
                $rows = $user ? self::export($user->ID, $page) : [];
                $data = [];
                foreach ($rows as $row) {
                    $data[] = [
                        'group_id' => 'taipb-conversations',
                        'group_label' => 'AI Page Builder conversations',
                        'item_id' => 'conversation-' . $row['uuid'],
                        'data' => [['name' => 'History', 'value' => esc_html($row['payload'])]],
                    ];
                }
                return ['data' => $data, 'done' => count($data) < 20];
            },
        ];
        return $exporters;
    }

    public static function erasers(array $erasers): array
    {
        $erasers['taipb-conversations'] = [
            'eraser_friendly_name' => 'AI Page Builder conversations',
            'callback' => static function (string $email): array {
                $user = get_user_by('email', $email);
                $result = $user ? self::eraseEverywhere($user->ID) : ['removed' => 0, 'failed' => []];
                $messages = [];
                foreach ($result['failed'] as $site) {
                    $messages[] = sprintf('AI Page Builder conversations on site %d could not be erased. Retry the request.', $site);
                }
                // Core expects a result array here, never an exception. A failure is reported as retained data.
                return ['items_removed' => $result['removed'] > 0, 'items_retained' => $result['failed'] !== [], 'messages' => $messages, 'done' => true];
            },
        ];
        return $erasers;
    }

    /**
     * Erases the owner's history on every site of a multisite network (just this site otherwise). Never throws: it is called from core hooks
     * that expect no exception. Sites that fail are listed so the caller can report them.
     *
     * @return array{removed:int, failed:list<int>}
     */
    public static function eraseEverywhere(int $owner): array
    {
        $sites = is_multisite() ? get_sites(['fields' => 'ids', 'number' => 0]) : [get_current_blog_id()];
        $removed = 0;
        $failed = [];
        foreach ($sites as $site) {
            $site = (int) $site;
            $switch = is_multisite() && $site !== get_current_blog_id();
            try {
                if ($switch) {
                    switch_to_blog($site);
                }
                $removed += self::erase($owner);
            } catch (\Throwable $e) {
                $failed[] = $site;
                error_log('AI Page Builder: could not erase conversation history on site ' . $site . '.');
            } finally {
                if ($switch) {
                    restore_current_blog();
                }
            }
        }
        return ['removed' => $removed, 'failed' => $failed];
    }

    /** One site only, never throwing (it runs inside core hooks). `$site` 0 means the current site. */
    public static function eraseSite(int $owner, int $site = 0): int
    {
        $switch = $site > 0 && is_multisite() && $site !== get_current_blog_id();
        try {
            if ($switch) {
                switch_to_blog($site);
            }
            return self::erase($owner);
        } catch (\Throwable $e) {
            error_log('AI Page Builder: could not erase conversation history on a site.');
            return 0;
        } finally {
            if ($switch) {
                restore_current_blog();
            }
        }
    }

    /** Site-local deletion for account removal and approved WordPress erasure requests. */
    public static function erase(int $owner): int
    {
        global $wpdb;
        if ($owner < 1 || !get_option(self::VERSION_OPTION)) {
            return 0;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- privacy erasure must reach the database immediately; nothing is cached to invalidate.
        $deleted = $wpdb->delete(self::table(), ['owner_id' => $owner]);
        if (false === $deleted) {
            throw new \RuntimeException('Could not erase conversation history.');
        }
        return $deleted;
    }

    private static function export(int $owner, int $page): array
    {
        global $wpdb;
        if ($owner < 1 || !get_option(self::VERSION_OPTION)) {
            return [];
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- privacy export must read live rows, never cached ones.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT uuid, payload FROM %i WHERE owner_id = %d AND updated_at > %d ORDER BY uuid LIMIT 20 OFFSET %d',
            self::table(), $owner, self::cutoff(), 20 * max(0, $page - 1)
        ), ARRAY_A);
        if ($wpdb->last_error) {
            throw new \RuntimeException('Could not export conversation history.');
        }
        return $rows;
    }

    public static function receiptTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'taipb_receipts';
    }

    /** The schema this code needs is installed (conversation features were enabled at least once). */
    public static function ready(): bool
    {
        return get_option(self::VERSION_OPTION) === self::DB_VERSION;
    }

    public static function draftTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'taipb_draft_keys';
    }

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'taipb_conversations';
    }

    private static function owner(bool $requireEnabled): int
    {
        if (!is_user_logged_in() || ($requireEnabled && !current_user_can('edit_pages'))) {
            return 0;
        }
        if ($requireEnabled && !ConversationRuntime::enabled()) {
            return 0;
        }
        return self::ready() ? get_current_user_id() : 0;
    }

    private static function uuid(string $uuid): string
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid) === 1
            ? strtolower($uuid)
            : '';
    }

    /** Updated-at times at or before this are expired, whether or not the daily prune has removed them yet. */
    public static function expiry(): int
    {
        return self::cutoff();
    }

    private static function cutoff(): int
    {
        $options = get_option('taipb_settings', []);
        return ConversationRuntime::cutoff(time(), ConversationRuntime::months($options['conversation_months'] ?? null));
    }

    private static function remove(int $owner, string $uuid): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deletion of the caller's own conversation must be immediate; nothing is cached.
        $wpdb->query($wpdb->prepare(
            'DELETE FROM %i WHERE owner_id = %d AND uuid = %s',
            self::table(), $owner, $uuid
        ));
    }

    private static function columns(string $table, array $expected): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema introspection (SHOW COLUMNS) has no WordPress API and must reflect the live table.
        return !array_diff($expected, $wpdb->get_col($wpdb->prepare('SHOW COLUMNS FROM %i', $table)));
    }

    private static function exists(string $table): bool
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema introspection (SHOW TABLES) has no WordPress API and must reflect the live table.
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }
}
