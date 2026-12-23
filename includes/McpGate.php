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
    /** The app id of that application password: every connection this plugin makes carries McpAccess::APP_ID. */
    private static string $credentialApp = '';
    /** The only REST routes a connection made by this plugin may reach. */
    public const SCOPE_PREFIX = '/taipb/v1/mcp/';

    public static function register(): void
    {
        // Cleared at the start of every authentication pass, so nothing can carry over from an earlier request in a long-lived process.
        add_filter('determine_current_user', static function ($user) {
            self::forgetCredential();
            return $user;
        }, 1);
        add_action('application_password_did_authenticate', [self::class, 'capture'], 10, 2);
        // The credential is an ordinary WordPress application password, which core does not scope. These two checks make the ones THIS plugin issues work for
        // the MCP routes only. A person's own application passwords (any other app id) are untouched.
        add_action('wp_authenticate_application_password_errors', [self::class, 'refuseOutsideRest'], 10, 3);
        add_filter('rest_request_before_callbacks', [self::class, 'limitToMcpRoutes'], 10, 3);
        // Answered before routing too (OPTIONS and cache short-circuits run before the callbacks hook); the callbacks hook still covers batch and embedded sub-requests.
        add_filter('rest_pre_dispatch', [self::class, 'limitToMcpRoutes'], PHP_INT_MIN, 3);
    }

    /** Core accepts application passwords on REST and XML-RPC. This credential is refused on XML-RPC and on any other web context. */
    public static function refuseOutsideRest($error, $user = null, $item = []): void
    {
        if ($error instanceof \WP_Error && self::shouldRefuse(
            is_array($item) ? (string) ($item['app_id'] ?? '') : '',
            defined('REST_REQUEST') && REST_REQUEST,
            defined('XMLRPC_REQUEST') && XMLRPC_REQUEST,
            PHP_SAPI === 'cli',
            doing_filter('determine_current_user')
        )) {
            $error->add('taipb_mcp_scope', 'This connection only works with the AI Page Builder MCP routes.');
        }
    }

    /**
     * Whether a login with this application password must be refused. Ours is accepted only as a REST request's own Basic-auth pass (WordPress
     * resolves the user while determining the current user): not on XML-RPC, not on other web requests, and not when a REST route calls
     * wp_authenticate() or wp_signon() itself (a login or token endpoint would otherwise turn it into something unrestricted). The command line has
     * no web request and is left alone, except for an XML-RPC call.
     */
    public static function shouldRefuse(string $appId, bool $rest, bool $xmlrpc, bool $cli, bool $inRequestAuthPass): bool
    {
        if (!hash_equals(McpAccess::APP_ID, $appId)) {
            return false;
        }
        if ($cli && !$xmlrpc) {
            return false;
        }
        return !($rest && $inRequestAuthPass);
    }

    /**
     * @param mixed $response
     * @return mixed
     */
    public static function limitToMcpRoutes($response, $handler = null, $request = null)
    {
        if (self::scoped() && $request instanceof \WP_REST_Request && !str_starts_with($request->get_route(), self::SCOPE_PREFIX)) {
            return new \WP_Error('taipb_mcp_scope', 'This connection only works with the AI Page Builder MCP routes.', ['status' => 403]);
        }
        return $response;
    }

    /** True when this request authenticated with a connection this plugin issued (for the current user). */
    public static function scoped(): bool
    {
        return self::$credentialUser > 0 && self::$credentialUser === get_current_user_id() && hash_equals(McpAccess::APP_ID, self::$credentialApp);
    }

    /** @param array<string,mixed> $item */
    public static function capture($user, $item = []): void
    {
        self::$credential = is_array($item) ? (string) ($item['uuid'] ?? '') : '';
        self::$credentialUser = $user instanceof \WP_User ? (int) $user->ID : 0;
        self::$credentialApp = (string) ($item['app_id'] ?? '');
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
        self::$credentialApp = '';
    }

    /** The person an approved review is being applied for, set only by McpReview while it runs the write (no connection is present then). */
    private static ?int $reviewing = null;

    /**
     * Runs a write that a reviewer approved, as the person who asked. Their approval, eligibility and the existence of a connection are still
     * required; only the request's own credential is not (the approval came from a signed-in screen, not from the client).
     *
     * @template T
     * @param callable():T $run
     * @return T
     */
    public static function whileReviewing(int $userId, callable $run): mixed
    {
        $before = self::$reviewing;
        self::$reviewing = $userId;
        try {
            return $run();
        } finally {
            self::$reviewing = $before;
        }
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
        if (self::$reviewing === $userId && $bound !== '') {
            // The connection must still exist: a deleted application password ends it even though the access row still names it.
            $item = \WP_Application_Passwords::get_user_application_password($userId, $bound);
            if (!is_array($item) || (string) ($item['app_id'] ?? '') !== McpAccess::APP_ID) {
                return new \WP_Error('taipb_mcp_credential', 'This person\'s MCP connection no longer exists.', ['status' => 403]);
            }
            return true;
        }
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
