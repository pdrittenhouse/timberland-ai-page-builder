<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * REST surface for conversations (taipb/v1/conversations). Every route is owner-scoped by ConversationStore (the
 * caller is always the logged-in user, never a request field), gated by the conversations switch, and answers
 * `Cache-Control: private, no-store`. The model never saves anything: a draft is created only by `apply`, which needs
 * the digest of the proposal the person reviewed and an idempotency key.
 *
 * Payload stored per conversation: {title, target, messages[], proposal|null, applied|null, usage[]}.
 */
final class ConversationRestController
{
    private const NAMESPACE = 'taipb/v1';
    private const MAX_USAGE_ENTRIES = 100;
    private const MAX_MESSAGE_CHARS = 20000;

    /** @var callable(?string): ConversationClient */
    private $client_factory;

    public function __construct(?callable $client_factory = null)
    {
        $this->client_factory = $client_factory ?? static function (?string $model): ConversationClient {
            $client = LLMClientFactory::create($model);
            if (!$client instanceof ConversationClient) {
                throw new \RuntimeException('The configured model does not support conversations.');
            }
            return $client;
        };
    }

    public function register_routes(): void
    {
        $uuid = '(?P<uuid>[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})';
        register_rest_route(self::NAMESPACE, '/conversations', [
            ['methods' => 'GET', 'callback' => [$this, 'handle_list'], 'permission_callback' => [$this, 'can_converse']],
            ['methods' => 'POST', 'callback' => [$this, 'handle_create'], 'permission_callback' => [$this, 'can_converse'],
                'args' => [
                    'title' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                    'target' => ['type' => 'integer', 'default' => 0, 'minimum' => 0],
                ]],
        ]);
        register_rest_route(self::NAMESPACE, '/conversations/' . $uuid, [
            ['methods' => 'GET', 'callback' => [$this, 'handle_load'], 'permission_callback' => [$this, 'can_converse']],
            // Deleting stays available while the switch is off so people can remove their own data.
            ['methods' => 'DELETE', 'callback' => [$this, 'handle_delete'], 'permission_callback' => [$this, 'can_delete']],
        ]);
        register_rest_route(self::NAMESPACE, '/conversations/' . $uuid . '/turn', [
            'methods' => 'POST', 'callback' => [$this, 'handle_turn'], 'permission_callback' => [$this, 'can_converse'],
            'args' => [
                'message' => ['required' => true, 'type' => 'string'],
                'revision' => ['required' => true, 'type' => 'integer', 'minimum' => 1],
                'model' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);
        register_rest_route(self::NAMESPACE, '/conversations/' . $uuid . '/apply', [
            'methods' => 'POST', 'callback' => [$this, 'handle_apply'], 'permission_callback' => [$this, 'can_converse'],
            'args' => [
                'request_id' => ['required' => true, 'type' => 'string'],
                'digest' => ['required' => true, 'type' => 'string'],
                'revision' => ['required' => true, 'type' => 'integer', 'minimum' => 1],
            ],
        ]);
    }

    public function can_converse(): bool
    {
        return is_user_logged_in() && current_user_can('edit_pages') && MarkupGenerator::user_can_generate();
    }

    public function can_delete(): bool
    {
        return is_user_logged_in();
    }

    public function handle_list(): \WP_REST_Response|\WP_Error
    {
        return $this->off() ?? $this->respond(['conversations' => ConversationStore::summaries()]);
    }

    public function handle_create(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if ($off = $this->off()) {
            return $off;
        }
        $target = (int) $request->get_param('target');
        try {
            DraftProposal::context($target); // refuses a target that conversations may not edit, before anything is stored
        } catch (\RuntimeException $e) {
            return new \WP_Error('taipb_conversation_target', $e->getMessage(), ['status' => 409]);
        }
        $uuid = strtolower(wp_generate_uuid4());
        $payload = ['title' => (string) $request->get_param('title'), 'target' => $target, 'messages' => [],
            'proposal' => null, 'applied' => null, 'usage' => []];
        if (ConversationStore::save($uuid, 0, $payload) !== 1) {
            return new \WP_Error('taipb_conversation_store', 'The conversation could not be saved.', ['status' => 500]);
        }
        return $this->respond($this->view($uuid, 1, $payload), 201);
    }

    public function handle_load(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if ($off = $this->off()) {
            return $off;
        }
        $uuid = strtolower((string) $request->get_param('uuid'));
        $row = ConversationStore::load($uuid);
        return $row === null ? $this->missing() : $this->respond($this->view($uuid, $row['revision'], $row['payload']));
    }

    public function handle_delete(\WP_REST_Request $request): \WP_REST_Response
    {
        ConversationStore::delete((string) $request->get_param('uuid'));
        return $this->respond(['deleted' => true]);
    }

    public function handle_turn(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if ($off = $this->off()) {
            return $off;
        }
        $uuid = strtolower((string) $request->get_param('uuid'));
        $row = ConversationStore::load($uuid);
        if ($row === null) {
            return $this->missing();
        }
        if ($row['revision'] !== (int) $request->get_param('revision')) {
            return $this->stale();
        }
        $payload = $row['payload'];
        if (is_array($payload['applied'] ?? null)) {
            return new \WP_Error('taipb_conversation_applied', 'This conversation already created a draft. Start a new one.', ['status' => 409]);
        }
        $message = trim(sanitize_textarea_field((string) $request->get_param('message')));
        if ($message === '' || mb_strlen($message) > self::MAX_MESSAGE_CHARS) {
            return new \WP_Error('taipb_conversation_message', 'Enter a message of up to ' . self::MAX_MESSAGE_CHARS . ' characters.', ['status' => 400]);
        }
        $messages = is_array($payload['messages'] ?? null) ? array_values($payload['messages']) : [];
        $messages[] = ['role' => 'user', 'content' => $message];
        $target = (int) ($payload['target'] ?? 0);
        $title = (string) ($payload['title'] ?? '');
        if ($title === '') {
            $title = mb_substr($message, 0, 80);
        }

        try {
            $model = (string) $request->get_param('model');
            $client = ($this->client_factory)($model !== '' ? $model : null);
            $turn = ConversationTurn::propose($client, $target, $title, $messages);
        } catch (\InvalidArgumentException | \LengthException $e) {
            return new \WP_Error('taipb_conversation_input', $e->getMessage(), ['status' => 400]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        $proposal = $turn['proposal'];
        $messages[] = ['role' => 'assistant', 'content' => $proposal->markup];
        $payload['title'] = $title;
        $payload['messages'] = $messages;
        $payload['proposal'] = [
            'target' => $proposal->target, 'title' => $proposal->title, 'markup' => $proposal->markup,
            'references' => $proposal->references, 'context' => $proposal->inspection['context'],
        ];
        $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];
        $usage[] = ['at' => time(), 'model' => $turn['model'], 'calls' => $turn['calls']];
        $payload['usage'] = array_slice($usage, -self::MAX_USAGE_ENTRIES);
        $revision = ConversationStore::save($uuid, $row['revision'], $payload);
        if ($revision === 0) {
            return new \WP_Error('taipb_conversation_stale', 'The conversation changed while the reply was prepared. Reload it. The reply was not kept.', ['status' => 409]);
        }
        return $this->respond($this->view($uuid, $revision, $payload));
    }

    public function handle_apply(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if ($off = $this->off()) {
            return $off;
        }
        $uuid = strtolower((string) $request->get_param('uuid'));
        $row = ConversationStore::load($uuid);
        if ($row === null) {
            return $this->missing();
        }
        if ($row['revision'] !== (int) $request->get_param('revision')) {
            return $this->stale();
        }
        $payload = $row['payload'];
        $stored = $payload['proposal'] ?? null;
        if (!is_array($stored)) {
            return new \WP_Error('taipb_conversation_no_proposal', 'There is no proposal to apply.', ['status' => 409]);
        }
        $requestId = strtolower((string) $request->get_param('request_id'));
        if (!wp_is_uuid($requestId, 4)) {
            return new \WP_Error('taipb_conversation_request', 'request_id must be a version 4 UUID.', ['status' => 400]);
        }

        try {
            $proposal = DraftProposal::inspect((array) $stored['context'], (string) $stored['title'], (string) $stored['markup'], (array) $stored['references']);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            return new \WP_Error('taipb_conversation_changed', $e->getMessage(), ['status' => 409]);
        }
        // The person confirms by sending the digest of what they reviewed. The server then issues the review token itself.
        if (!hash_equals($proposal->digest(), (string) $request->get_param('digest'))) {
            return new \WP_Error('taipb_conversation_digest', 'The proposal changed since it was reviewed. Review it again.', ['status' => 409]);
        }
        if (!$proposal->inspection['validation']['valid']) {
            return new \WP_Error('taipb_conversation_invalid', 'The proposal did not pass validation and cannot be applied.', ['status' => 422]);
        }
        try {
            $result = DraftService::apply($proposal, $proposal->reviewToken($requestId), $requestId);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        $payload['applied'] = ['post_id' => $result['post_id'], 'receipt' => $result['receipt'], 'at' => time()];
        $payload['proposal'] = null;
        $revision = ConversationStore::save($uuid, $row['revision'], $payload);
        // The draft exists even when this bookkeeping write loses a race, so report success either way.
        $body = $this->view($uuid, $revision ?: $row['revision'], $payload);
        $body['replayed'] = $result['replayed'];
        $body['edit_url'] = get_edit_post_link($result['post_id'], 'raw');
        return $this->respond($body);
    }

    /** What the browser gets: the stored fields, the server-computed digest of the proposal, and its validation. Never raw usage rows. */
    private function view(string $uuid, int $revision, array $payload): array
    {
        $proposal = null;
        if (is_array($payload['proposal'] ?? null)) {
            try {
                $built = DraftProposal::inspect((array) $payload['proposal']['context'], (string) $payload['proposal']['title'],
                    (string) $payload['proposal']['markup'], (array) $payload['proposal']['references']);
                $proposal = ['title' => $built->title, 'markup' => $built->markup, 'target' => $built->target, 'digest' => $built->digest(),
                    'validation' => $built->inspection['validation'], 'blocks' => $built->inspection['blocks'], 'stale' => false];
            } catch (\Throwable) {
                // The page or site changed since the proposal; show it as unusable rather than hiding the history.
                $proposal = ['title' => (string) $payload['proposal']['title'], 'markup' => (string) $payload['proposal']['markup'],
                    'target' => (int) $payload['proposal']['target'], 'digest' => '', 'validation' => ['valid' => false, 'errors' => []],
                    'blocks' => [], 'stale' => true];
            }
        }
        return [
            'uuid' => $uuid,
            'revision' => $revision,
            'title' => (string) ($payload['title'] ?? ''),
            'target' => (int) ($payload['target'] ?? 0),
            'messages' => array_values((array) ($payload['messages'] ?? [])),
            'proposal' => $proposal,
            'applied' => is_array($payload['applied'] ?? null) ? $payload['applied'] : null,
        ];
    }

    private function off(): ?\WP_Error
    {
        if (ConversationRuntime::enabled() && ConversationStore::ready()) {
            return null;
        }
        return new \WP_Error('taipb_conversations_off', 'Conversations are not enabled.', ['status' => 404]);
    }

    private function missing(): \WP_Error
    {
        return new \WP_Error('taipb_conversation_missing', 'Conversation not found.', ['status' => 404]);
    }

    private function stale(): \WP_Error
    {
        return new \WP_Error('taipb_conversation_stale', 'The conversation changed. Reload it and try again.', ['status' => 409]);
    }

    /** Status from the failure's kind. Provider text never reaches the browser unredacted. */
    private function failure(\Throwable $e): \WP_Error
    {
        $text = Redact::credentials($e->getMessage());
        if ($e instanceof \RuntimeException && str_contains($text, 'rate limit')) {
            return new \WP_Error('taipb_rate_limit', $text, ['status' => 429]);
        }
        if ($e instanceof \RuntimeException && (stripos($text, 'unavailable') !== false || str_contains($text, 'Draft or site context')
            || str_contains($text, 'Only ordinary') || str_contains($text, 'Close the active editor') || str_contains($text, 'pending')
            || str_contains($text, 'Cannot create pages') || str_contains($text, 'Incomplete response'))) {
            return new \WP_Error('taipb_conversation_refused', $text, ['status' => 409]);
        }
        if ($e instanceof \RuntimeException && str_contains($text, 'API key')) {
            return new \WP_Error('taipb_no_key', $text, ['status' => 401]);
        }
        return new \WP_Error('taipb_conversation_failed', 'The request could not be completed.', ['status' => 502]);
    }

    private function respond(array $data, int $status = 200): \WP_REST_Response
    {
        $response = new \WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }
}
