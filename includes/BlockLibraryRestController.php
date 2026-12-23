<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/** Read-only REST surface for browsing blocks (taipb/v1/blocks/library). Same gate as the pattern routes; `private, no-store`. */
final class BlockLibraryRestController
{
    private const NAMESPACE = 'taipb/v1';

    public function register_routes(): void
    {
        $position = [
            'parent' => ['type' => 'string', 'default' => '', 'maxLength' => 100],
            'ancestors' => ['type' => 'array', 'default' => [], 'maxItems' => 20, 'items' => ['type' => 'string', 'maxLength' => 100]],
            'post_id' => ['type' => 'integer', 'default' => 0, 'minimum' => 0],
        ];
        register_rest_route(self::NAMESPACE, '/blocks/library', [
            'methods' => 'GET', 'callback' => [$this, 'handle_list'], 'permission_callback' => [$this, 'can_browse'],
            'args' => $position + [
                'search' => ['type' => 'string', 'default' => '', 'maxLength' => 100],
                'category' => ['type' => 'string', 'default' => '', 'maxLength' => 100],
                'page' => ['type' => 'integer', 'default' => 1, 'minimum' => 1, 'maximum' => 1000],
                'per_page' => ['type' => 'integer', 'default' => BlockLibrary::DEFAULT_PER_PAGE, 'minimum' => 1, 'maximum' => BlockLibrary::MAX_PER_PAGE],
            ],
        ]);
        register_rest_route(self::NAMESPACE, '/blocks/library/item', [
            'methods' => 'GET', 'callback' => [$this, 'handle_item'], 'permission_callback' => [$this, 'can_browse'],
            'args' => $position + ['name' => ['type' => 'string', 'required' => true, 'maxLength' => 100]],
        ]);
    }

    public function can_browse(): bool
    {
        return is_user_logged_in() && current_user_can('edit_pages') && MarkupGenerator::user_can_generate();
    }

    public function handle_list(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if (!ConversationRuntime::enabled()) {
            return new \WP_Error('taipb_conversations_off', 'Conversations are not enabled.', ['status' => 404]);
        }
        return $this->respond(BlockLibrary::search([
            'search' => (string) $request->get_param('search'), 'category' => (string) $request->get_param('category'),
            'parent' => (string) $request->get_param('parent'), 'ancestors' => (array) $request->get_param('ancestors'),
            'post_id' => (int) $request->get_param('post_id'), 'page' => (int) $request->get_param('page'), 'per_page' => (int) $request->get_param('per_page'),
        ]));
    }

    public function handle_item(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if (!ConversationRuntime::enabled()) {
            return new \WP_Error('taipb_conversations_off', 'Conversations are not enabled.', ['status' => 404]);
        }
        $item = BlockLibrary::get((string) $request->get_param('name'), [
            'parent' => (string) $request->get_param('parent'), 'ancestors' => (array) $request->get_param('ancestors'), 'post_id' => (int) $request->get_param('post_id'),
        ]);
        return $item === null ? new \WP_Error('taipb_block_missing', 'Block not found.', ['status' => 404]) : $this->respond($item);
    }

    /** @param array<string,mixed> $data */
    private function respond(array $data): \WP_REST_Response
    {
        $response = new \WP_REST_Response($data, 200);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }
}
