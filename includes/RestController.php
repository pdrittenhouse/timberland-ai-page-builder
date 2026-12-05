<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

use Timberland\Framework\FigmaUrl;

/**
 * REST API endpoints for the AI Page Builder.
 */
class RestController
{
    /** @var callable(?string): LLMClientInterface */
    private $client_factory;

    private HandoffRuntime $handoff;
    private HandoffWorkflow $workflow;

    public function __construct(?callable $client_factory = null, ?HandoffRuntime $handoff = null)
    {
        $this->client_factory = $client_factory ?? static fn(?string $model): LLMClientInterface => LLMClientFactory::create($model);
        $this->handoff = $handoff ?? new HandoffRuntime();
        if ($handoff !== null) {
            // An injected runtime (tests, harnesses) must also govern the static enforcement points (receipt enrollment, scoped edits).
            HandoffWorkflow::use(new HandoffWorkflow($handoff));
        }
        $this->workflow = HandoffWorkflow::current();
    }

    private const NAMESPACE = 'taipb/v1';

    public function register_routes(): void
    {
        foreach (['inspect','prepare','apply','status','recover'] as $operation) {
            register_rest_route(self::NAMESPACE, '/project/promotion/'.$operation, [
                'methods'=>'POST','permission_callback'=>[$this,'can_manage'],
                'callback'=>static function(\WP_REST_Request $request)use($operation){
                    try{$body=$request->get_json_params();if(!is_array($body))throw new \RuntimeException('JSON object required.');$result=$operation==='inspect'?ProjectPromotion::inspect($body):ProjectPromotion::execute($operation,$body);$response=new \WP_REST_Response($result,200);$response->header('Cache-Control','private, no-store');return $response;}
                    catch(\Throwable $error){return new \WP_Error('taipb_project_promotion',$error->getMessage(),['status'=>409]);}
                }
            ]);
        }
        foreach (['context','prepare','apply','recover','status','binding'] as $operation) {
            register_rest_route(self::NAMESPACE, '/project/edits/'.$operation, [
                'methods'=>'POST', 'permission_callback'=>[$this,'can_manage'],
                'callback'=>static function(\WP_REST_Request $request)use($operation){
                    try { $body=$request->get_json_params();if(!is_array($body))throw new \RuntimeException('JSON edit body required.');
                        $result=ProjectEditing::$operation($body);$response=new \WP_REST_Response($result,200);$response->header('Cache-Control','private, no-store');return $response;
                    } catch(\Throwable $error){return new \WP_Error('taipb_project_edit',$error->getMessage(),['status'=>409]);}
                }
            ]);
        }

        register_rest_route(self::NAMESPACE, '/generate', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_generate'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'prompt' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_textarea_field',
                ],
                'post_type' => [
                    'required' => false,
                    'type' => 'string',
                    'default' => 'page',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'post_id' => [
                    'required' => false,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
                'use_pattern' => [
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'use_patterns' => [
                    'required' => false,
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                    ],
                ],
                'model' => [
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/match', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_match'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'prompt' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_textarea_field',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/analyze', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_analyze'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'prompt' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_textarea_field',
                ],
                'use_pattern' => [
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'use_patterns' => [
                    'required' => false,
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                    ],
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/validate', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_validate'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'markup' => [
                    'required' => true,
                    'type' => 'string',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/project/design-spec', ['methods'=>'POST','permission_callback'=>[$this,'can_manage'],'callback'=>[DesignIntakeRuntime::class,'handle']]);

        register_rest_route(self::NAMESPACE, '/project/catalogue-snapshot', [
            'methods'=>'GET', 'callback'=>[$this,'handle_project_catalogue_snapshot'],
            'permission_callback'=>[$this,'can_manage'],
            'args'=>['post_id'=>['type'=>'integer','default'=>0,'minimum'=>0]],
        ]);

        // Read-only preparation for the manual handoff: derives matching from the site's own catalogue. Writes nothing, calls no model.
        register_rest_route(self::NAMESPACE, '/handoff/prepare', [
            'methods'=>'POST', 'callback'=>[$this,'handle_handoff_prepare'], 'permission_callback'=>[$this,'can_edit'],
        ]);
        // Evaluates a returned developer result against the SERVER's pending record. Read-only: it decides, it never applies content or installs anything.
        register_rest_route(self::NAMESPACE, '/handoff/developer-result', [
            'methods'=>'POST', 'callback'=>[$this,'handle_handoff_developer_result'], 'permission_callback'=>[$this,'can_manage'],
        ]);
        // Explicit abandonment of a pending handoff: server-issued nonce + edit capability; distinct from silently omitting a result.
        register_rest_route(self::NAMESPACE, '/handoff/cancel', [
            'methods'=>'POST', 'callback'=>[$this,'handle_handoff_cancel'], 'permission_callback'=>[$this,'can_edit'],
        ]);

        register_rest_route(self::NAMESPACE, '/manifest', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_get_manifest'],
            'permission_callback' => [$this, 'can_edit'],
        ]);

        register_rest_route(self::NAMESPACE, '/manifest/regenerate', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_regenerate_manifest'],
            'permission_callback' => [$this, 'can_manage'],
        ]);

        register_rest_route(self::NAMESPACE, '/manifest/stats', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_manifest_stats'],
            'permission_callback' => [$this, 'can_edit'],
        ]);

        register_rest_route(self::NAMESPACE, '/checks/pending', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_pending_checks'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'limit' => [
                    'type' => 'integer',
                    'default' => 20,
                    'sanitize_callback' => static fn($v): int => max(1, min(100, (int) $v)),
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/checks/status', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_check_status'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'post_id' => [
                    'type' => 'integer',
                    'required' => true,
                    'sanitize_callback' => static fn($v): int => (int) $v,
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/generation/applied', [
            'methods' => 'POST', 'callback' => [$this, 'handle_generation_applied'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => ['post_id' => ['required' => true, 'type' => 'integer', 'minimum' => 1],
                'receipt' => ['required' => true, 'type' => 'string']],
        ]);

        register_rest_route(self::NAMESPACE, '/checks/start', [
            'methods' => 'POST', 'callback' => [$this, 'handle_check_start'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => ['post_id' => ['required' => true, 'type' => 'integer', 'minimum' => 1]],
        ]);

        register_rest_route(self::NAMESPACE, '/checks/report', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_check_report'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'run_id' => ['required' => true, 'type' => 'string', 'pattern' => '^[a-f0-9]{32}$'],
                'post_id' => [
                    'type' => 'integer',
                    'required' => true,
                    'sanitize_callback' => static fn($v): int => (int) $v,
                ],
                'report' => [
                    'type' => 'object',
                    'required' => true,
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/decompose', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_decompose'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'prompt' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_textarea_field',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/structure', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_structure'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'prompt' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_textarea_field',
                ],
                'decomposition' => [
                    'required' => true,
                    'type' => 'object',
                ],
                'use_patterns' => [
                    'required' => false,
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                    ],
                ],
                'model' => [
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/assemble', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_assemble'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'block_tree' => [
                    'required' => true,
                    'type' => 'object',
                ],
                'prompt' => [
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_textarea_field',
                ],
                'post_id' => [
                    'required' => false,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
                'post_type' => [
                    'required' => false,
                    'type' => 'string',
                    'default' => 'page',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                // Optional: when the caller still has the plan, /assemble can say how much of it
                // survived. Not required, because a caller that only has a tree must still be able
                // to assemble one.
                'decomposition' => [
                    'required' => false,
                    'type' => 'object',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/figma/import-assets', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_figma_import_assets'],
            // upload_files, not edit_posts: this is the one route that writes files to the site.
            'permission_callback' => [$this, 'can_upload'],
            'args' => [
                'url' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => static fn($value): string => trim((string) $value),
                ],
                'refs' => [
                    'required' => true,
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/blocks/placeable', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_placeable_blocks'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'parent' => [
                    'required' => false,
                    'type' => 'string',
                    'default' => '',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'ancestors' => [
                    'required' => false,
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'default' => [],
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/blocks/fields', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_block_fields'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'block' => [
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/decompose-image', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_decompose_image'],
            // `can_edit`, not `can_upload`: this READS an attachment the operator has already put
            // in the library. Requiring upload_files would lock out a Contributor who can
            // legitimately generate from an image somebody else uploaded.
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'attachment_id' => [
                    'required' => true,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/figma/inspect', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_figma_inspect'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'url' => [
                    'required' => true,
                    'type' => 'string',
                    // Deliberately NOT esc_url_raw: FigmaUrl::parse() enforces the host
                    // allowlist, and a sanitiser that quietly repairs a malformed URL would hand
                    // parse() something the operator never typed.
                    //
                    // Wrapped rather than passed as `'trim'`, because REST hands a sanitiser THREE
                    // arguments ($value, $request, $param) and `trim()` accepts two -- which is an
                    // ArgumentCountError, i.e. a fatal on every single request to this route. It
                    // read as "critical error on this website" with the real work untouched and
                    // passing.
                    'sanitize_callback' => static fn($value): string => trim((string) $value),
                ],
                'depth' => [
                    'required' => false,
                    'type' => 'integer',
                    'default' => FigmaReview::DEFAULT_DEPTH,
                    'sanitize_callback' => 'absint',
                ],
                'refresh' => [
                    'required' => false,
                    'type' => 'boolean',
                    'default' => false,
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/generate-context', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_generate_context'],
            'permission_callback' => [$this, 'can_manage'],
            'args' => [
                'post_types' => [
                    'required' => true,
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/generate-pattern-notes', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_generate_pattern_notes'],
            'permission_callback' => [$this, 'can_manage'],
            'args' => [
                'post_id' => [
                    'required' => true,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/history', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_get_history'],
            'permission_callback' => [$this, 'can_edit'],
            'args' => [
                'post_id' => [
                    'required' => false,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
                'per_page' => [
                    'required' => false,
                    'type' => 'integer',
                    'default' => 20,
                    'sanitize_callback' => 'absint',
                ],
                'page' => [
                    'required' => false,
                    'type' => 'integer',
                    'default' => 1,
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);
    }

    /**
     * POST /generate — Submit prompt, get markup.
     */
    public function handle_generate(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $prompt = $request->get_param('prompt');
        $post_type = $request->get_param('post_type') ?? 'page';
        $post_id = $request->get_param('post_id');

        // Normalize: accept use_patterns (array) or use_pattern (string)
        $use_patterns = $request->get_param('use_patterns');
        if (empty($use_patterns)) {
            $use_pattern = $request->get_param('use_pattern');
            $use_patterns = $use_pattern ? [$use_pattern] : [];
        }

        if (empty(trim($prompt))) {
            return new \WP_Error('taipb_empty_prompt', 'Prompt cannot be empty.', ['status' => 400]);
        }

        // B2: direct generation returns markup with no block tree a developer result could bind to, so a pending handoff for this target
        // (or an untargeted request while any is pending) refuses it BEFORE the model is called. The state is the server's, not a request flag.
        try {
            $this->workflow->assert_no_pending((int) $post_id, 'direct generation');
        } catch (\RuntimeException $e) {
            return new \WP_Error('taipb_handoff_pending', $e->getMessage(), ['status' => 409]);
        }

        try {
            $store = Plugin::get_manifest_store();
            $rate_limiter = new RateLimiter();
            $generator = new MarkupGenerator($store, $rate_limiter);

            $model = $request->get_param('model');
            $result = $generator->generate($prompt, $post_type, $post_id, $use_patterns, $model, (array) ($request->get_param('decomposition') ?? []));

            return new \WP_REST_Response($result, 200);
        } catch (\RuntimeException $e) {
            $status = str_contains($e->getMessage(), 'rate limit') ? 429 : 500;
            $status = str_contains($e->getMessage(), 'permission') ? 403 : $status;
            $status = str_contains($e->getMessage(), 'API key') ? 401 : $status;

            return new \WP_Error('taipb_error', $e->getMessage(), ['status' => $status]);
        }
    }

    /**
     * POST /match — Find matching patterns/layouts for a prompt.
     */
    public function handle_match(\WP_REST_Request $request): \WP_REST_Response
    {
        $prompt = $request->get_param('prompt');
        $store = Plugin::get_manifest_store();
        $manifest = $store->get();

        $matches = [];
        $prompt_lower = strtolower($prompt);

        // Search patterns
        foreach ($manifest['patterns'] ?? [] as $pattern) {
            $score = $this->match_score($pattern['title'] ?? '', $prompt_lower);
            if ($score > 0) {
                $matches[] = [
                    'type' => 'pattern',
                    'id' => 'pattern_' . ($pattern['id'] ?? ''),
                    'title' => $pattern['title'],
                    'categories' => $pattern['categories'] ?? [],
                    'score' => $score,
                ];
            }
        }

        // Search layouts
        foreach ($manifest['layouts'] ?? [] as $index => $layout) {
            $score = $this->match_score($layout['name'] ?? '', $prompt_lower);
            if ($score > 0) {
                $matches[] = [
                    'type' => $layout['type'] ?? 'layout',
                    'id' => 'layout_' . $index,
                    'title' => $layout['name'],
                    'collection' => $layout['collection'] ?? '',
                    'score' => $score,
                ];
            }
        }

        // Sort by score descending, take top 5
        usort($matches, fn($a, $b) => $b['score'] <=> $a['score']);
        $matches = array_slice($matches, 0, 5);

        return new \WP_REST_Response([
            'matches' => $matches,
            'has_matches' => !empty($matches),
        ], 200);
    }

    /**
     * Score how well a title matches the user prompt.
     */
    private function match_score(string $title, string $prompt_lower): int
    {
        $title_lower = strtolower($title);

        // Exact substring match (highest score)
        if (str_contains($prompt_lower, $title_lower)) {
            return 10;
        }

        // Word-by-word matching
        $title_words = preg_split('/[\s\-_]+/', $title_lower, -1, PREG_SPLIT_NO_EMPTY);
        $prompt_words = preg_split('/[\s,.\-\/]+/', $prompt_lower, -1, PREG_SPLIT_NO_EMPTY);
        $stop_words = ['a', 'an', 'the', 'with', 'and', 'or', 'for', 'to', 'in', 'on', 'of'];

        $matched = 0;
        $meaningful_words = 0;

        foreach ($title_words as $word) {
            if (in_array($word, $stop_words, true) || strlen($word) < 3) {
                continue;
            }
            $meaningful_words++;
            if (in_array($word, $prompt_words, true)) {
                $matched++;
            }
        }

        if ($meaningful_words === 0) {
            return 0;
        }

        // Require at least half of meaningful title words to match
        $match_ratio = $matched / $meaningful_words;
        if ($match_ratio >= 0.5 && $matched >= 2) {
            return (int) ($match_ratio * 8);
        }

        return 0;
    }

    /**
     * POST /analyze — Analyze a pattern + prompt for potential ambiguities.
     * Returns clarification questions the user should answer before generation.
     */
    public function handle_analyze(\WP_REST_Request $request): \WP_REST_Response
    {
        $prompt = $request->get_param('prompt');

        // Normalize: accept use_patterns (array) or use_pattern (string)
        $use_patterns = $request->get_param('use_patterns');
        if (empty($use_patterns)) {
            $use_pattern = $request->get_param('use_pattern');
            $use_patterns = $use_pattern ? [$use_pattern] : [];
        }

        $store = Plugin::get_manifest_store();
        $manifest = $store->get();

        // Detect ambiguities across ALL selected patterns
        $questions = [];
        foreach ($use_patterns as $pattern_id) {
            $pattern_questions = $this->detect_ambiguities($prompt, $pattern_id, $manifest);
            foreach ($pattern_questions as $q) {
                // Prefix question IDs with pattern ID to avoid collisions
                // when multiple patterns produce the same question type
                if (count($use_patterns) > 1) {
                    $q['id'] = $pattern_id . '__' . $q['id'];
                    $q['pattern_id'] = $pattern_id;
                }
                $questions[] = $q;
            }
        }

        return new \WP_REST_Response([
            'questions' => $questions,
            'has_questions' => !empty($questions),
        ], 200);
    }

    /**
     * Detect ambiguities between a prompt and pattern that need user clarification.
     */
    private function detect_ambiguities(string $prompt, string $pattern_id, array $manifest): array
    {
        $questions = [];
        $prompt_lower = strtolower($prompt);

        // Resolve pattern content
        $content = $this->resolve_pattern_content($pattern_id, $manifest);
        if (!$content) {
            return $questions;
        }

        // Check for text content modifications
        $mentions_title = (bool) preg_match('/\b(title|heading|headline)\b/i', $prompt_lower);
        $mentions_description = (bool) preg_match('/\b(description|text|body|content|copy|paragraph)\b/i', $prompt_lower);
        $mentions_text_change = $mentions_title || $mentions_description;

        // Analyze pattern for container blocks with both InnerBlocks and data fields
        preg_match_all(
            '/<!-- wp:acf\/([a-z0-9-]+) (\{.*?\}) -->/s',
            $content,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        );

        foreach ($matches as $match) {
            $block_slug = $match[1][0];
            $block_name = 'acf/' . $block_slug;
            $json_str = $match[2][0];
            $open_end = $match[0][1] + strlen($match[0][0]);

            $close_tag = "<!-- /wp:acf/{$block_slug} -->";
            $close_pos = strpos($content, $close_tag, $open_end);
            if ($close_pos === false) {
                continue;
            }

            $inner_content = substr($content, $open_end, $close_pos - $open_end);
            $block_json = json_decode($json_str, true);
            $data = $block_json['data'] ?? [];

            // Hero-unit specific ambiguity detection
            if ($block_slug === 'hero-unit' && $mentions_text_change) {
                $hero_type = $data['hero_type'] ?? '';
                $has_inner_heading = (bool) preg_match('/<!-- wp:heading/', $inner_content);
                $has_data_title = !empty($data['title'] ?? '');

                // Ambiguous: feature/jumbotron with BOTH InnerBlocks headings and data field title
                if (in_array($hero_type, ['feature', 'jumbotron'], true) && $has_inner_heading && $has_data_title) {
                    $questions[] = [
                        'id' => 'hero_content_location',
                        'block' => $block_name,
                        'question' => 'This hero has content in both the block settings and InnerBlocks. Where should the title/text changes be applied?',
                        'options' => [
                            ['value' => 'data_fields', 'label' => 'Block settings (title, subtitle, text fields)'],
                            ['value' => 'innerblocks', 'label' => 'InnerBlocks (heading and paragraph blocks inside)'],
                            ['value' => 'both', 'label' => 'Update both locations'],
                        ],
                        'default' => 'data_fields',
                    ];
                }
            }
        }

        // Check for image-related ambiguity
        $mentions_image = (bool) preg_match('/\b(image|photo|picture|img|logo|icon|banner|thumbnail)\b/i', $prompt_lower);
        $has_url = (bool) preg_match('#https?://#i', $prompt);

        if ($mentions_image) {
            // Try to extract a filename from the prompt (quoted or after "named/called/file")
            $image_filename = null;
            if (preg_match("#['\"]([^'\"]+\.\w{2,5})['\"]#", $prompt, $fname_matches)) {
                $image_filename = $fname_matches[1];
            } elseif (preg_match('/(?:named?|called|file(?:name)?)\s+(\S+\.\w{2,5})/i', $prompt, $fname_matches)) {
                $image_filename = $fname_matches[1];
            }

            if ($image_filename) {
                // Try to resolve the filename in the media library
                $resolved_id = $this->resolve_media_attachment($image_filename);

                if ($resolved_id) {
                    // Image found in media library — no question needed.
                    // The post-processor's resolve_image_reference() will handle it.
                } else {
                    // Image NOT found in media library
                    $questions[] = [
                        'id' => 'image_handling',
                        'question' => "Could not find '{$image_filename}' in the media library. What would you like to do?",
                        'options' => [
                            ['value' => 'keep', 'label' => 'Keep the existing pattern image'],
                            ['value' => 'provide_name', 'label' => 'Try a different filename'],
                            ['value' => 'provide_url', 'label' => 'Provide an image URL instead'],
                            ['value' => 'clear', 'label' => 'Remove the image (set it manually later)'],
                        ],
                        'default' => 'keep',
                    ];
                }
            } elseif (!$has_url) {
                // User mentions image but no filename or URL provided
                $has_pattern_image = (bool) preg_match('/"[a-z_]*image[a-z_]*"\s*:\s*\d+/', $content);
                if ($has_pattern_image) {
                    $questions[] = [
                        'id' => 'image_handling',
                        'question' => 'This pattern has an existing image. You mentioned an image — what should we do?',
                        'options' => [
                            ['value' => 'keep', 'label' => 'Keep the existing pattern image'],
                            ['value' => 'provide_name', 'label' => 'Specify an image filename from the media library'],
                            ['value' => 'provide_url', 'label' => 'Provide an image URL'],
                            ['value' => 'clear', 'label' => 'Remove the image (set it manually later)'],
                        ],
                        'default' => 'keep',
                    ];
                }
            }
            // If user provided a URL, no question needed — post-processor handles it
        }

        return $questions;
    }

    /**
     * Resolve pattern/layout content from its ID.
     */
    private function resolve_pattern_content(string $pattern_id, array $manifest): ?string
    {
        if (str_starts_with($pattern_id, 'pattern_')) {
            $id = (int) substr($pattern_id, 8);
            foreach ($manifest['patterns'] ?? [] as $pattern) {
                if (($pattern['id'] ?? 0) === $id) {
                    return $pattern['content'] ?? null;
                }
            }
        } elseif (str_starts_with($pattern_id, 'layout_')) {
            $index = (int) substr($pattern_id, 7);
            $layouts = $manifest['layouts'] ?? [];
            if (isset($layouts[$index])) {
                return $layouts[$index]['content'] ?? null;
            }
        }
        return null;
    }

    /**
     * Resolve an image filename or description to a WordPress attachment ID.
     */
    private function resolve_media_attachment(string $value): ?int
    {
        $value = trim($value);
        if (empty($value)) {
            return null;
        }

        // Filename with extension — query _wp_attached_file meta
        if (preg_match('/\.\w{2,5}$/', $value)) {
            $filename = sanitize_file_name(basename($value));
            global $wpdb;
            $id = $wpdb->get_var($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta}
                 WHERE meta_key = '_wp_attached_file'
                 AND meta_value LIKE %s
                 ORDER BY post_id DESC LIMIT 1",
                '%' . $wpdb->esc_like($filename)
            ));
            if ($id) {
                return (int) $id;
            }
        }

        // Search by post title
        $posts = get_posts([
            'post_type'   => 'attachment',
            'post_status' => 'inherit',
            's'           => $value,
            'numberposts' => 1,
            'fields'      => 'ids',
        ]);

        return !empty($posts) ? (int) $posts[0] : null;
    }

    /**
     * POST /validate — Validate a markup string.
     */
    public function handle_validate(\WP_REST_Request $request): \WP_REST_Response
    {
        $markup = $request->get_param('markup');

        $store = Plugin::get_manifest_store();
        $manifest = $store->get();
        $validator = new MarkupValidator($manifest, Plugin::get_schema_oracle());

        return new \WP_REST_Response($validator->validate($markup), 200);
    }

    /** Read-only developer export. Explicitly disabled outside identified disposable environments. */
    public function handle_project_catalogue_snapshot(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        try {
            VerificationRun::require_isolation();
            $snapshot=(new ProjectCatalogueRuntime())->capture((int)$request->get_param('post_id'));
            return new \WP_REST_Response($snapshot,200,['Cache-Control'=>'private, no-store']);
        } catch (\Throwable $error) {
            return new \WP_Error('taipb_project_catalogue_unavailable',$error->getMessage(),['status'=>409]);
        }
    }

    public function handle_handoff_prepare(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $input = $request->get_json_params();
        if (!is_array($input) || strlen((string) wp_json_encode($input)) > 400000) {
            return new \WP_Error('taipb_handoff_invalid', 'The handoff payload is missing or too large.', ['status' => 400]);
        }
        try {
            $postId = (int) ($input['post_id'] ?? 0);
            if ($postId > 0 && !$this->handoff->can_edit($postId)) {
                return new \WP_Error('taipb_handoff_forbidden', 'You may not prepare a handoff for this page.', ['status' => 403]);
            }
            $content = $this->handoff->post_content_sha256($postId);
            // B1: the ACTUAL project/registry snapshot, sealed and verified, is the authority for editor AND developer candidates.
            $live = $this->handoff->effective($postId);
            if ($live !== null) {
                $analysis = HandoffExport::prepare_from_catalogue($input, $live['catalogue'], ['post_id' => $postId, 'post_type' => $this->handoff->post_type($postId), 'page_content_sha256' => $content]);
            } else {
                // No authoritative catalogue can be captured here (not an identified disposable environment, or a source changed): the manual
                // export still works from the generation manifest, labelled as such, and creates no mandatory development gate.
                $entries = HandoffExport::entries_from_manifest($this->handoff->manifest_store()->get());
                $identity = HandoffExport::manifest_identity($entries);
                $identity['page_content_sha256'] = $content;
                $analysis = HandoffExport::prepare($input, $entries, $identity);
            }
            $workflow = $this->workflow->record_prepared($analysis, $postId);
            return new \WP_REST_Response($analysis + ['workflow' => $workflow], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\InvalidArgumentException $error) {
            return new \WP_Error('taipb_handoff_invalid', $error->getMessage(), ['status' => 400]);
        } catch (\Throwable $error) {
            return new \WP_Error('taipb_handoff_unavailable', $error->getMessage(), ['status' => 409]);
        }
    }

    /**
     * Evaluates a developer result against the SERVER's pending record for the page. The client's analysis, if sent at all, is only
     * compared with that record. A block tree is required: approval is bound to the exact tree, never to the result alone.
     */
    public function handle_handoff_developer_result(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $manifest = $request->get_param('manifest');
        $tree = $request->get_param('block_tree');
        $postId = (int) $request->get_param('post_id');
        if (!is_array($manifest) || !is_array($tree) || empty($tree['blocks'])) {
            return new \WP_Error('taipb_handoff_invalid', 'A developer result manifest and the block tree it applies to are required.', ['status' => 400]);
        }
        if (!$this->workflow->pending($postId)) {
            return new \WP_Error('taipb_handoff_none_pending', 'No pending handoff exists for this page; prepare one first.', ['status' => 409]);
        }
        $decision = $this->workflow->check($postId, ['tree_sha256' => HandoffWorkflow::tree_sha256($tree), 'markup_sha256' => str_repeat('0', 64)], $manifest, $request->get_param('analysis'), false);
        return new \WP_REST_Response(['permitted' => $decision['permitted'], 'reasons' => $decision['reasons'], 'state' => $decision['state'], 'authorization' => 'none',
            'note' => 'A decision only. Approval is recorded when the exact tree is assembled; nothing was applied.'], $decision['permitted'] ? 200 : 409, ['Cache-Control' => 'private, no-store']);
    }

    /** Explicit, nonce-protected abandonment of the pending handoff for a page. Nothing is saved or published. */
    public function handle_handoff_cancel(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $postId = (int) $request->get_param('post_id');
        $nonce = $request->get_param('nonce');
        if (!is_string($nonce) || $nonce === '') {
            return new \WP_Error('taipb_handoff_invalid', 'The cancel confirmation is required.', ['status' => 400]);
        }
        try {
            $result = $this->workflow->cancel($postId, $nonce, (string) ($request->get_param('reason') ?? ''));
        } catch (\RuntimeException $error) {
            return new \WP_Error('taipb_handoff_cancel_refused', $error->getMessage(), ['status' => 403]);
        }
        return new \WP_REST_Response($result, $result['cancelled'] ? 200 : 404, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * GET /manifest — Get the manifest (for debugging/inspection).
     */
    public function handle_get_manifest(\WP_REST_Request $request): \WP_REST_Response
    {
        $store = Plugin::get_manifest_store();
        return new \WP_REST_Response($store->get(), 200);
    }

    /**
     * POST /manifest/regenerate — Rebuild the manifest.
     */
    public function handle_regenerate_manifest(\WP_REST_Request $request): \WP_REST_Response
    {
        $store = Plugin::get_manifest_store();
        $manifest = $store->regenerate();
        $stats = $store->get_stats();

        return new \WP_REST_Response([
            'message' => 'Manifest regenerated successfully.',
            'stats' => $stats,
        ], 200);
    }

    /**
     * GET /manifest/stats — Get manifest statistics.
     */
    public function handle_manifest_stats(\WP_REST_Request $request): \WP_REST_Response
    {
        $store = Plugin::get_manifest_store();
        return new \WP_REST_Response($store->get_stats(), 200);
    }

    /**
     * GET /history — List past generations.
     */
    public function handle_get_history(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'taipb_history';

        $per_page = min($request->get_param('per_page') ?? 20, 100);
        $page = max($request->get_param('page') ?? 1, 1);
        $offset = ($page - 1) * $per_page;
        $post_id = $request->get_param('post_id');

        $where = 'WHERE 1=1';
        $params = [];

        // Non-admins can only see their own history
        if (!current_user_can('manage_options')) {
            $where .= ' AND user_id = %d';
            $params[] = get_current_user_id();
        }

        if ($post_id) {
            $where .= ' AND post_id = %d';
            $params[] = $post_id;
        }

        $count_sql = "SELECT COUNT(*) FROM {$table_name} {$where}";
        $total = $params ? (int) $wpdb->get_var($wpdb->prepare($count_sql, ...$params)) : (int) $wpdb->get_var($count_sql);

        $params[] = $per_page;
        $params[] = $offset;
        $query = "SELECT id, user_id, prompt, post_id, post_type, model, input_tokens, output_tokens, created_at FROM {$table_name} {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d";
        $results = $wpdb->get_results($wpdb->prepare($query, ...$params));

        return new \WP_REST_Response([
            'items' => $results,
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'total_pages' => ceil($total / $per_page),
        ], 200);
    }

    /**
     * POST /decompose — Decompose a prompt into structured layout sections.
     */
    public function handle_decompose(\WP_REST_Request $request): \WP_REST_Response
    {
        $prompt = $request->get_param('prompt');
        $store = Plugin::get_manifest_store();
        $manifest = $store->get();

        try {
            $decomposer = new PromptDecomposer();
            $result = $decomposer->decompose($prompt, $manifest);

            return new \WP_REST_Response([
                'decomposition' => $result,
                'has_sections' => !empty($result['sections']),
            ], 200);
        } catch (\RuntimeException $e) {
            // Decomposition failed — return empty result so caller falls back to keyword matching
            return new \WP_REST_Response([
                'decomposition' => ['sections' => [], 'overall_intent' => '', 'suggested_pattern_ids' => []],
                'has_sections' => false,
                'error' => $e->getMessage(),
            ], 200);
        }
    }

    /**
     * POST /figma/import-assets — bring a frame's own images into the media library.
     *
     * The answer to a measured dead end: the fidelity report showed 10 image slots described and 0
     * set, and that was *unreachable* rather than ignored -- the plan named an image and gave the
     * model nothing to reference, while an image field needs a URL, a filename or a description.
     * No prompting fixes that; the asset has to exist locally first.
     *
     * Explicit and separate from `/figma/inspect` on purpose. Inspect lists 17 candidate pages for
     * one file; importing there would drop a whole file's imagery into the library before anyone
     * had chosen a page.
     */
    public function handle_figma_import_assets(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if (!FigmaSupport::available()) {
            return FigmaSupport::unavailable_error();
        }

        if (!FigmaCredentials::is_configured()) {
            return new \WP_Error(
                'taipb_figma_no_token',
                'No Figma access token is configured. Add one in the AI Page Builder settings.',
                ['status' => 400]
            );
        }

        $ref = FigmaUrl::parse((string) $request->get_param('url'));

        if (is_wp_error($ref)) {
            return new \WP_Error($ref->get_error_code(), $ref->get_error_message(), ['status' => 400]);
        }

        $refs = array_values(array_filter((array) $request->get_param('refs'), 'is_string'));

        if ($refs === []) {
            return new \WP_Error(
                'taipb_no_refs',
                'No image references were supplied. They come from a section\'s `image_refs`.',
                ['status' => 400]
            );
        }

        $result = (new FigmaAssets())->import($ref, $refs);

        if (is_wp_error($result)) {
            $code = $result->get_error_code();
            $status = 'figma_rate_limited' === $code ? 429 : ('figma_forbidden' === $code ? 403 : 502);

            return new \WP_Error($code, Redact::credentials($result->get_error_message()), ['status' => $status]);
        }

        return new \WP_REST_Response($result + [
            // One map for the caller to use, since "imported" and "reused" are the same thing to a
            // block tree and only differ in whether this call paid for them.
            'attachments' => $result['imported'] + $result['reused'],
        ], 200);
    }

    /**
     * GET /blocks/placeable — which blocks may legally sit at a given position.
     *
     * UC5. The structure review could edit a block's field VALUES and not its identity, so an
     * operator who could see that the wrong block had been chosen could only edit its heading. This
     * is what lets them change it.
     *
     * **Filtered, not listed.** Offering all 48 and letting validation reject the illegal ones
     * would be worse than offering none, because the operator would reasonably trust the list.
     *
     * This once said "the panel and the validator cannot disagree" while reimplementing the three
     * primitives locally, which made it a statement of intent rather than a property of the code.
     * Both now call {@see BlockPlacement}, so it is true by construction.
     *
     * Names and titles only. The full manifest is **1.4 MB** on this install -- 14,972 field
     * definitions -- which is not something to pull into the editor to populate a dropdown; fields
     * come from `/blocks/fields` for the one block actually chosen.
     */
    public function handle_placeable_blocks(\WP_REST_Request $request): \WP_REST_Response
    {
        $manifest = Plugin::get_manifest_store()->get();
        $parent = (string) $request->get_param('parent');
        $ancestors = array_values(array_filter((array) $request->get_param('ancestors'), 'is_string'));

        return new \WP_REST_Response([
            'blocks' => self::placeable_blocks($manifest, $parent, $ancestors),
            'parent' => $parent,
        ], 200);
    }

    /**
     * The filtering itself, with no request or response around it.
     *
     * Public and parameterised so the test can drive THIS code rather than a reconstruction of it.
     * The previous version of the test reached a private method through reflection and reimplemented
     * the loop around it, which meant it still passed while the endpoint and the validator used two
     * different rule implementations -- the exact divergence it was written to catch.
     *
     * @param array<string, mixed> $manifest
     * @param list<string>         $ancestors open stack above this position, outermost first
     *
     * @return list<array{name: string, title: string, is_container: bool}>
     */
    public static function placeable_blocks(array $manifest, string $parent, array $ancestors): array
    {
        $blocks = $manifest['blocks'] ?? [];
        $out = [];

        foreach ($blocks as $name => $block) {
            if (!BlockPlacement::allows((string) $name, $parent, $ancestors, $blocks)) {
                continue;
            }

            $out[] = [
                'name' => (string) $name,
                'title' => (string) ($block['title'] ?? $name),
                'is_container' => (bool) ($block['is_container'] ?? false),
            ];
        }

        return $out;
    }

    /**
     * GET /checks/pending — published generated pages whose post-publish checks are owed.
     *
     * VP4. The gate needs Playwright, ~7 s and a real Chromium, none of which belongs in a
     * WordPress request, so the direction is inverted: this lists what is owed and the suite
     * pulls. See {@see CheckQueue} for why the list is derived from the posts rather than kept.
     */
    public function handle_pending_checks(\WP_REST_Request $request): \WP_REST_Response
    {
        $limit = (int) $request->get_param('limit');

        return new \WP_REST_Response(['pending' => CheckQueue::pending($limit)], 200);
    }

    /**
     * POST /decompose-image — FG1's reduced-fidelity input.
     *
     * Takes an ATTACHMENT ID, not an upload and not a URL. The media library has already done the
     * work: WordPress validated the type on upload, the capability check for putting it there
     * happened then, and the bytes are on disk. Accepting a URL instead would mean fetching a host
     * the caller names, which is the SSRF surface FG2 closed on the Figma side, and accepting a
     * raw upload here would duplicate `wp_handle_upload`'s validation badly.
     *
     * The response carries `fidelity: reduced` in the payload rather than only in the UI, because
     * a banner can be dismissed and a downstream consumer still needs to know what it is holding.
     */
    public function handle_decompose_image(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $id = (int) $request->get_param('attachment_id');
        $path = get_attached_file($id);

        if (!$id || 'attachment' !== get_post_type($id) || !$path || !file_exists($path)) {
            return new \WP_Error('taipb_no_attachment', 'No such image in the media library.', ['status' => 404]);
        }

        if (!current_user_can('read_post', $id)) {
            return new \WP_Error('taipb_forbidden', 'Not allowed to read this attachment.', ['status' => 403]);
        }

        // The STORED type, not the extension and not the client's word for it.
        $media_type = (string) get_post_mime_type($id);

        if (!in_array($media_type, ScreenshotDecomposer::ALLOWED_TYPES, true)) {
            return new \WP_Error(
                'taipb_unsupported_image',
                sprintf('`%s` cannot be read as a design. Use PNG, JPEG, GIF or WebP.', $media_type),
                ['status' => 400]
            );
        }

        try {
            $client = LLMClientFactory::create();
        } catch (\Throwable $e) {
            return new \WP_Error('taipb_no_client', Redact::credentials($e->getMessage()), ['status' => 500]);
        }

        $bytes = (string) file_get_contents($path);

        try {
            $plan = (new ScreenshotDecomposer($client))->from_image($bytes, $media_type);
        } catch (\Throwable $e) {
            // The provider's own message, redacted. An unverified vision path is one of the ways
            // this fails, so the warning below travels with the error rather than replacing it.
            return new \WP_Error('taipb_image_failed', Redact::credentials($e->getMessage()), [
                'status' => 502,
                'vision_verified' => $client->vision_is_verified(),
            ]);
        }

        return new \WP_REST_Response([
            'decomposition' => $plan,
            'fidelity' => 'reduced',
            /*
             * Surfaced on SUCCESS too, not only on failure. The OpenAI image path has never been
             * run against a funded account, so a plausible-looking plan from it is exactly the
             * case where nobody would think to doubt the wiring.
             */
            'vision_verified' => $client->vision_is_verified(),
            'notice' => $client->vision_is_verified()
                ? 'Derived from an image: no frame names, no measured order and no design provenance. A Figma URL gives all three.'
                : 'Derived from an image using a provider whose image path has not been verified against a live account. Treat the result as unconfirmed.',
        ], 200);
    }

    /**
     * GET /checks/status — what the editor needs to describe one page's checks.
     *
     * Four states, and the editor must not collapse them. `generated: false` is a page this
     * plugin never touched. `expected: false` is a site where nobody runs the suite, so no report
     * will ever arrive -- reporting that as "pending" would promise something that never comes.
     * `pending: true` is a check genuinely owed. And a stored report may be CLEAN, FAILING, or
     * clean-but-vacuous, which is why `covered_nothing` travels separately: a spec that generates
     * zero tests passes, so without it a run that checked nothing looks like a run that passed.
     */
    public function handle_check_status(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $post_id = (int) $request->get_param('post_id');

        if ($post_id <= 0 || !get_post($post_id)) {
            return new \WP_Error('taipb_unknown_post', 'No such post.', ['status' => 404]);
        }

        if (!current_user_can('edit_post', $post_id)) {
            return new \WP_Error('taipb_forbidden', 'Not allowed to read this post.', ['status' => 403]);
        }

        $settings = get_option('taipb_settings', []);
        $report = CheckQueue::report_for($post_id);
        $generated = '' !== (string) get_post_meta($post_id, CheckQueue::GENERATED_META, true);

        return new \WP_REST_Response([
            'generated' => $generated,
            'expected' => !empty($settings['expect_post_publish_checks']),
            'published' => 'publish' === get_post_status($post_id),
            'pending' => $generated
                && CheckQueue::pending_for($post_id),
            'report' => $report,
            'generation_state' => get_post_meta($post_id, GenerationReceipt::STATE, true),
        ], 200);
    }

    /**
     * POST /checks/report — store what the suite found.
     *
     * The payload comes from outside WordPress, so `CheckQueue` keeps only the shape it defines
     * and reads `checked_modified` from the post itself rather than from the body -- a page edited
     * mid-run must stay pending rather than be marked checked against markup it no longer has.
     */
    public function handle_check_start(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        try {
            return new \WP_REST_Response(VerificationRun::begin((int) $request->get_param('post_id')), 200);
        } catch (\RuntimeException $e) {
            return new \WP_Error('taipb_check_unavailable', $e->getMessage(), ['status' => 409]);
        }
    }

    public function handle_generation_applied(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        if (!GenerationReceipt::apply((int) $request->get_param('post_id'), (string) $request->get_param('receipt'))) {
            return new \WP_Error('taipb_generation_not_saved', 'Saved content does not match an available receipt.', ['status' => 409]);
        }
        return new \WP_REST_Response(['enrolled' => true], 200);
    }

    public function handle_check_report(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $post_id = (int) $request->get_param('post_id');

        if ($post_id <= 0 || !get_post($post_id)) {
            return new \WP_Error('taipb_unknown_post', 'No such post.', ['status' => 404]);
        }

        // The capability is `edit_posts`, which is not the same as being allowed to write to THIS
        // post -- a Contributor can edit their own drafts and nothing else. Checked per post for
        // the same reason the upload route is gated separately from the generate route.
        if (!current_user_can('edit_post', $post_id)) {
            return new \WP_Error('taipb_forbidden', 'Not allowed to record a report for this post.', ['status' => 403]);
        }

        try {
            VerificationRun::finish($post_id, (string) $request->get_param('run_id'), (array) $request->get_param('report'));
        } catch (\RuntimeException $e) {
            return new \WP_Error('taipb_stale_check', $e->getMessage(), ['status' => 409]);
        }

        return new \WP_REST_Response(['stored' => true, 'report' => CheckQueue::report_for($post_id)], 200);
    }

    /**
     * GET /blocks/fields — one block's content field names.
     *
     * Served from the same `PromptBuilder` path the model's `get_block_fields` tool uses, so the
     * editor and the model agree on what a block accepts rather than each deciding separately --
     * the duplication this subsystem has been bitten by four times.
     *
     * Needed because swapping a block changes which fields exist, and silently carrying over values
     * the new block has no home for would produce validation errors the operator did not cause.
     */
    public function handle_block_fields(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $manifest = Plugin::get_manifest_store()->get();
        $block = (string) $request->get_param('block');

        if (!isset($manifest['blocks'][$block])) {
            return new \WP_Error(
                'taipb_unknown_block',
                sprintf('No block named `%s` is registered.', $block),
                ['status' => 404]
            );
        }

        $selection = [];
        foreach (['fields', 'categories', 'offset', 'limit'] as $key) {
            $value = $request->get_param($key);
            if (null !== $value) {
                $selection[$key] = $value;
            }
        }
        try {
            $contract = FieldContext::select($manifest['blocks'][$block], $selection, Plugin::get_schema_oracle()->schema_for($block));
        } catch (\RuntimeException $e) {
            return new \WP_Error('taipb_invalid_field_selection', $e->getMessage(), ['status' => 400]);
        }
        return new \WP_REST_Response([
            'block' => $block,
            'fields' => array_column($contract['fields'], 'name'),
            'contract' => $contract,
        ], 200);
    }

    /**
     * POST /figma/inspect — Candidate page designs in a Figma link, each with the plan it yields.
     *
     * Step 1 of the Figma path, and it ends where the prompt path's step 1 ends: at a
     * `decomposition` the operator confirms before `/structure`. There is no Figma-specific
     * confirmation, because there must not be two.
     *
     * One outbound fetch. See {@see FigmaReview} for why every candidate is derived at once rather
     * than on demand.
     */
    public function handle_figma_inspect(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        // Before the credential check, because a missing reader is not the operator's token problem.
        if (!FigmaSupport::available()) {
            return FigmaSupport::unavailable_error();
        }

        if (!FigmaCredentials::is_configured()) {
            return new \WP_Error(
                'taipb_figma_no_token',
                'No Figma access token is configured. Add one in the AI Page Builder settings.',
                ['status' => 400]
            );
        }

        $ref = FigmaUrl::parse((string) $request->get_param('url'));

        if (is_wp_error($ref)) {
            // Surfaced as 400, not 500: a link to the wrong host or a file URL with no node is the
            // operator's to fix, and the allowlist rejection in particular should read as a
            // rejected input rather than as a server fault.
            return new \WP_Error($ref->get_error_code(), $ref->get_error_message(), ['status' => 400]);
        }

        $result = FigmaReview::inspect(
            $ref,
            (int) $request->get_param('depth'),
            null,
            (bool) $request->get_param('refresh')
        );

        if (is_wp_error($result)) {
            // Rate limiting is not a bad gateway. 429 is the one failure here the caller should
            // retry unchanged, and the one the operator must not read as "my token died".
            $code = $result->get_error_code();
            $status = 'figma_rate_limited' === $code ? 429 : ('figma_forbidden' === $code ? 403 : 502);

            return new \WP_Error(
                $code,
                Redact::credentials($result->get_error_message()),
                ['status' => $status]
            );
        }

        return new \WP_REST_Response($result + [
            // The caller needs to tell "the file has no page designs" from "the link was fine and
            // the fetch worked". Both are 200, and only one is worth retrying at another depth.
            'has_candidates' => $result['candidates'] !== [],
        ], 200);
    }

    /**
     * POST /structure — Generate a JSON block tree from a confirmed layout plan.
     * Step 2 of the multi-step pipeline: LLM outputs structured JSON, not markup.
     */
    public function handle_structure(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $prompt = $request->get_param('prompt');
        $decomposition = $request->get_param('decomposition');
        $use_patterns = $request->get_param('use_patterns') ?? [];
        $model = $request->get_param('model');

        if (empty(trim($prompt))) {
            return new \WP_Error('taipb_empty_prompt', 'Prompt cannot be empty.', ['status' => 400]);
        }

        if (empty($decomposition['sections'])) {
            return new \WP_Error('taipb_no_sections', 'Decomposition must contain sections.', ['status' => 400]);
        }

        try {
            $store = Plugin::get_manifest_store();
            $manifest = $store->get();

            $prompt_builder = new StructurePromptBuilder($manifest);
            $client = ($this->client_factory)($model);

            // Tool mode, matching what MarkupGenerator already does for direct mode.
            //
            // The alternative is `build()`, which keyword-scores the operator's prose to decide
            // which blocks to describe -- and measured against the real manifest, a Figma-derived
            // prompt scored 6 blocks of 48 with no content block among them, so the model invented
            // field names on the structural blocks it had been given. Pattern-seeded calls stay on
            // the inline path: a selected pattern already names its blocks, so there is nothing to
            // choose and the catalogue would be overhead.
            $settings = Plugin::get_settings();
            $use_tools = 'tools' === ($settings['context_mode'] ?? 'tools') && [] === $use_patterns;

            if ($use_tools) {
                $budget = new PromptBudget([
                    'post_type' => $request->get_param('post_type') ?? 'page',
                    'prompt' => $prompt,
                ]);

                $system_prompt = $prompt_builder->build_for_tools(
                    $prompt,
                    $decomposition,
                    (new CuratedContext())->selection_index()
                );

                $budget->charge('system prompt', $system_prompt);

                // BlockContextTool serves PromptBuilder::describe_block(), so the field text a
                // structure call sees is byte-identical to what a direct generation sees. Two
                // prompts, one definition of what a block looks like -- the duplication this
                // subsystem keeps getting bitten by is exactly what that avoids.
                $context_tool = new BlockContextTool($manifest, $budget, new PromptBuilder($manifest));
                $gap_tool = new GapTool();
                $token_tool = new DesignTokenTool($budget);

                $dispatch = static function (string $name, array $input) use ($context_tool, $gap_tool, $token_tool): string {
                    if (GapTool::NAME === $name) {
                        return $gap_tool->dispatch($input);
                    }

                    if (DesignTokenTool::NAME === $name) {
                        return $token_tool->dispatch($input);
                    }

                    return $context_tool->dispatch($name, $input);
                };

                $api_response = $client->generate_with_tools(
                    $system_prompt,
                    $prompt,
                    [$context_tool->definition(), $gap_tool->definition(), $token_tool->definition()],
                    $dispatch
                );
            } else {
                $system_prompt = $prompt_builder->build($prompt, $decomposition, $use_patterns);
                $api_response = $client->generate($system_prompt, $prompt);
            }

            GapLog::record($use_tools ? $gap_tool->gaps() : [], $prompt, get_current_user_id());

            // Parse the JSON block tree from the response
            $block_tree = $this->parse_block_tree($api_response['content']);

            if (empty($block_tree['blocks'])) {
                // "Please try again" is advice, and it was wrong for the most likely cause. A reply
                // cut off at the token cap truncates mid-JSON every time at that plan size, so
                // retrying burns another full call to fail identically. The clients already return
                // `stop_reason`; this route simply threw it away and blamed the model.
                $truncated = 'max_tokens' === ($api_response['stop_reason'] ?? '');

                return new \WP_Error(
                    'taipb_invalid_structure',
                    $truncated
                        ? sprintf(
                            'The model ran out of output budget before finishing the block tree '
                            . '(%d tokens used, stopped at the limit). Raise max_tokens in '
                            . 'settings, or confirm fewer sections. Retrying will hit the same '
                            . 'limit.',
                            (int) ($api_response['output_tokens'] ?? 0)
                        )
                        : sprintf(
                            'No block tree could be read from the response (%d characters, '
                            . 'finished with "%s").',
                            strlen((string) $api_response['content']),
                            (string) ($api_response['stop_reason'] ?? 'unknown')
                        ),
                    ['status' => 422, 'stop_reason' => $api_response['stop_reason'] ?? null,
                        'gaps' => $use_tools ? $gap_tool->gaps() : [], 'withheld' => $use_tools ? $context_tool->withheld() : []]
                );
            }

            try {
                StructureContract::assert_tree($block_tree, $manifest, $use_tools ? array_values(array_diff($context_tool->served(), $context_tool->withheld())) : null);
            } catch (\RuntimeException $e) {
                return new \WP_Error('taipb_invalid_structure', $e->getMessage(), ['status' => 422,
                    'gaps' => $use_tools ? $gap_tool->gaps() : [],
                    'withheld' => $use_tools ? $context_tool->withheld() : []]);
            }
            $gaps = $use_tools ? $gap_tool->gaps() : [];

            return new \WP_REST_Response([
                'gaps' => [
                    'reported' => $gaps,
                    'unknown_blocks' => $use_tools ? $context_tool->unknown() : [],
                    'has_gaps' => [] !== $gaps || ($use_tools && [] !== $context_tool->unknown()),
                ],
                'context' => $use_tools ? [
                    'mode' => 'tools', 'budget' => $budget->report(),
                    'served' => $context_tool->served(), 'withheld' => $context_tool->withheld(),
                    'unknown' => $context_tool->unknown(),
                ] : null,
                'block_tree' => $block_tree,
                'api_response' => [
                    'model' => $api_response['model'],
                    'input_tokens' => $api_response['input_tokens'],
                    'output_tokens' => $api_response['output_tokens'],
                    // Surfaced so a caller can see the tool loop actually ran, and what the model
                    // could not express. A silent gap is the failure this reporting exists to stop.
                    'tool_turns' => $api_response['tool_turns'] ?? 0,
                    'cache_read_tokens' => $api_response['cache_read_tokens'] ?? 0,
                    'cache_write_tokens' => $api_response['cache_write_tokens'] ?? 0,
                ],
                'blocks_served' => $use_tools ? $context_tool->served() : [],
                'blocks_unknown' => $use_tools ? $context_tool->unknown() : [],
                'blocks_withheld' => $use_tools ? $context_tool->withheld() : [],
            ], 200);
        } catch (\RuntimeException $e) {
            $status = str_contains($e->getMessage(), 'rate limit') ? 429 : 500;
            $status = str_contains($e->getMessage(), 'API key') ? 401 : $status;

            return new \WP_Error('taipb_error', $e->getMessage(), ['status' => $status]);
        }
    }

    /**
     * POST /assemble — Convert a JSON block tree into valid block markup.
     * Step 3 of the multi-step pipeline: pure PHP, no LLM call.
     */
    public function handle_assemble(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $block_tree = $request->get_param('block_tree');
        $prompt = $request->get_param('prompt') ?? '';
        $post_id = $request->get_param('post_id');
        $post_type = $request->get_param('post_type') ?? 'page';

        if (empty($block_tree['blocks'])) {
            return new \WP_Error('taipb_empty_tree', 'Block tree must contain blocks.', ['status' => 400]);
        }

        try {
            $store = $this->handoff->manifest_store();
            $manifest = $store->get();

            StructureContract::assert_tree($block_tree, $manifest);
            // Assemble markup from block tree
            $assembler = new MarkupAssembler($manifest);
            $markup = $assembler->assemble($block_tree);

            // B2: the gate is mandatory whenever the SERVER holds a pending handoff covering this target. The decision derives from that
            // record and the actual tree/markup/content; developer_result and handoff_analysis are only evidence offered for it. Omitting or
            // nulling either cannot bypass a pending gate, and a caller's own analysis is only compared with the server's.
            $decision = $this->workflow->check((int) $post_id, ['tree_sha256' => HandoffWorkflow::tree_sha256($block_tree), 'markup_sha256' => HandoffWorkflow::markup_sha256($markup)],
                $request->get_param('developer_result'), $request->get_param('handoff_analysis'));
            if (!$decision['permitted']) {
                return new \WP_Error('taipb_developer_result_refused', 'Content application refused: ' . implode(' ', $decision['reasons']), ['status' => 409]);
            }

            // Validate the assembled markup
            $validator = new MarkupValidator($manifest, $this->handoff->schema_oracle());
            $validation = $validator->validate($markup);

            // Save to history if prompt is provided
            if (!empty($prompt)) {
                $this->save_assembly_history(
                    get_current_user_id(),
                    $prompt,
                    $markup,
                    $post_id,
                    $post_type,
                    $validation
                );
            }

            $response = [
                'markup' => $markup,
                'validation' => $validation,
                'generation' => $validation['valid'] ? GenerationReceipt::offer($post_id, $markup, 'structured', [
                    'design' => (array) ($request->get_param('decomposition') ?? []),
                    'gaps' => (array) ($request->get_param('gaps') ?? []),
                    'withheld' => (array) ($request->get_param('withheld') ?? []),
                ]) : null,
            ];

            // FG4 step 3. Validation says every field NAME is real; it says nothing about whether
            // the page resembles what was confirmed. Reported beside it, never folded into it: a
            // page can be perfectly valid and have dropped half the copy, and collapsing the two
            // would hide exactly that. Only when the caller still has the plan to compare against.
            $decomposition = $request->get_param('decomposition');

            if (is_array($decomposition) && !empty($decomposition['sections'])) {
                $response['fidelity'] = FidelityReport::compare($decomposition, $block_tree, $manifest);
            }

            return new \WP_REST_Response($response, 200);
        } catch (\Throwable $e) {
            return new \WP_Error('taipb_assemble_error', $e->getMessage(), ['status' => 500]);
        }
    }

    /**
     * Parse a JSON block tree from LLM output, stripping markdown fences.
     */
    private function parse_block_tree(string $raw): array
    {
        // Extraction moved to LlmJson: this used to strip a fence only when it was the very first
        // thing in the reply, so one sentence of preamble produced "the LLM returned an invalid
        // block tree" for a tree that was entirely valid.
        $parsed = LlmJson::decode($raw);

        if (!is_array($parsed)) {
            return ['blocks' => []];
        }

        // Support both {"blocks": [...]} and bare [...]
        if (isset($parsed['blocks'])) {
            return $parsed;
        }

        if (isset($parsed[0])) {
            return ['blocks' => $parsed];
        }

        return ['blocks' => []];
    }

    /**
     * Save an assembly result to the history table.
     */
    private function save_assembly_history(int $user_id, string $prompt, string $markup, ?int $post_id, string $post_type, array $validation): void
    {
        global $wpdb;
        $table_name = $wpdb->prefix . 'taipb_history';

        $wpdb->insert($table_name, [
            'user_id' => $user_id,
            'prompt' => $prompt,
            'generated_markup' => $markup,
            'post_id' => $post_id,
            'post_type' => $post_type,
            'model' => 'assembled',
            'input_tokens' => 0,
            'output_tokens' => 0,
            'validation_result' => wp_json_encode($validation),
            'created_at' => current_time('mysql', true),
        ], [
            '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%s',
        ]);
    }

    /**
     * POST /generate-context — Analyze site content and generate custom system prompt text.
     */
    public function handle_generate_context(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $post_types = $request->get_param('post_types');
        if (empty($post_types)) {
            return new \WP_Error('taipb_no_post_types', 'Select at least one post type.', ['status' => 400]);
        }

        // Sanitize post type names
        $post_types = array_map('sanitize_key', $post_types);

        // Fetch sample content from each post type
        $samples = [];
        foreach ($post_types as $pt) {
            $pt_object = get_post_type_object($pt);
            if (!$pt_object || !$pt_object->public) {
                continue;
            }

            $posts = get_posts([
                'post_type' => $pt,
                'post_status' => 'publish',
                'posts_per_page' => 5,
                'orderby' => 'date',
                'order' => 'DESC',
            ]);

            foreach ($posts as $post) {
                $content = wp_strip_all_tags(strip_shortcodes($post->post_content));
                if (strlen($content) > 500) {
                    $content = substr($content, 0, 500) . '...';
                }

                $samples[] = [
                    'type' => $pt_object->labels->singular_name,
                    'title' => $post->post_title,
                    'content' => $content,
                ];
            }
        }

        if (empty($samples)) {
            return new \WP_Error(
                'taipb_no_content',
                'No published content found in the selected post types.',
                ['status' => 404]
            );
        }

        // Build the user prompt with content samples and manifest context
        $store = Plugin::get_manifest_store();
        $manifest = $store->get();

        $user_prompt = "## SITE CONTENT SAMPLES\n\n";
        foreach ($samples as $sample) {
            $user_prompt .= "### {$sample['type']}: {$sample['title']}\n{$sample['content']}\n\n";
        }

        // Add available blocks and patterns
        $user_prompt .= "## AVAILABLE BLOCKS\n";
        foreach ($manifest['blocks'] ?? [] as $name => $block) {
            $user_prompt .= "- {$block['title']} ({$name})\n";
        }

        $user_prompt .= "\n## AVAILABLE PATTERNS\n";
        foreach ($manifest['patterns'] ?? [] as $pattern) {
            $user_prompt .= "- {$pattern['title']}\n";
        }
        foreach ($manifest['layouts'] ?? [] as $layout) {
            $user_prompt .= "- {$layout['name']} ({$layout['type']})\n";
        }

        $system = <<<'PROMPT'
You are a site analyst. Given sample content from a WordPress site and its available blocks/patterns, generate concise site-specific instructions for an AI layout generator.

Your output should include:
- A brief description of the site's purpose and target audience (inferred from content)
- Brand/product names and their accurate descriptions (extracted from content — do not invent)
- Tone and style guidelines (inferred from content voice)
- When the user prompt mentions specific products or brands found in the content, instruct the generator to prefer blocks and patterns whose name or title contains those terms
- Content rules (heading hierarchy, CTA language, any conventions observed)

Output plain text instructions (not JSON, not markdown fences). Write in imperative form suitable for appending to an AI system prompt.
Keep it under 500 words. Be specific and factual — only reference products, names, and features that actually appear in the content samples.
PROMPT;

        // Use cheap model first, same pattern as PromptDecomposer
        $settings = Plugin::get_settings();
        $has_anthropic = defined('TAIPB_API_KEY') || !empty($settings['api_key']);
        $has_openai = defined('TAIPB_OPENAI_API_KEY') || !empty($settings['openai_api_key']);

        $clients = [];
        if ($has_anthropic) {
            $clients[] = new ClaudeClient('claude-haiku-4-5-20251001');
        }
        if ($has_openai) {
            $clients[] = new OpenAIClient('gpt-4o-mini');
        }
        $clients[] = LLMClientFactory::create();

        $last_error = null;
        foreach ($clients as $client) {
            try {
                $response = $client->generate($system, $user_prompt);
                return new \WP_REST_Response([
                    'context' => $response['content'],
                ], 200);
            } catch (\Throwable $e) {
                $last_error = $e;
                continue;
            }
        }

        $message = 'Failed to generate context: ' . ($last_error?->getMessage() ?? 'no LLM clients available');
        $status = 500;
        if ($last_error && str_contains($last_error->getMessage(), 'API key')) {
            $status = 401;
        } elseif ($last_error && str_contains($last_error->getMessage(), 'credit balance')) {
            $status = 402;
        }

        return new \WP_Error('taipb_context_error', $message, ['status' => $status]);
    }

    /**
     * POST /generate-pattern-notes — Analyze a pattern's content and generate usage notes.
     */
    public function handle_generate_pattern_notes(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $post_id = $request->get_param('post_id');
        $post = get_post($post_id);

        if (!$post || $post->post_type !== 'wp_block') {
            return new \WP_Error('taipb_invalid_pattern', 'Pattern not found.', ['status' => 404]);
        }

        $content = $post->post_content;
        if (empty(trim($content))) {
            return new \WP_Error('taipb_empty_pattern', 'This pattern has no content to analyze.', ['status' => 400]);
        }

        // Extract block names and meaningful data from pattern markup
        $block_summary = [];
        preg_match_all(
            '/<!-- wp:(acf\/[a-z0-9-]+|[a-z0-9-]+\/[a-z0-9-]+|[a-z0-9-]+) (?:\{(.*?)\} )?(?:\/)?-->/s',
            $content,
            $matches,
            PREG_SET_ORDER
        );

        foreach ($matches as $match) {
            $block_name = $match[1];
            $json_data = isset($match[2]) ? json_decode('{' . $match[2] . '}', true) : null;
            if (!$json_data) {
                $json_data = isset($match[2]) ? json_decode($match[2], true) : null;
            }

            $entry = $block_name;
            if ($json_data) {
                $data = $json_data['data'] ?? $json_data;
                $meaningful = [];
                foreach ($data as $key => $value) {
                    if (str_starts_with($key, '_') || $value === '' || $value === null) {
                        continue;
                    }
                    if (in_array($key, ['mode', 'alignText', 'alignContent', 'name'], true)) {
                        continue;
                    }
                    if (is_string($value) && strlen($value) > 80) {
                        $value = substr($value, 0, 77) . '...';
                    }
                    if (!is_array($value)) {
                        $meaningful[$key] = $value;
                    }
                }
                if (!empty($meaningful)) {
                    $pairs = [];
                    foreach (array_slice($meaningful, 0, 5) as $k => $v) {
                        $pairs[] = "{$k}: {$v}";
                    }
                    $entry .= ' (' . implode(', ', $pairs) . ')';
                }
            }
            $block_summary[] = $entry;
        }

        // Also extract any visible text content
        $text_content = wp_strip_all_tags(do_blocks($content));
        if (strlen($text_content) > 500) {
            $text_content = substr($text_content, 0, 500) . '...';
        }

        // Get categories
        $categories = [];
        $terms = get_the_terms($post_id, 'wp_pattern_category');
        if ($terms && !is_wp_error($terms)) {
            $categories = wp_list_pluck($terms, 'name');
        }

        $user_prompt = "Pattern: {$post->post_title}\n";
        if (!empty($categories)) {
            $user_prompt .= "Categories: " . implode(', ', $categories) . "\n";
        }
        $user_prompt .= "\nBlocks used:\n- " . implode("\n- ", $block_summary) . "\n";
        if (!empty(trim($text_content))) {
            $user_prompt .= "\nVisible text content:\n{$text_content}\n";
        }

        $system = <<<'PROMPT'
You are a WordPress pattern analyst. Given information about a Gutenberg block pattern (its name, categories, blocks used, and visible text content), generate concise usage notes for an AI layout generator.

Your output should describe:
- What this pattern is designed for (e.g., "Hero section for product landing pages")
- When to use it (e.g., "Use at the top of marketing pages when a full-width hero with CTA is needed")
- Any important structural notes (e.g., "Contains a 3-column card grid — best for exactly 3 items")
- Content expectations (e.g., "Expects a headline, subheadline, and call-to-action button text")

Output 2-4 sentences of plain text instructions. Be specific and practical. Write in imperative form.
Do not describe the blocks themselves — focus on when and how to use this pattern as a whole.
PROMPT;

        // Use cheap model first
        $settings = Plugin::get_settings();
        $has_anthropic = defined('TAIPB_API_KEY') || !empty($settings['api_key']);
        $has_openai = defined('TAIPB_OPENAI_API_KEY') || !empty($settings['openai_api_key']);

        $clients = [];
        if ($has_anthropic) {
            $clients[] = new ClaudeClient('claude-haiku-4-5-20251001');
        }
        if ($has_openai) {
            $clients[] = new OpenAIClient('gpt-4o-mini');
        }
        $clients[] = LLMClientFactory::create();

        $last_error = null;
        foreach ($clients as $client) {
            try {
                $response = $client->generate($system, $user_prompt);
                return new \WP_REST_Response([
                    'notes' => trim($response['content']),
                ], 200);
            } catch (\Throwable $e) {
                $last_error = $e;
                continue;
            }
        }

        return new \WP_Error(
            'taipb_generate_notes_error',
            'Failed to generate notes: ' . ($last_error?->getMessage() ?? 'no LLM clients available'),
            ['status' => 500]
        );
    }

    /**
     * Permission: can edit posts.
     */
    public function can_edit(\WP_REST_Request $request): bool
    {
        return current_user_can('edit_posts');
    }

    /**
     * Permission: may actually put a file in the media library.
     *
     * NOT the same as `can_edit`, and the difference is a real role rather than a hypothetical one:
     * a **Contributor has `edit_posts` and not `upload_files`**, so it reaches every other route
     * here and must not be able to cause an upload. Checked separately because importing Figma
     * assets writes files to the site, which is the one thing this plugin does that is not confined
     * to post content.
     *
     * No application password or token is involved: the import runs inside WordPress in the same
     * process as the request, calling `wp_upload_bits()` directly, so the capability IS the
     * authorisation.
     */
    public function can_upload(\WP_REST_Request $request): bool
    {
        return current_user_can('upload_files');
    }

    /**
     * Permission: can manage options (admin).
     */
    public function can_manage(\WP_REST_Request $request): bool
    {
        return current_user_can('manage_options');
    }
}
