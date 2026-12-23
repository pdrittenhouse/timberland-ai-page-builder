<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Who may use MCP on this site: one row per person, moved between states by explicit human decisions, each with an audit entry.
 *
 *   (none) -> requested -> approved -> revoked
 *                |            |
 *                +-> denied   +-> (credential bound by the person)
 *                +-> withdrawn
 *
 * Every transition is a compare-and-set on the current status, so two administrators (or a double click) cannot both win and a stale form
 * cannot overwrite a newer decision. Approval authorizes a connection; it never grants a role or capability. The audit never holds credentials,
 * prompts or page content: only the event, the people involved, and a short administrator- or person-written reason.
 */
final class McpAccess
{
    public const REQUESTED = 'requested';
    public const APPROVED = 'approved';
    public const DENIED = 'denied';
    public const REVOKED = 'revoked';
    public const WITHDRAWN = 'withdrawn';
    /** After an administrator denies or revokes, the same person may ask again only after this long. A person's own withdrawal or revocation has no wait. */
    public const COOLDOWN = DAY_IN_SECONDS;
    public const REASON_MAX = 200;
    /** The fixed application identifier of connections made here: it identifies them among a person's other application passwords. */
    public const APP_ID = '6f1c1b9e-3c1d-4b7e-9a52-7c0f5e3b2a11';
    public const CREDENTIAL_NAME = 'AI Page Builder MCP';

    /** @return array<string,mixed>|null */
    public static function get(int $userId): ?array
    {
        global $wpdb;
        if (!McpRuntime::tablesExist()) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d', McpRuntime::accessTable(), $userId), ARRAY_A);
        return is_array($row) ? self::typed($row) : null;
    }

    /** @return list<array<string,mixed>> */
    public static function byStatus(string $status, int $limit = 200): array
    {
        global $wpdb;
        if (!McpRuntime::tablesExist()) {
            return [];
        }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE status = %s ORDER BY updated_at DESC LIMIT %d', McpRuntime::accessTable(), $status, $limit), ARRAY_A);
        return array_map([self::class, 'typed'], (array) $rows);
    }

    public static function pendingCount(): int
    {
        global $wpdb;
        if (!McpRuntime::configured() || !McpRuntime::tablesExist()) {
            return 0;
        }
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE status = %s', McpRuntime::accessTable(), self::REQUESTED));
    }

    /** @return list<array<string,mixed>> newest first */
    public static function history(int $limit = 50, int $subject = 0): array
    {
        global $wpdb;
        if (!McpRuntime::tablesExist()) {
            return [];
        }
        $where = $subject > 0 ? $wpdb->prepare('WHERE subject_id = %d OR actor_id = %d', $subject, $subject) : '';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM %i {$where} ORDER BY id DESC LIMIT %d", McpRuntime::auditTable(), $limit), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is prepared above.
        return (array) $rows;
    }

    /** When this event last happened for this person (0 if never). */
    public static function lastEventAt(string $event, int $subject): int
    {
        global $wpdb;
        if (!McpRuntime::tablesExist()) {
            return 0;
        }
        return (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(at) FROM %i WHERE event = %s AND subject_id = %d', McpRuntime::auditTable(), $event, $subject));
    }

    /** One short line. Never a credential, prompt or page content: callers pass fixed words, people's names or ids, and a bounded reason. */
    public static function audit(string $event, int $subject, int $actor, string $detail): void
    {
        global $wpdb;
        if (!McpRuntime::tablesExist()) {
            return;
        }
        $wpdb->insert(McpRuntime::auditTable(), [
            'at' => time(), 'event' => substr($event, 0, 32), 'subject_id' => max(0, $subject), 'actor_id' => max(0, $actor),
            'detail' => mb_substr((string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+/', '[email]', Redact::credentials($detail)), 0, 255), // no addresses either: the audit names people by number
        ]);
        // Old entries leave with a small batch, so the table needs no schedule of its own.
        if (wp_rand(1, 50) === 1) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE at < %d LIMIT 500', McpRuntime::auditTable(), time() - McpRuntime::AUDIT_MONTHS * 30 * DAY_IN_SECONDS));
        }
    }

    /** @return array<string,mixed>|\WP_Error */
    public static function request(int $userId): array|\WP_Error
    {
        global $wpdb;
        if (!McpRuntime::enabled()) {
            return new \WP_Error('taipb_mcp_disabled', 'MCP is not enabled on this site.', ['status' => 409]);
        }
        if (!McpRuntime::eligible($userId)) {
            return new \WP_Error('taipb_mcp_ineligible', 'Your account cannot request MCP access.', ['status' => 403]);
        }
        $now = time();
        $row = self::get($userId);
        if ($row === null) {
            $ok = $wpdb->query($wpdb->prepare(
                'INSERT IGNORE INTO %i (user_id, status, requested_at, updated_at) VALUES (%d, %s, %d, %d)',
                McpRuntime::accessTable(), $userId, self::REQUESTED, $now, $now
            ));
            if ($ok !== 1) {
                return new \WP_Error('taipb_mcp_pending', 'A request for this person already exists.', ['status' => 409]);
            }
        } else {
            if (in_array($row['status'], [self::REQUESTED, self::APPROVED], true)) {
                return new \WP_Error('taipb_mcp_' . ($row['status'] === self::REQUESTED ? 'pending' : 'approved'), $row['status'] === self::REQUESTED
                    ? 'A request is already waiting for an administrator.' : 'MCP access is already approved.', ['status' => 409]);
            }
            $byOther = in_array($row['status'], [self::DENIED, self::REVOKED], true) && (int) $row['decided_by'] !== $userId;
            if ($byOther && $now < (int) $row['decided_at'] + self::COOLDOWN) {
                return new \WP_Error('taipb_mcp_cooldown', 'An administrator recently ' . ($row['status'] === self::DENIED ? 'denied' : 'removed') . ' your access. You can ask again after '
                    . wp_date('Y-m-d H:i', (int) $row['decided_at'] + self::COOLDOWN) . '.', ['status' => 429]);
            }
            $ok = $wpdb->query($wpdb->prepare(
                "UPDATE %i SET status = %s, reason = '', requested_at = %d, decided_at = 0, decided_by = 0, credential_uuid = '', updated_at = %d WHERE user_id = %d AND status = %s",
                McpRuntime::accessTable(), self::REQUESTED, $now, $now, $userId, $row['status']
            ));
            if ($ok !== 1) {
                return new \WP_Error('taipb_mcp_changed', 'This request changed while you were asking. Reload and try again.', ['status' => 409]);
            }
        }
        self::audit('requested', $userId, $userId, '');
        McpNotifier::requested($userId);
        return self::get($userId) ?? [];
    }

    /** @return array<string,mixed>|\WP_Error */
    public static function withdraw(int $userId): array|\WP_Error
    {
        $row = self::get($userId);
        if ($row === null || $row['status'] !== self::REQUESTED) {
            return new \WP_Error('taipb_mcp_changed', 'There is no waiting request to withdraw.', ['status' => 409]);
        }
        if (!self::move($userId, self::REQUESTED, self::WITHDRAWN, $userId, '')) {
            return new \WP_Error('taipb_mcp_changed', 'This request changed. Reload and try again.', ['status' => 409]);
        }
        self::audit('withdrawn', $userId, $userId, '');
        return self::get($userId) ?? [];
    }

    /**
     * An administrator's decision. The caller has already checked manage_options and the nonce; this checks the state, so a stale or repeated
     * decision (or one for someone who has since lost eligibility) cannot be applied.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function decide(int $userId, bool $approve, string $reason, int $adminId): array|\WP_Error
    {
        if (!McpRuntime::enabled()) {
            return new \WP_Error('taipb_mcp_disabled', 'MCP is not enabled on this site.', ['status' => 409]);
        }
        if (!user_can($adminId, 'manage_options')) {
            return new \WP_Error('taipb_mcp_forbidden', 'Only an administrator can decide.', ['status' => 403]);
        }
        if ($approve && !McpRuntime::eligible($userId)) {
            return new \WP_Error('taipb_mcp_ineligible', 'This person can no longer use the plugin. The request cannot be approved.', ['status' => 409]);
        }
        $reason = self::cleanReason($reason);
        $to = $approve ? self::APPROVED : self::DENIED;
        if (!self::move($userId, self::REQUESTED, $to, $adminId, $reason)) {
            return new \WP_Error('taipb_mcp_changed', 'That request is no longer waiting (it was decided, withdrawn or changed). Reload the list.', ['status' => 409]);
        }
        self::audit($approve ? 'approved' : 'denied', $userId, $adminId, $reason);
        McpNotifier::decided($userId, $approve, $reason);
        return self::get($userId) ?? [];
    }

    /**
     * Ends someone's MCP access at once (the gate reads this row on every request). By an administrator, or by the person for their own.
     * Deleting the underlying application password is a separate, explicit choice: other uses of that credential are not ours to end.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public static function revoke(int $userId, int $actorId, bool $deleteCredential, string $reason = ''): array|\WP_Error
    {
        if ($actorId !== $userId && !user_can($actorId, 'manage_options')) {
            return new \WP_Error('taipb_mcp_forbidden', 'Only the person or an administrator can remove this access.', ['status' => 403]);
        }
        $row = self::get($userId);
        if ($row === null || $row['status'] !== self::APPROVED) {
            return new \WP_Error('taipb_mcp_changed', 'This person has no approved access to remove.', ['status' => 409]);
        }
        $reason = self::cleanReason($reason);
        // The row is moved only if it is still exactly as read, so a connection made a moment ago is the one deleted, not forgotten.
        for ($try = 0; $try < 3; ++$try) {
            $uuid = (string) $row['credential_uuid'];
            if (self::move($userId, self::APPROVED, self::REVOKED, $actorId, $reason, $uuid)) {
                break;
            }
            $row = self::get($userId);
            if ($row === null || $row['status'] !== self::APPROVED) {
                return new \WP_Error('taipb_mcp_changed', 'This access changed. Reload and try again.', ['status' => 409]);
            }
            if ($try === 2) {
                return new \WP_Error('taipb_mcp_changed', 'This access changed while it was being removed. Try again.', ['status' => 409]);
            }
        }
        self::audit('revoked', $userId, $actorId, $reason);
        if ($deleteCredential && $uuid !== '') {
            self::deleteCredential($userId, $uuid, $actorId);
        }
        return self::get($userId) ?? [];
    }

    /** Creates the person's own connection: an application password tagged with the plugin's app id, bound to the approved row. The secret is returned once. */
    public static function createConnection(int $userId): array|\WP_Error
    {
        global $wpdb;
        if (!McpRuntime::enabled()) {
            return new \WP_Error('taipb_mcp_disabled', 'MCP is not enabled on this site.', ['status' => 409]);
        }
        $row = self::get($userId);
        if ($row === null || $row['status'] !== self::APPROVED) {
            return new \WP_Error('taipb_mcp_not_approved', 'An administrator has not approved your MCP access.', ['status' => 403]);
        }
        if ($row['credential_uuid'] !== '') {
            return new \WP_Error('taipb_mcp_connected', 'You already have a connection. Remove it before making another.', ['status' => 409]);
        }
        if (!McpRuntime::eligible($userId)) {
            return new \WP_Error('taipb_mcp_ineligible', 'Your account cannot use MCP.', ['status' => 403]);
        }
        if (is_multisite()) {
            if (!function_exists('is_plugin_active_for_network')) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            if (!is_plugin_active_for_network(plugin_basename(TAIPB_PLUGIN_FILE))) {
                // An application password works across the whole network, but the restriction only exists where this plugin runs.
                return new \WP_Error('taipb_mcp_network', 'On a network, MCP connections need this plugin to be network-activated.', ['status' => 409]);
            }
        }
        if (!wp_is_application_passwords_available_for_user($userId)) {
            return new \WP_Error('taipb_mcp_no_app_passwords', 'Application passwords are not available for your account on this site (WordPress requires HTTPS, or a local environment, and they can be disabled by a plugin or setting).', ['status' => 409]);
        }
        $created = \WP_Application_Passwords::create_new_application_password($userId, ['name' => self::CREDENTIAL_NAME, 'app_id' => self::APP_ID]);
        if (is_wp_error($created)) {
            return new \WP_Error('taipb_mcp_credential_failed', 'The connection could not be created.', ['status' => 500]);
        }
        [$secret, $item] = $created;
        // Only one request binds: the row must still be approved and unbound.
        $bound = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET credential_uuid = %s, updated_at = %d WHERE user_id = %d AND status = %s AND credential_uuid = ''",
            McpRuntime::accessTable(), (string) $item['uuid'], time(), $userId, self::APPROVED
        ));
        if ($bound !== 1) {
            \WP_Application_Passwords::delete_application_password($userId, (string) $item['uuid']);
            return new \WP_Error('taipb_mcp_changed', 'Your access changed while the connection was made. Nothing was created.', ['status' => 409]);
        }
        self::audit('connection_created', $userId, $userId, '');
        return ['secret' => (string) $secret, 'uuid' => (string) $item['uuid'], 'name' => self::CREDENTIAL_NAME];
    }

    /** Removes the person's connection and its application password; the access stays approved so they can make another. */
    public static function removeConnection(int $userId, int $actorId): bool|\WP_Error
    {
        global $wpdb;
        if ($actorId !== $userId && !user_can($actorId, 'manage_options')) {
            return new \WP_Error('taipb_mcp_forbidden', 'Only the person or an administrator can remove this connection.', ['status' => 403]);
        }
        $row = self::get($userId);
        if ($row === null || $row['credential_uuid'] === '') {
            return new \WP_Error('taipb_mcp_changed', 'There is no connection to remove.', ['status' => 409]);
        }
        $uuid = (string) $row['credential_uuid'];
        $done = $wpdb->query($wpdb->prepare("UPDATE %i SET credential_uuid = '', updated_at = %d WHERE user_id = %d AND credential_uuid = %s", McpRuntime::accessTable(), time(), $userId, $uuid));
        if ($done !== 1) {
            return new \WP_Error('taipb_mcp_changed', 'This connection changed. Reload and try again.', ['status' => 409]);
        }
        self::deleteCredential($userId, $uuid, $actorId);
        return true;
    }

    /**
     * Deletes every application password this plugin issued, for every user. The restriction to the MCP routes exists only while this plugin runs, so
     * the credentials must not outlive it (deactivation and uninstall call this).
     */
    public static function deleteAllCredentials(): int
    {
        global $wpdb;
        $count = 0;
        foreach (get_users(['meta_key' => \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, 'fields' => 'ID', 'number' => -1, 'blog_id' => 0]) as $userId) {
            foreach (\WP_Application_Passwords::get_user_application_passwords((int) $userId) as $item) {
                if (hash_equals(self::APP_ID, (string) ($item['app_id'] ?? '')) && true === \WP_Application_Passwords::delete_application_password((int) $userId, (string) $item['uuid'])) {
                    $count++;
                    // Keep the approval rows honest (on this site): no dangling connection that would block making a new one after reactivation.
                    if (McpRuntime::tablesExist()) {
                        $wpdb->update(McpRuntime::accessTable(), ['credential_uuid' => '', 'updated_at' => time()], ['user_id' => (int) $userId, 'credential_uuid' => (string) $item['uuid']]);
                        self::audit('credential_deleted', (int) $userId, get_current_user_id(), 'deleted with the plugin (deactivation or uninstall)');
                    }
                }
            }
        }
        return $count;
    }

    private static function deleteCredential(int $userId, string $uuid, int $actorId): void
    {
        $gone = \WP_Application_Passwords::delete_application_password($userId, $uuid);
        self::audit($gone === true ? 'credential_deleted' : 'credential_missing', $userId, $actorId, '');
    }

    /** A person who is deleted loses MCP access with them, on every site of a network. */
    public static function onUserDeleted(int $userId): void
    {
        $sites = is_multisite() ? get_sites(['fields' => 'ids', 'number' => 0]) : [get_current_blog_id()];
        foreach ($sites as $site) {
            self::eraseOnSite($userId, (int) $site, 'user_deleted');
        }
    }

    /** A person removed from one site of a network keeps their account but not their approval there (it would otherwise come back if they were re-added). */
    public static function onUserRemovedFromSite(int $userId, int $site = 0): void
    {
        self::eraseOnSite($userId, $site, 'removed_from_site');
    }

    private static function eraseOnSite(int $userId, int $site, string $event): void
    {
        global $wpdb;
        $switch = $site > 0 && is_multisite() && $site !== get_current_blog_id();
        try {
            if ($switch) {
                switch_to_blog($site);
            }
            if (McpRuntime::tablesExist()) {
                $row = self::get($userId);
                if ($row !== null) {
                    $wpdb->delete(McpRuntime::accessTable(), ['user_id' => $userId]);
                    // The application password belongs to the account (on a network, to every site), so leaving a site must not leave it working.
                    if ($event === 'removed_from_site' && (string) $row['credential_uuid'] !== '') {
                        self::deleteCredential($userId, (string) $row['credential_uuid'], get_current_user_id());
                    }
                    self::audit($event, $userId, get_current_user_id(), 'status was ' . (string) $row['status']);
                }
            }
        } catch (\Throwable $e) {
            error_log('AI Page Builder: could not remove MCP access on site ' . $site . '.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational, no data.
        } finally {
            if ($switch) {
                restore_current_blog();
            }
        }
    }

    public static function cleanReason(string $reason): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', sanitize_textarea_field($reason))), 0, self::REASON_MAX);
    }

    /** One compare-and-set transition. True when this call made it. */
    private static function move(int $userId, string $from, string $to, int $actor, string $reason, ?string $expectCredential = null): bool
    {
        global $wpdb;
        $guard = $expectCredential === null ? '' : $wpdb->prepare(' AND credential_uuid = %s', $expectCredential);
        $done = $wpdb->query($wpdb->prepare(
            "UPDATE %i SET status = %s, reason = %s, decided_at = %d, decided_by = %d, credential_uuid = '', updated_at = %d WHERE user_id = %d AND status = %s" . $guard, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $guard is prepared above.
            McpRuntime::accessTable(), $to, $reason, time(), $actor, time(), $userId, $from
        ));
        return $done === 1;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function typed(array $row): array
    {
        foreach (['user_id', 'requested_at', 'decided_at', 'decided_by', 'updated_at'] as $k) {
            $row[$k] = (int) $row[$k];
        }
        return $row;
    }

    /** Personal data export: this person's access record and the audit lines about them on this site. */
    public static function exporters(array $exporters): array
    {
        $exporters['taipb-mcp'] = [
            'exporter_friendly_name' => 'AI Page Builder MCP access',
            'callback' => static function (string $email, int $page = 1): array {
                $user = get_user_by('email', $email);
                $data = [];
                if ($user) {
                    $row = self::get($user->ID);
                    if ($row !== null) {
                        $data[] = ['group_id' => 'taipb-mcp', 'group_label' => 'AI Page Builder MCP access', 'item_id' => 'mcp-access-' . $user->ID, 'data' => [
                            ['name' => 'Status', 'value' => (string) $row['status']], ['name' => 'Requested', 'value' => self::stamp((int) $row['requested_at'])],
                            ['name' => 'Decided', 'value' => self::stamp((int) $row['decided_at'])], ['name' => 'Reason', 'value' => (string) $row['reason']],
                        ]];
                    }
                    foreach (self::history(500, $user->ID) as $event) {
                        $data[] = ['group_id' => 'taipb-mcp', 'group_label' => 'AI Page Builder MCP access', 'item_id' => 'mcp-audit-' . $event['id'], 'data' => [
                            ['name' => 'Event', 'value' => (string) $event['event']], ['name' => 'When', 'value' => self::stamp((int) $event['at'])], ['name' => 'Detail', 'value' => (string) $event['detail']],
                        ]];
                    }
                }
                return ['data' => $data, 'done' => true];
            },
        ];
        return $exporters;
    }

    /** Erasure removes the access record. Audit lines are a security record: they stay, identify the person by number only, and are reported as retained. */
    public static function erasers(array $erasers): array
    {
        $erasers['taipb-mcp'] = [
            'eraser_friendly_name' => 'AI Page Builder MCP access',
            'callback' => static function (string $email): array {
                global $wpdb;
                $user = get_user_by('email', $email);
                $removed = false;
                $retained = false;
                if ($user && McpRuntime::tablesExist()) {
                    $row = self::get($user->ID);
                    if ($row !== null) {
                        if ($row['credential_uuid'] !== '') {
                            \WP_Application_Passwords::delete_application_password($user->ID, (string) $row['credential_uuid']);
                        }
                        $removed = (bool) $wpdb->delete(McpRuntime::accessTable(), ['user_id' => $user->ID]);
                    }
                    $retained = self::history(1, $user->ID) !== [];
                }
                return ['items_removed' => $removed, 'items_retained' => $retained, 'messages' => $retained ? ['MCP audit entries about this account are kept as a security record. They name the account by number only.'] : [], 'done' => true];
            },
        ];
        return $erasers;
    }

    private static function stamp(int $t): string
    {
        return $t > 0 ? gmdate('Y-m-d H:i:s', $t) . ' UTC' : '';
    }
}
