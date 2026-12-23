<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * The one check every MCP route (and, later, every MCP write just before it commits) goes through. Nothing is cached between requests:
 * the switch, the person's current capabilities and role, their approval and the credential the request authenticated with are all read now.
 * A permitted person cannot gain anything through a tool: this checks, it never grants.
 */
final class McpGate
{
    /** UUID of the application password that authenticated this request, and for whom. Both are needed: a uuid alone is not an identity. */
    private static string $credential = '';
    private static int $credentialUser = 0;

    public static function register(): void
    {
        // Cleared at the start of every authentication pass, so nothing can carry over from an earlier request in a long-lived process.
        add_filter('determine_current_user', static function ($user) {
            self::forgetCredential();
            return $user;
        }, 1);
        add_action('application_password_did_authenticate', [self::class, 'capture'], 10, 2);
    }

    /** @param array<string,mixed> $item */
    public static function capture($user, $item = []): void
    {
        self::$credential = is_array($item) ? (string) ($item['uuid'] ?? '') : '';
        self::$credentialUser = $user instanceof \WP_User ? (int) $user->ID : 0;
    }

    /** The application password this request authenticated with, '' when it was not an application password (or not for the current user). */
    public static function credential(): string
    {
        return self::$credentialUser > 0 && self::$credentialUser === get_current_user_id() ? self::$credential : '';
    }

    /** For tests that stand in for a real application-password request. */
    public static function forgetCredential(): void
    {
        self::$credential = '';
        self::$credentialUser = 0;
    }

    /** @return true|\WP_Error */
    public static function authorize(): bool|\WP_Error
    {
        if (!McpRuntime::enabled()) {
            return new \WP_Error('taipb_mcp_disabled', 'MCP is not enabled on this site.', ['status' => 403]);
        }
        $userId = get_current_user_id();
        if ($userId <= 0) {
            return new \WP_Error('taipb_mcp_auth', 'Sign in with your MCP connection.', ['status' => 401]);
        }
        if (!McpRuntime::eligible($userId)) {
            return new \WP_Error('taipb_mcp_ineligible', 'This account cannot use MCP.', ['status' => 403]);
        }
        $row = McpAccess::get($userId);
        if ($row === null || $row['status'] !== McpAccess::APPROVED) {
            return new \WP_Error('taipb_mcp_not_approved', 'An administrator has not approved MCP access for this account.', ['status' => 403]);
        }
        $bound = (string) $row['credential_uuid'];
        if ($bound === '' || !hash_equals($bound, self::credential())) {
            // Cookie sign-in, an application password made elsewhere, or one that was replaced: none of them is this person's MCP connection.
            return new \WP_Error('taipb_mcp_credential', 'This request did not come from your MCP connection.', ['status' => 403]);
        }
        return true;
    }

    /**
     * What a person may see about themselves: no secrets, and nothing about anyone else.
     *
     * @return array<string,mixed>
     */
    public static function status(int $userId): array
    {
        $row = McpAccess::get($userId);
        $status = $row['status'] ?? 'none';
        $connection = null;
        if ($row !== null && $row['credential_uuid'] !== '') {
            $item = \WP_Application_Passwords::get_user_application_password($userId, (string) $row['credential_uuid']);
            $connection = $item ? ['name' => (string) $item['name'], 'created' => (int) $item['created'], 'last_used' => $item['last_used'] ? (int) $item['last_used'] : null] : ['name' => '', 'created' => 0, 'last_used' => null, 'missing' => true];
        }
        return [
            'enabled' => McpRuntime::enabled(),
            'eligible' => McpRuntime::eligible($userId),
            'status' => $status,
            'decided_at' => $row['decided_at'] ?? 0,
            'reason' => in_array($status, [McpAccess::DENIED, McpAccess::REVOKED], true) ? (string) ($row['reason'] ?? '') : '',
            'connection' => $connection,
            'ask_again_after' => in_array($status, [McpAccess::DENIED, McpAccess::REVOKED], true) && (int) ($row['decided_by'] ?? 0) !== $userId ? (int) $row['decided_at'] + McpAccess::COOLDOWN : 0,
        ];
    }
}
