<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * The MCP route family (taipb/v1/mcp/*). Its own boundary: every route except a person's own status goes through McpGate, and none of it
 * changes the dashboard or editor APIs. Responses are private and never cached.
 */
final class McpRestController
{
    private const NAMESPACE = 'taipb/v1';

    public function register_routes(): void
    {
        register_rest_route(self::NAMESPACE, '/mcp/status', [
            'methods' => 'GET', 'callback' => [$this, 'handle_status'], 'permission_callback' => [$this, 'can_see_own_status'],
        ]);
        register_rest_route(self::NAMESPACE, '/mcp/ping', [
            'methods' => 'GET', 'callback' => [$this, 'handle_ping'], 'permission_callback' => static fn() => McpGate::authorize(),
        ]);
    }

    /** A signed-in person who could ask for access sees their own state, even while MCP is off (it says so). */
    public function can_see_own_status(): bool
    {
        return is_user_logged_in() && McpRuntime::eligible(get_current_user_id());
    }

    public function handle_status(): \WP_REST_Response
    {
        return $this->respond(McpGate::status(get_current_user_id()));
    }

    /** Proves the connection end to end (switch, approval and credential) and says who it acts as. The bridge calls this first. */
    public function handle_ping(): \WP_REST_Response
    {
        $user = wp_get_current_user();
        return $this->respond(['ok' => true, 'user' => ['id' => (int) $user->ID, 'name' => (string) $user->display_name], 'site' => (string) get_bloginfo('name')]);
    }

    private function respond(array $data): \WP_REST_Response
    {
        $response = new \WP_REST_Response($data);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }
}
