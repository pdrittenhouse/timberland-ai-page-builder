<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Read-only REST surface for pattern discovery (taipb/v1/patterns). Same gate as conversations: signed in, may edit pages, may
 * generate, and conversations are switched on. Nothing here writes. Responses are `private, no-store`.
 */
final class PatternRestController
{
    private const NAMESPACE = 'taipb/v1';

    public function register_routes(): void
    {
        register_rest_route(self::NAMESPACE, '/patterns', [
            'methods' => 'GET', 'callback' => [$this, 'handle_list'], 'permission_callback' => [$this, 'can_browse'],
            'args' => [
                'source' => ['type' => 'string', 'default' => 'all', 'enum' => ['all', 'synced', 'unsynced', 'registered']],
                'search' => ['type' => 'string', 'default' => '', 'maxLength' => 100],
                'category' => ['type' => 'string', 'default' => '', 'maxLength' => 100],
                'page' => ['type' => 'integer', 'default' => 1, 'minimum' => 1, 'maximum' => 1000],
                'per_page' => ['type' => 'integer', 'default' => PatternLibrary::DEFAULT_PER_PAGE, 'minimum' => 1, 'maximum' => PatternLibrary::MAX_PER_PAGE],
            ],
        ]);
        // Registered names contain slashes (core/query/card), so the id travels as a query argument.
        register_rest_route(self::NAMESPACE, '/patterns/item', [
            'methods' => 'GET', 'callback' => [$this, 'handle_item'], 'permission_callback' => [$this, 'can_browse'],
            'args' => [
                'source' => ['type' => 'string', 'required' => true, 'enum' => PatternLibrary::SOURCES],
                'id' => ['type' => 'string', 'required' => true, 'maxLength' => 200],
            ],
        ]);
    }

    public function can_browse(): bool
    {
        return is_user_logged_in() && current_user_can('edit_pages') && MarkupGenerator::user_can_generate();
    }

    public function handle_list(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $off = $this->off();
        if ($off !== null) {
            return $off;
        }
        return $this->respond(PatternLibrary::search([
            'source' => (string) $request->get_param('source'), 'search' => (string) $request->get_param('search'),
            'category' => (string) $request->get_param('category'), 'page' => (int) $request->get_param('page'), 'per_page' => (int) $request->get_param('per_page'),
        ]));
    }

    public function handle_item(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $off = $this->off();
        if ($off !== null) {
            return $off;
        }
        $item = PatternLibrary::get((string) $request->get_param('source'), (string) $request->get_param('id'));
        return $item === null ? new \WP_Error('taipb_pattern_missing', 'Pattern not found.', ['status' => 404]) : $this->respond($item);
    }

    private function off(): ?\WP_Error
    {
        return ConversationRuntime::enabled() ? null : new \WP_Error('taipb_conversations_off', 'Conversations are not enabled.', ['status' => 404]);
    }

    /** @param array<string,mixed> $data */
    private function respond(array $data): \WP_REST_Response
    {
        $response = new \WP_REST_Response($data, 200);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }
}
