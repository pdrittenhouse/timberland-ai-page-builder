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
    private const MAX_EDITOR_CONTENT = 60000; // characters of block markup the browser may send as context
    private const MAX_TITLE_CHARS = 100; // 100 "&" become 500 characters once WordPress filters the title; the limit is 512
    private const HISTORY_REPLY_CHARS = 19000; // ConversationValidator refuses a history message over 20000
    private const PAGE_SIZE = 30;
    private const REFERENCES_BYTE_BUDGET = 70000; // bytes of a conversation that references, brief, usage and disclosures may take; the rest is for messages and the proposal

    /** @var callable(?string): ConversationClient */
    private $client_factory;

    /** @var (callable(): LLMClientInterface)|null reads an image; null uses the configured provider */
    private $vision_factory;

    private ?\Timberland\Framework\FigmaClient $figma_client;

    public function __construct(?callable $client_factory = null, ?callable $vision_factory = null, ?\Timberland\Framework\FigmaClient $figma_client = null)
    {
        $this->vision_factory = $vision_factory;
        $this->figma_client = $figma_client;
        $this->client_factory = $client_factory ?? static function (?string $model): ConversationClient {
            // A stored or requested model that is no longer offered (retired, or from another provider's list) falls back to the first one offered.
            $offered = array_column(Plugin::get_available_models(), 'value');
            $wanted = $model ?? (string) (Plugin::get_settings()['model'] ?? '');
            if ($offered !== [] && !in_array($wanted, $offered, true)) {
                $wanted = $offered[0];
            }
            $client = LLMClientFactory::create($wanted !== '' ? $wanted : null);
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
            ['methods' => 'GET', 'callback' => [$this, 'handle_list'], 'permission_callback' => [$this, 'can_converse'],
                'args' => ['page' => ['type' => 'integer', 'default' => 1, 'minimum' => 1, 'maximum' => 1000], 'post_id' => ['type' => 'integer', 'default' => 0, 'minimum' => 0]]],
            ['methods' => 'POST', 'callback' => [$this, 'handle_create'], 'permission_callback' => [$this, 'can_converse'],
                'args' => [
                    'title' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                    'target' => ['type' => 'integer', 'default' => 0, 'minimum' => 0],
                    'post_id' => ['type' => 'integer', 'default' => 0, 'minimum' => 0],
                ]],
        ]);
        // Usage totals: everyone sees their own; administrators (manage_options) also see the whole site by user.
        register_rest_route(self::NAMESPACE, '/conversations/usage', [
            'methods' => 'GET', 'callback' => [$this, 'handle_usage'], 'permission_callback' => [$this, 'can_converse'],
            'args' => ['days' => ['type' => 'integer', 'default' => 30, 'minimum' => 1, 'maximum' => UsageReport::MAX_DAYS]],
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
                // Editor conversations only: what the person is working on, as block markup, and how much of the page it is.
                'scope' => ['type' => 'string', 'enum' => ['page', 'selection']],
                'content' => ['type' => 'string'],
            ],
        ]);
        // Design references (a Figma frame or an image) kept with the conversation. Adding one may read Figma or the provider once.
        register_rest_route(self::NAMESPACE, '/conversations/' . $uuid . '/references', [
            'methods' => 'POST', 'callback' => [$this, 'handle_references'], 'permission_callback' => [$this, 'can_converse'],
            'args' => [
                'revision' => ['required' => true, 'type' => 'integer', 'minimum' => 1],
                'action' => ['required' => true, 'type' => 'string', 'enum' => ['add', 'replace', 'remove', 'refresh']],
                'id' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                'kind' => ['type' => 'string', 'enum' => ['figma', 'image']],
                'scope' => ['type' => 'string', 'enum' => ['page', 'section', 'asset']],
                'label' => ['type' => 'string'],
                'url' => ['type' => 'string', 'sanitize_callback' => static fn($v): string => trim((string) $v)],
                'page' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                'section' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
                'refresh' => ['type' => 'boolean', 'default' => false],
                'attachment_id' => ['type' => 'integer', 'minimum' => 1],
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

    public function handle_usage(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $off = $this->off();
        if ($off instanceof \WP_Error) {
            return $off;
        }
        return $this->respond(UsageReport::report((int) $request->get_param('days'), current_user_can('manage_options')), 200);
    }

    public function can_delete(): bool
    {
        return is_user_logged_in();
    }

    public function handle_list(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $page = max(1, (int) $request->get_param('page'));
        $rows = $this->off() ?? ConversationStore::summaries(self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE, (int) $request->get_param('post_id'));
        if ($rows instanceof \WP_Error) {
            return $rows;
        }
        $more = count($rows) > self::PAGE_SIZE;
        return $this->respond(['conversations' => array_slice($rows, 0, self::PAGE_SIZE), 'page' => $page, 'has_more' => $more]);
    }

    public function handle_create(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if ($off = $this->off()) {
            return $off;
        }
        $target = (int) $request->get_param('target');
        $postId = (int) $request->get_param('post_id');
        $title = $this->title((string) $request->get_param('title'));
        if ($postId > 0) {
            // An editor conversation belongs to the page open in the block editor; its content comes from the browser on each turn.
            $page = get_post($postId);
            if ($target !== 0 || !$page || $page->post_type !== 'page' || !current_user_can('edit_post', $postId)) {
                return new \WP_Error('taipb_conversation_target', 'Conversations can only be linked to a page you can edit.', ['status' => 409]);
            }
        } else {
            try {
                DraftProposal::context($target); // refuses a target that conversations may not edit, before anything is stored
            } catch (\RuntimeException $e) {
                return new \WP_Error('taipb_conversation_target', $e->getMessage(), ['status' => 409]);
            }
        }
        $uuid = strtolower(wp_generate_uuid4());
        $payload = ['title' => $title, 'target' => $target, 'post_id' => $postId, 'messages' => [],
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

    private const CLAIM_GRACE = 600; // seconds a claim blocks deletion; an older one is treated as abandoned

    public function handle_delete(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $row = ConversationStore::load(strtolower((string) $request->get_param('uuid')));
        $claim = is_array($row['payload']['applying'] ?? null) ? $row['payload']['applying'] : null;
        if ($claim !== null && (int) ($claim['at'] ?? 0) > time() - self::CLAIM_GRACE) {
            return new \WP_Error('taipb_conversation_applying', 'A draft is being created from this conversation. Delete it once that finishes.', ['status' => 409]);
        }
        if ($row !== null && !ConversationStore::deleteAtRevision(strtolower((string) $request->get_param('uuid')), $row['revision'])) {
            return $this->stale(); // it changed (for example an apply claimed it) between the check and the delete
        }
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
        if (is_array($payload['applying'] ?? null)) {
            return new \WP_Error('taipb_conversation_applying', 'A draft is being created from this conversation. Wait for it to finish.', ['status' => 409]);
        }
        $message = trim(str_replace("\0", '', (string) wp_check_invalid_utf8((string) $request->get_param('message'), true)));
        if ($message === '' || mb_strlen($message) > self::MAX_MESSAGE_CHARS) {
            return new \WP_Error('taipb_conversation_message', 'Enter a message of up to ' . self::MAX_MESSAGE_CHARS . ' characters.', ['status' => 400]);
        }
        $messages = is_array($payload['messages'] ?? null) ? array_values($payload['messages']) : [];
        $messages[] = ['role' => 'user', 'content' => $message];
        // Oldest pairs make room first, so a long conversation keeps working instead of ending at the validator's limits.
        while (count($messages) > 1 && (count($messages) > 39 || array_sum(array_map(static fn($m) => mb_strlen((string) $m['content']), $messages)) > 90000
            || strlen((string) wp_json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > 90000)) {
            $messages = array_slice($messages, 2);
        }
        $designRefs = array_values(array_filter((array) ($payload['design_refs'] ?? []), 'is_array'));
        // The brief is the person's FIRST message, kept unchanged even after old turns are trimmed. A conversation that already had history before briefs
        // were kept cannot tell us what its first message was (trimming drops from the front), so it has none rather than a wrong one.
        $brief = (string) ($payload['brief'] ?? '');
        if (!array_key_exists('brief', $payload)) {
            $brief = (array) ($payload['messages'] ?? []) === [] && strlen($message) <= ConversationReferences::MAX_BRIEF_BYTES ? $message : '';
        }
        // The references and the brief must leave room for a reply BEFORE the paid call, not after it.
        $probe = $payload;
        $probe['brief'] = $brief;
        $probe['messages'] = [];
        $probe['proposal'] = null;
        $probe['usage'] = [];
        if (strlen((string) wp_json_encode($probe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32)) > self::REFERENCES_BYTE_BUDGET) {
            return new \WP_Error('taipb_conversation_too_large', 'The references and brief attached to this conversation take too much room to leave space for a reply. Remove a reference first.', ['status' => 413]);
        }
        $target = (int) ($payload['target'] ?? 0);
        $title = $this->title((string) ($payload['title'] ?? '')) ?: ($this->title($message) ?: 'Conversation');

        $postId = (int) ($payload['post_id'] ?? 0);
        $scope = (string) $request->get_param('scope');
        $content = str_replace("\0", '', (string) wp_check_invalid_utf8((string) $request->get_param('content'), true));
        // Everything the person or the page can get wrong is checked before the billed call.
        try {
            if ($postId > 0) {
                if (!in_array($scope, ['page', 'selection'], true) || mb_strlen($content) > self::MAX_EDITOR_CONTENT) {
                    return new \WP_Error('taipb_conversation_input', 'Send the page or the selected blocks (up to ' . self::MAX_EDITOR_CONTENT . ' characters of markup).', ['status' => 400]);
                }
                if ($scope === 'selection' && trim($content) === '') {
                    return new \WP_Error('taipb_conversation_input', 'Select the blocks you want changed first.', ['status' => 400]);
                }
                // A proposal keeps what it was not asked to change, so content that already fails validation could never be applied.
                // Say so before the paid call, with the validator's own reasons.
                if (trim($content) !== '') {
                    try {
                        $check = DraftProposal::analyze($content, $scope === 'selection');
                    } catch (\RuntimeException $e) {
                        return new \WP_Error('taipb_conversation_input', 'The content could not be read as blocks: ' . $e->getMessage(), ['status' => 400]);
                    }
                    if (!$check['validation']['valid']) {
                        $why = array_slice(array_map('strval', (array) ($check['validation']['errors'] ?? [])), 0, 3);
                        return new \WP_Error('taipb_conversation_input', 'This ' . ($scope === 'page' ? 'page' : 'selection') . ' contains content a proposal could not keep unchanged'
                            . ($why ? ' (' . implode(' ', $why) . ')' : '') . '. Select only the blocks you want changed.', ['status' => 400]);
                    }
                }
            } else {
                DraftProposal::context($target);
            }
            ConversationValidator::messages($messages, ConversationValidator::DEFAULT_LIMITS);
        } catch (\InvalidArgumentException | \LengthException) {
            return new \WP_Error('taipb_conversation_input', 'The conversation is too long to continue. Start a new one.', ['status' => 400]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        try {
            $model = (string) $request->get_param('model');
            $client = ($this->client_factory)($model !== '' ? $model : null);
            $turn = $postId > 0
                ? ConversationTurn::proposeForEditor($client, $postId, $scope, $content, $messages, null, $designRefs, $brief)
                : ConversationTurn::propose($client, $target, $title, $messages, [], null, $designRefs, $brief);
            if (isset($turn['question'])) {
                // A question is a message, not a proposal: whatever proposal the conversation already has stays exactly as it was.
                $markup = 'QUESTION: ' . $turn['question'];
                $kind = 'question';
                $stored = is_array($payload['proposal'] ?? null) ? $payload['proposal'] : null;
            } elseif ($postId > 0) {
                $markup = $turn['analysis']['markup'];
                $stored = ['mode' => 'editor', 'scope' => $scope, 'post_id' => $postId, 'markup' => $markup, 'base_hash' => hash('sha256', $content)];
            } else {
                $proposal = $turn['proposal'];
                $markup = $proposal->markup;
                $stored = ['target' => $proposal->target, 'title' => $proposal->title, 'markup' => $markup,
                    'references' => $proposal->references, 'context' => $proposal->inspection['context']];
            }
        } catch (BilledTurnException $e) {
            // The provider was paid and the text went out, but something after it failed: usage and the disclosure counts still move.
            $this->keepUsage($uuid, ['at' => time(), 'model' => $e->model, 'calls' => $e->calls]);
            return $this->failure($e->getPrevious() ?? $e);
        } catch (EmptyReplyException $e) {
            // Billed, but nothing to keep: the usage is recorded, the conversation is unchanged, and the person is told to send it again.
            $this->keepUsage($uuid, ['at' => time(), 'model' => $e->model, 'calls' => $e->calls]);
            error_log('[taipb conversations] empty reply: stop_reason=' . $e->stopReason . ' final_blocks=' . implode(',', $e->blocks)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostics only: no content, no credentials.
            return new \WP_Error('taipb_conversation_empty', 'The model returned no answer. Nothing was changed. Send your message again.', ['status' => 502]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }

        // A long reply stays out of the history (the validator refuses long messages); the proposal itself is kept separately.
        $reply = mb_strlen($markup) > self::HISTORY_REPLY_CHARS
            ? '[A proposal of ' . mb_strlen($markup) . ' characters was prepared. It is shown separately and is not kept in the history.]'
            : $markup;
        $messages[] = ['role' => 'assistant', 'content' => $reply] + (($kind ?? '') === 'question' ? ['kind' => 'question'] : []);
        $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];
        $entry = ['at' => time(), 'model' => $turn['model'], 'calls' => $turn['calls']];
        $usage[] = $entry;
        foreach ($designRefs as $i => $ref) {
            if (is_array($ref['sent'] ?? null) && ($ref['sent']['what'] ?? '') !== 'image-bytes') {
                $designRefs[$i]['sent']['messages'] = (int) ($ref['sent']['messages'] ?? 0) + 1;
            }
        }
        $payload['design_refs'] = $designRefs;
        $payload['brief'] = $brief;
        $payload['title'] = $title;
        $payload['usage'] = array_slice($usage, -self::MAX_USAGE_ENTRIES);
        $payload['proposal'] = $stored;
        // Older turns are dropped (oldest pair first) rather than losing a reply that was paid for.
        $payload['messages'] = $messages;
        while (!$this->fits($payload) && count($payload['messages']) > 2) {
            $payload['messages'] = array_slice($payload['messages'], 2);
        }
        if (!$this->fits($payload)) {
            $this->keepUsage($uuid, $entry);
            return new \WP_Error('taipb_conversation_too_large', 'The proposal is too large to keep. Ask for a smaller page.', ['status' => 413]);
        }
        $revision = ConversationStore::save($uuid, $row['revision'], $payload);
        if ($revision === 0) {
            $this->keepUsage($uuid, $entry);
            return new \WP_Error('taipb_conversation_stale', 'The conversation changed while the reply was prepared. Reload it. The reply was not kept.', ['status' => 409]);
        }
        return $this->respond($this->view($uuid, $revision, $payload));
    }

    public function handle_references(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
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
        if (is_array($payload['applied'] ?? null) || is_array($payload['applying'] ?? null)) {
            return new \WP_Error('taipb_conversation_applied', 'This conversation already created, or is creating, a draft. Start a new one.', ['status' => 409]);
        }
        $refs = array_values(array_filter((array) ($payload['design_refs'] ?? []), 'is_array'));
        $action = (string) $request->get_param('action');
        $id = (string) $request->get_param('id');
        $disclosure = null;
        $failure = null;
        if ($action === 'remove') {
            $refs = ConversationReferences::remove($refs, $id);
        } else {
            $old = null;
            foreach ($refs as $candidate) {
                if ($candidate['id'] === $id) {
                    $old = $candidate;
                }
            }
            if (in_array($action, ['replace', 'refresh'], true) && $old === null) {
                return new \WP_Error('taipb_reference_missing', 'That reference is not part of this conversation.', ['status' => 404]);
            }
            if ($action === 'refresh') {
                if ($old['kind'] !== 'figma') {
                    return new \WP_Error('taipb_reference_input', 'Only a Figma reference can be read again.', ['status' => 400]);
                }
                $spec = ConversationReferences::refreshSpec($old);
            } else {
                $spec = array_filter([
                    'kind' => $request->get_param('kind'), 'scope' => $request->get_param('scope'), 'label' => $request->get_param('label'),
                    'url' => $request->get_param('url'), 'page' => $request->get_param('page'), 'section' => $request->get_param('section'),
                    'refresh' => $request->get_param('refresh'), 'attachment_id' => $request->get_param('attachment_id'),
                ], static fn($v): bool => $v !== null);
            }
            $reading = ($spec['kind'] ?? '') === 'figma' || (($spec['kind'] ?? '') === 'image' && ($spec['scope'] ?? '') !== 'asset');
            // Room is checked BEFORE anything is read or billed: a reference that cannot be kept must not be paid for.
            if ($action === 'add' && $reading) {
                $room = ConversationReferences::MAX_SUMMARY_BYTES + 2500;
                $now = strlen((string) wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32));
                $probe = $payload;
                $probe['messages'] = [];
                $probe['proposal'] = null;
                $probe['usage'] = [];
                $bareNow = strlen((string) wp_json_encode($probe, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32));
                if ($now + $room > ConversationStore::MAX_BYTES) {
                    return new \WP_Error('taipb_conversation_too_large', 'This conversation (its messages and proposal) is too large to hold another reference. Start a new conversation.', ['status' => 413]);
                }
                if ($bareNow + $room > self::REFERENCES_BYTE_BUDGET) {
                    return new \WP_Error('taipb_conversation_too_large', 'The references and brief already take most of the room. Remove a reference first.', ['status' => 413]);
                }
            }
            // A read that goes to Figma or to the provider is charged to the rate limit when it is attempted, not only when it succeeds.
            $limiter = new RateLimiter();
            if ($reading) {
                if (!$limiter->check(get_current_user_id())['allowed']) {
                    return new \WP_Error('taipb_rate_limited', 'Conversation rate limit reached.', ['status' => 429]);
                }
                $limiter->record(get_current_user_id());
            }
            try {
                $client = ($spec['kind'] ?? '') === 'image' && $reading && $this->vision_factory !== null ? ($this->vision_factory)() : null;
                $result = ConversationReferences::add($refs, $spec, $action === 'add' ? '' : $id, $this->figma_client, $client);
            } catch (\Throwable $e) {
                return $this->failure($e);
            }
            if (!is_wp_error($result) && $action === 'refresh') {
                // Same reference, read again: it keeps its id, its place and the count of messages that carried it.
                $fresh = array_pop($result['references']);
                $fresh['id'] = $old['id'];
                $fresh['added_at'] = $old['added_at'];
                $fresh['sent']['messages'] = (int) ($old['sent']['messages'] ?? 0);
                $at = (int) array_search($old['id'], array_column($refs, 'id'), true);
                array_splice($result['references'], $at, 0, [$fresh]);
                $result['added'] = $fresh;
            }
            if (($spec['kind'] ?? '') === 'image' && $reading) {
                $path = (string) get_attached_file((int) ($spec['attachment_id'] ?? 0));
                if (!is_wp_error($result)) {
                    $disclosure = ['at' => time(), 'kind' => 'image-bytes', 'attachment_id' => (int) $spec['attachment_id'], 'bytes' => (int) $result['added']['sent']['bytes'], 'outcome' => 'read'];
                } elseif ($result->get_error_code() === 'taipb_image_failed') {
                    // The request went out and the reading failed: the bytes may have reached the provider, so that is recorded too.
                    $disclosure = ['at' => time(), 'kind' => 'image-bytes', 'attachment_id' => (int) $spec['attachment_id'], 'bytes' => $path !== '' && is_file($path) ? (int) filesize($path) : 0, 'outcome' => 'failed'];
                }
            }
            $failure = is_wp_error($result) ? $result : null;
            $refs = $failure ?? $result['references'];
        }
        if ($disclosure !== null) {
            $log = array_values(array_filter((array) ($payload['disclosures'] ?? []), 'is_array'));
            $log[] = $disclosure;
            $payload['disclosures'] = array_slice($log, -ConversationReferences::MAX_DISCLOSURES);
        }
        if ($refs instanceof \WP_Error) {
            if ($disclosure !== null) {
                $this->recordDisclosure($uuid, $disclosure); // the reading failed after the image was sent: that is still recorded, and the error still returned
            }
            return $refs;
        }
        $payload['design_refs'] = $refs;
        // The references and brief must leave room for the proposal and some history, or the first paid turn would fail after it was billed.
        $bare = $payload;
        $bare['messages'] = [];
        $bare['proposal'] = null;
        $bare['usage'] = []; // usage trims itself and is not the person's to manage
        if (!$this->fits($payload) || strlen((string) wp_json_encode($bare, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32)) > self::REFERENCES_BYTE_BUDGET) {
            if ($disclosure !== null) {
                $this->recordDisclosure($uuid, $disclosure); // the image was read and billed even though the reference cannot be kept
            }
            return new \WP_Error('taipb_conversation_too_large', 'These references are too large to keep with the conversation. Remove one first.', ['status' => 413]);
        }
        $revision = ConversationStore::save($uuid, $row['revision'], $payload);
        if ($revision === 0) {
            if ($disclosure !== null) {
                $this->recordDisclosure($uuid, $disclosure); // the conversation moved on during the read; the reading still happened
            }
            return $this->stale();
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
        $requestId = strtolower((string) $request->get_param('request_id'));
        if (!wp_is_uuid($requestId, 4)) {
            return new \WP_Error('taipb_conversation_request', 'request_id must be a version 4 UUID.', ['status' => 400]);
        }
        $payload = $row['payload'];
        if ((int) ($payload['post_id'] ?? 0) > 0) {
            return new \WP_Error('taipb_conversation_editor', 'This conversation belongs to a page. Apply its proposals in the block editor.', ['status' => 409]);
        }
        if (is_array($payload['applied'] ?? null)) {
            return new \WP_Error('taipb_conversation_applied', 'This conversation already created a draft.', ['status' => 409]);
        }
        $claim = is_array($payload['applying'] ?? null) ? $payload['applying'] : null;
        $retry = $claim !== null && hash_equals((string) ($claim['request_id'] ?? ''), $requestId);
        if ($claim !== null && !$retry) {
            return new \WP_Error('taipb_conversation_applying', 'Another request is creating a draft from this conversation. Retry that request.', ['status' => 409]);
        }
        // A retry of an uncertain apply carries the revision from before the claim.
        if (!$retry && $row['revision'] !== (int) $request->get_param('revision')) {
            return $this->stale();
        }
        // A retry first asks the draft table: if the earlier attempt did commit, nothing else (page hash, handoffs) can matter any more.
        if ($retry) {
            $done = DraftService::outcome($requestId);
            if ($done['exists'] && !hash_equals($done['digest'], (string) ($claim['digest'] ?? ''))) {
                // The key belongs to a different proposal: nothing of this conversation's was made.
                $this->release($uuid, $requestId);
                return new \WP_Error('taipb_request_reused', 'That request_id was already used for something else. Use a new one.', ['status' => 409]);
            }
            if ($done['post_id'] > 0) {
                return $this->finish($uuid, ['post_id' => $done['post_id'], 'receipt' => $done['receipt'], 'replayed' => true], $payload, $row['revision']);
            }
        }
        $stored = $payload['proposal'] ?? null;
        if (!is_array($stored)) {
            return new \WP_Error('taipb_conversation_no_proposal', 'There is no proposal to apply.', ['status' => 409]);
        }

        try {
            $proposal = DraftProposal::inspect((array) $stored['context'], (string) $stored['title'], (string) $stored['markup'], (array) $stored['references']);
        } catch (\RuntimeException | \InvalidArgumentException $e) {
            if ($retry) {
                // Nothing was committed (checked above). Release the claim unless an interrupted attempt may still be in flight.
                if (!DraftService::outcome($requestId)['exists']) {
                    $this->release($uuid, $requestId);
                }
            }
            return $this->refusal($e, 'The page or site changed since this proposal was made. Ask for a fresh proposal.');
        }
        // The person confirms by sending the digest of what they reviewed. The server then issues the review token itself.
        if (!hash_equals($proposal->digest(), (string) $request->get_param('digest'))) {
            return new \WP_Error('taipb_conversation_digest', 'The proposal changed since it was reviewed. Review it again.', ['status' => 409]);
        }
        if ($retry && !hash_equals((string) ($claim['digest'] ?? ''), $proposal->digest())) {
            // The proposal no longer matches what was claimed (its inspection changed), so it cannot be the same operation.
            if (!DraftService::outcome($requestId)['exists']) {
                $this->release($uuid, $requestId);
            }
            return new \WP_Error('taipb_conversation_digest', 'The proposal changed since the draft was requested. Review it again.', ['status' => 409]);
        }
        if (!$proposal->inspection['validation']['valid']) {
            if ($retry && !DraftService::outcome($requestId)['exists']) {
                $this->release($uuid, $requestId);
            }
            return new \WP_Error('taipb_conversation_invalid', 'The proposal did not pass validation and cannot be applied.', ['status' => 422]);
        }

        // Claim the conversation first: only the request that wins this compare-and-set may create a draft.
        $revision = $row['revision'];
        if (!$retry) {
            $claimed = $payload;
            $claimed['applying'] = ['request_id' => $requestId, 'digest' => $proposal->digest(), 'at' => time()];
            $revision = ConversationStore::save($uuid, $row['revision'], $claimed);
            if ($revision === 0) {
                return $this->stale();
            }
            $payload = $claimed;
        }

        try {
            $result = DraftService::apply($proposal, $proposal->reviewToken($requestId), $requestId);
        } catch (\Throwable $e) {
            $this->log('apply', $e);
            $text = $e->getMessage();
            $uncertain = str_starts_with($text, 'Draft rollback uncertain'); // the connection may still hold this request's own uncommitted row
            if (!$uncertain) {
                // The draft table says what really happened, whatever the error was, but only for this proposal's own row.
                $done = DraftService::outcome($requestId);
                if ($done['exists'] && !hash_equals($done['digest'], $proposal->digest())) {
                    $this->release($uuid, $requestId);
                    return new \WP_Error('taipb_request_reused', 'That request_id was already used for something else. Use a new one.', ['status' => 409]);
                }
                if ($done['post_id'] > 0) {
                    return $this->finish($uuid, ['post_id' => $done['post_id'], 'receipt' => $done['receipt'], 'replayed' => true], $payload, $revision);
                }
                $uncertain = $done['exists'];
            }
            foreach (['Draft commit uncertain', 'Draft rollback uncertain', 'Incomplete earlier request', 'Lost transaction', 'Could not verify retry'] as $prefix) {
                $uncertain = $uncertain || str_starts_with($text, $prefix);
            }
            if ($uncertain) {
                // The claim stays, so only a retry with this request_id can continue.
                return new \WP_Error('taipb_apply_uncertain', 'The result is uncertain. Retry with the same request_id.', ['status' => 409, 'request_id' => $requestId]);
            }
            $this->release($uuid, $requestId);
            return str_starts_with($e->getMessage(), 'Proposal changed')
                ? new \WP_Error('taipb_conversation_changed', 'The page changed since this proposal was made. Ask for a fresh proposal.', ['status' => 409])
                : new \WP_Error('taipb_conversation_failed', 'The draft could not be created.', ['status' => 502]);
        }
        return $this->finish($uuid, $result, $payload, $revision);
    }

    /** A refusal whose text is one of this plugin's fixed messages is shown; anything else gets the fallback. */
    private function refusal(\Throwable $e, string $fallback): \WP_Error
    {
        $text = $e->getMessage();
        if (in_array($text, self::SHOWN, true) || ($e instanceof \RuntimeException && str_starts_with($text, 'Development is pending'))) {
            return new \WP_Error('taipb_conversation_refused', $text, ['status' => 409]);
        }
        return new \WP_Error('taipb_conversation_changed', $fallback, ['status' => 409]);
    }

    /** What the browser gets: the stored fields, the server-computed digest of the proposal, and its validation. Never raw usage rows. */
    private function view(string $uuid, int $revision, array $payload): array
    {
        $proposal = null;
        $stored = is_array($payload['proposal'] ?? null) ? $payload['proposal'] : null;
        if ($stored !== null && ($stored['mode'] ?? '') === 'editor') {
            // Editor proposals are checked again on every view; the browser compares base_hash with the page as it is now.
            try {
                $analysis = DraftProposal::analyze((string) $stored['markup'], ($stored['scope'] ?? '') === 'selection');
                $proposal = ['mode' => 'editor', 'scope' => (string) $stored['scope'], 'title' => '', 'markup' => $analysis['markup'], 'target' => 0,
                    'digest' => hash('sha256', $analysis['markup'] . '|' . (string) $stored['base_hash']), 'base_hash' => (string) $stored['base_hash'],
                    'validation' => $analysis['validation'], 'blocks' => $analysis['blocks'], 'stale' => false];
            } catch (\Throwable) {
                $proposal = ['mode' => 'editor', 'scope' => (string) ($stored['scope'] ?? 'page'), 'title' => '', 'markup' => (string) ($stored['markup'] ?? ''), 'target' => 0,
                    'digest' => '', 'base_hash' => (string) ($stored['base_hash'] ?? ''), 'validation' => ['valid' => false, 'errors' => ['The proposal could not be checked.']], 'blocks' => [], 'stale' => true];
            }
        } elseif ($stored !== null) {
            try {
                $built = DraftProposal::inspect((array) $stored['context'], (string) $stored['title'], (string) $stored['markup'], (array) $stored['references']);
                $proposal = ['title' => $built->title, 'markup' => $built->markup, 'target' => $built->target, 'digest' => $built->digest(),
                    'validation' => $built->inspection['validation'], 'blocks' => $built->inspection['blocks'], 'stale' => false];
            } catch (\Throwable) {
                // The page or site changed since the proposal; show it as unusable rather than hiding the history.
                $proposal = ['title' => (string) $stored['title'], 'markup' => (string) $stored['markup'],
                    'target' => (int) $stored['target'], 'digest' => '', 'validation' => ['valid' => false, 'errors' => []],
                    'blocks' => [], 'stale' => true];
            }
        }
        $postId = (int) ($payload['post_id'] ?? 0);
        return [
            'uuid' => $uuid,
            'revision' => $revision,
            'title' => (string) ($payload['title'] ?? ''),
            'target' => (int) ($payload['target'] ?? 0),
            'post_id' => $postId,
            'edit_url' => $postId > 0 ? get_edit_post_link($postId, 'raw') : null,
            'messages' => array_values((array) ($payload['messages'] ?? [])),
            'disclosures' => array_values(array_filter((array) ($payload['disclosures'] ?? []), 'is_array')),
            'references' => ConversationReferences::view(array_values(array_filter((array) ($payload['design_refs'] ?? []), 'is_array'))),
            'proposal' => $proposal,
            'applied' => is_array($payload['applied'] ?? null) ? $payload['applied'] : null,
            'applying' => is_array($payload['applying'] ?? null) ? ['request_id' => (string) ($payload['applying']['request_id'] ?? '')] : null,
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

    /** Plugin-owned messages that may be shown as they are (all are fixed strings in DraftProposal, ConversationTurn and HandoffWorkflow). */
    private const SHOWN = [
        'Page conversations are unavailable or unauthorized.', 'Only ordinary editable page drafts are supported.',
        'Close the active editor and retry after its lock expires.', 'Cannot create pages.', 'Draft or site context changed. Review a fresh proposal.',
        'Incomplete response. No proposal was prepared.',
        ConversationTurn::QUESTION_MIXED, ConversationTurn::QUESTION_UNUSABLE, ConversationTurn::QUESTION_TOO_MANY,
    ];

    /** Fixed messages only: provider text is logged (redacted) and never returned. */
    private function failure(\Throwable $e): \WP_Error
    {
        $text = $e->getMessage();
        if (in_array($text, self::SHOWN, true) || ($e instanceof \RuntimeException && str_starts_with($text, 'Development is pending'))) {
            return new \WP_Error('taipb_conversation_refused', $text, ['status' => 409]);
        }
        $this->log('turn', $e);
        if ($e instanceof \RuntimeException && stripos($text, 'rate limit') !== false) {
            return new \WP_Error('taipb_rate_limit', 'Rate limit reached. Please wait and try again.', ['status' => 429]);
        }
        if ($e instanceof \RuntimeException && (str_starts_with($text, 'Invalid API key') || stripos($text, 'API key is not configured') !== false)) {
            return new \WP_Error('taipb_no_key', 'The provider API key is missing or was rejected. Check the plugin settings.', ['status' => 401]);
        }
        if ($e instanceof \RuntimeException && (str_starts_with($text, 'Unknown model provider') || str_contains($text, 'does not support conversations'))) {
            return new \WP_Error('taipb_conversation_model', 'The selected model cannot be used for conversations.', ['status' => 400]);
        }
        return new \WP_Error('taipb_conversation_failed', 'The request could not be completed.', ['status' => 502]);
    }

    private function log(string $stage, \Throwable $e): void
    {
        // Redacted, server-side only.
        error_log('[taipb conversations] ' . $stage . ' failed: ' . get_class($e) . ' ' . Redact::credentials($e->getMessage())); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log; credentials are redacted and nothing is returned to the browser.
    }

    /** A title that survives DraftProposal::inspect unchanged (sanitized, bounded), or '' when nothing is left. */
    private function title(string $text): string
    {
        $text = trim(sanitize_text_field($text));
        $text = trim(sanitize_text_field(mb_substr($text, 0, self::MAX_TITLE_CHARS)));
        return $text;
    }

    private function fits(array $payload): bool
    {
        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32);
        return is_string($json) && strlen($json) <= ConversationStore::MAX_BYTES;
    }

    /** Billed usage is kept even when the reply cannot be: the one new entry is appended to the conversation as it is now. */
    private function keepUsage(string $uuid, array $entry): void
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $current = ConversationStore::load($uuid);
            if ($current === null) {
                return;
            }
            $payload = $current['payload'];
            $usage = is_array($payload['usage'] ?? null) ? $payload['usage'] : [];
            $usage[] = $entry;
            $payload['usage'] = array_slice($usage, -self::MAX_USAGE_ENTRIES);
            // The paid call went out with the references' text, even though its reply could not be kept: the disclosure count still moves.
            foreach ((array) ($payload['design_refs'] ?? []) as $i => $ref) {
                if (is_array($ref['sent'] ?? null) && ($ref['sent']['what'] ?? '') !== 'image-bytes') {
                    $payload['design_refs'][$i]['sent']['messages'] = (int) ($ref['sent']['messages'] ?? 0) + 1;
                }
            }
            if ($this->fits($payload) && ConversationStore::save($uuid, $current['revision'], $payload) !== 0) {
                return;
            }
        }
    }

    /** Appends one disclosure to the conversation as it is now, retrying when it moves, like keepUsage. */
    private function recordDisclosure(string $uuid, array $disclosure): void
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $current = ConversationStore::load($uuid);
            if ($current === null) {
                return;
            }
            $payload = $current['payload'];
            $log = array_values(array_filter((array) ($payload['disclosures'] ?? []), 'is_array'));
            $log[] = $disclosure;
            $payload['disclosures'] = array_slice($log, -ConversationReferences::MAX_DISCLOSURES);
            if ($this->fits($payload) && ConversationStore::save($uuid, $current['revision'], $payload) !== 0) {
                return;
            }
        }
        error_log('[taipb conversations] a disclosure could not be recorded'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational log, no content.
    }

    /** Remove this request's claim, reloading until the write lands or the claim is no longer this request's. */
    private function release(string $uuid, string $requestId): void
    {
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $current = ConversationStore::load($uuid);
            if ($current === null || !is_array($current['payload']['applying'] ?? null)
                || !hash_equals((string) ($current['payload']['applying']['request_id'] ?? ''), $requestId)) {
                return;
            }
            $payload = $current['payload'];
            unset($payload['applying']);
            if (ConversationStore::save($uuid, $current['revision'], $payload) !== 0) {
                return;
            }
        }
    }

    /** The draft exists: record it against whatever revision is current, so it can never be applied twice. */
    private function finish(string $uuid, array $result, array $fallback, int $fallbackRevision): \WP_REST_Response
    {
        $payload = $fallback;
        $revision = 0;
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $current = ConversationStore::load($uuid);
            if ($current === null) {
                break;
            }
            $payload = $current['payload'];
            $payload['applied'] = ['post_id' => $result['post_id'], 'receipt' => $result['receipt'], 'at' => time()];
            $payload['proposal'] = null;
            unset($payload['applying']);
            $revision = ConversationStore::save($uuid, $current['revision'], $payload);
            if ($revision !== 0) {
                break;
            }
        }
        $body = $this->view($uuid, $revision ?: $fallbackRevision, $payload);
        $body['applied'] = $body['applied'] ?? ['post_id' => $result['post_id'], 'receipt' => $result['receipt']];
        $body['replayed'] = $result['replayed'];
        $body['edit_url'] = get_edit_post_link($result['post_id'], 'raw');
        return $this->respond($body);
    }

    private function respond(array $data, int $status = 200): \WP_REST_Response
    {
        $response = new \WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }
}
