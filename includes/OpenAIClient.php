<?php

namespace TimberlandAIPageBuilder;

use OpenAI;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Wraps the OpenAI PHP SDK for ChatGPT API calls.
 */
class OpenAIClient implements LLMClientInterface, ConversationClient
{
    private \OpenAI\Client $client;
    private string $model;
    private int $max_tokens;

    public function __construct(?string $model_override = null)
    {
        $settings = Plugin::get_settings();

        $api_key = defined('TAIPB_OPENAI_API_KEY')
            ? TAIPB_OPENAI_API_KEY
            : ($settings['openai_api_key'] ?? '');

        if (empty($api_key)) {
            throw new \RuntimeException('OpenAI API key is not configured.');
        }

        $this->client = OpenAI::client($api_key);
        $this->model = $model_override ?? 'gpt-4o';
        $this->max_tokens = (int) ($settings['max_tokens'] ?? 8192);
    }

    /**
     * Send a generation request to the OpenAI Chat Completions API.
     *
     * @return array{content: string, input_tokens: int, output_tokens: int, model: string, stop_reason: string}
     */
    public function generate(string $system_prompt, string $user_prompt): array
    {
        $prev_timeout = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', '600');

        try {
            $response = $this->client->chat()->create([
                'model' => $this->model,
                'max_tokens' => $this->max_tokens,
                'messages' => [
                    ['role' => 'system', 'content' => $system_prompt],
                    ['role' => 'user', 'content' => $user_prompt],
                ],
            ]);

            $content = $response->choices[0]->message->content ?? '';

            // Normalize stop reason to Claude convention
            $finish_reason = $response->choices[0]->finishReason ?? 'stop';
            $stop_reason = match ($finish_reason) {
                'stop' => 'end_turn',
                'length' => 'max_tokens',
                default => $finish_reason,
            };

            return [
                'content' => $content,
                'input_tokens' => $response->usage->promptTokens ?? 0,
                'output_tokens' => $response->usage->completionTokens ?? 0,
                'model' => $response->model,
                'stop_reason' => $stop_reason,
            ];
        } catch (\OpenAI\Exceptions\ErrorException $e) {
            // Redacted because this is the exact path that printed an API key in clear text:
            // a 404 body echoed back the value sent as the model name, and the message was
            // raised verbatim. Provider error text is untrusted output, not a diagnostic.
            throw new \RuntimeException('OpenAI API error: ' . Redact::credentials($e->getMessage()));
        } catch (\OpenAI\Exceptions\TransporterException $e) {
            throw new \RuntimeException('OpenAI connection error: ' . Redact::credentials($e->getMessage()));
        } finally {
            ini_set('default_socket_timeout', $prev_timeout ?: '60');
        }
    }

    /**
     * Run the tool loop against the Chat Completions API.
     *
     * The shape differs from Anthropic's in every detail -- `tools` wrap the schema in a
     * `function` envelope, the model answers with `tool_calls` carrying a JSON STRING of
     * arguments rather than a decoded object, and each result goes back as its own
     * `role: tool` message instead of content blocks inside one user turn. Keeping that
     * divergence inside the client is the entire reason `LLMClientInterface` takes a
     * provider-neutral tool array and a dispatcher.
     *
     * No `cache_control` here: OpenAI caches long prefixes automatically, so the cached-prefix
     * saving arrives without being asked for. The reported cache figure comes from
     * `cachedTokens` when the SDK exposes it, and 0 otherwise -- a 0 means "not reported",
     * not "no caching happened".
     *
     * @param array<int, array{name: string, description: string, input_schema: array<string, mixed>}> $tools
     * @param callable(string, array<string, mixed>): string $dispatch
     */
    public function generate_with_tools(
        string $system_prompt,
        string $user_prompt,
        array $tools,
        callable $dispatch,
        int $max_tool_turns = 4
    ): array {
        $result = $this->run_tool_loop(
            $system_prompt,
            [['role' => 'user', 'content' => $user_prompt]],
            $tools,
            $dispatch,
            $max_tool_turns,
            null
        );
        unset($result['calls']);

        return $result;
    }

    /**
     * Bounded multi-turn conversation. Input is validated before any provider call; limits and
     * overflow errors are defined by ConversationValidator.
     *
     * @inheritDoc
     */
    public function converse(
        string $system_prompt,
        array $messages,
        array $tools = [],
        ?callable $dispatch = null,
        ?callable $should_cancel = null,
        array $limits = []
    ): array {
        $limits = ConversationValidator::limits($limits);
        $history = ConversationValidator::messages($messages, $limits);
        $tools = ConversationValidator::tools($tools, $dispatch, $limits);

        $result = $this->run_tool_loop(
            $system_prompt,
            $history,
            $tools,
            ConversationValidator::dispatcher($tools, $dispatch),
            $limits['max_tool_turns'],
            $should_cancel
        );

        ConversationValidator::assert_not_cancelled($should_cancel);
        return array_intersect_key($result, array_flip(['content', 'model', 'stop_reason', 'tool_turns', 'calls']));
    }

    /**
     * The tool loop over provider-native history, shared by generate_with_tools() and converse().
     * `$should_cancel` is polled before each provider call and each tool dispatch.
     *
     * @param list<array{role: string, content: string}> $messages Chat Completions user/assistant turns, without the system message.
     * @param array<int, array{name: string, description: string, input_schema: array<string, mixed>}> $tools
     * @param (callable(string, array<string, mixed>): string)|null $dispatch
     * @return array<string, mixed>
     */
    private function run_tool_loop(
        string $system_prompt,
        array $messages,
        array $tools,
        ?callable $dispatch,
        int $max_tool_turns,
        ?callable $should_cancel
    ): array {
        $api_tools = [];

        foreach ($tools as $tool) {
            $api_tools[] = [
                'type' => 'function',
                'function' => [
                    'name' => (string) $tool['name'],
                    'description' => (string) ($tool['description'] ?? ''),
                    'parameters' => $tool['input_schema'] ?? ['type' => 'object', 'properties' => []],
                ],
            ];
        }

        $messages = [['role' => 'system', 'content' => $system_prompt], ...$messages];

        $turns = 0;
        $input_tokens = 0;
        $output_tokens = 0;
        $cache_read = 0;
        $calls = [];
        $model = $this->model;

        $prev_timeout = ini_get('default_socket_timeout');
        ini_set('default_socket_timeout', '600');

        try {
            while (true) {
                ConversationValidator::assert_not_cancelled($should_cancel);
                $payload = [
                    'model' => $this->model,
                    'max_tokens' => $this->max_tokens,
                    'messages' => $messages,
                ];

                if ($turns < $max_tool_turns && $api_tools !== []) {
                    $payload['tools'] = $api_tools;
                }

                $response = $this->client->chat()->create($payload);

                // The SDK reports prompt tokens directly; a nullable completion count contributes
                // zero when unreported, rather than claiming an independently measured count.
                $input_tokens += $response->usage->promptTokens;
                $output_tokens += (int) $response->usage->completionTokens;
                $cache_read += (int)($response->usage->promptTokensDetails->cachedTokens??0);
                $calls[] = [
                    'input_tokens' => $response->usage->promptTokens,
                    'output_tokens' => $response->usage->completionTokens ?? null,
                    'cache_read_tokens' => $response->usage->promptTokensDetails->cachedTokens ?? null,
                    'cache_write_tokens' => 0, // OpenAI has no separate cache-write charge
                ];
                $model = $response->model;

                $message = $response->choices[0]->message ?? null;
                $tool_calls = $message->toolCalls ?? [];

                if ($tool_calls === []) {
                    $finish_reason = $response->choices[0]->finishReason ?? 'stop';

                    return [
                        'content' => $message->content ?? '',
                        'input_tokens' => $input_tokens,
                        'output_tokens' => $output_tokens,
                        'model' => $model,
                        'stop_reason' => match ($finish_reason) {
                            'stop' => 'end_turn',
                            'length' => 'max_tokens',
                            default => (string) $finish_reason,
                        },
                        'tool_turns' => $turns,
                        'cache_read_tokens' => $cache_read,
                        'cache_write_tokens' => 0,
                        'calls' => $calls,
                    ];
                }

                if ($turns >= $max_tool_turns || !$dispatch || !$tools) {
                    throw new \RuntimeException('Unexpected provider tool call.');
                }
                ++$turns;

                $assistant = ['role' => 'assistant', 'content' => $message->content ?? null, 'tool_calls' => []];

                foreach ($tool_calls as $call) {
                    $assistant['tool_calls'][] = [
                        'id' => $call->id,
                        'type' => 'function',
                        'function' => [
                            'name' => $call->function->name,
                            'arguments' => $call->function->arguments,
                        ],
                    ];
                }

                $messages[] = $assistant;

                foreach ($tool_calls as $call) {
                    ConversationValidator::assert_not_cancelled($should_cancel);
                    // Arguments arrive as a JSON string. A model that emits malformed JSON must
                    // get an answer it can correct, not an exception that ends the generation.
                    $decoded = json_decode((string) $call->function->arguments, true);

                    $result = is_array($decoded)
                        ? (string) $dispatch((string) $call->function->name, $decoded)
                        : 'Could not parse the arguments as JSON. Send a valid JSON object.';

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $call->id,
                        'content' => $result,
                    ];
                }
            }
        } catch (ConversationCancelledException $e) {
            // Billed calls must reach the caller's usage record even when the turn is abandoned.
            throw new ConversationCancelledException($e->getMessage(), $calls); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an internal message and token counts, never output.
        } catch (\OpenAI\Exceptions\ErrorException $e) {
            throw new \RuntimeException('OpenAI API error: ' . Redact::credentials($e->getMessage()));
        } catch (\OpenAI\Exceptions\TransporterException $e) {
            throw new \RuntimeException('OpenAI connection error: ' . Redact::credentials($e->getMessage()));
        } finally {
            ini_set('default_socket_timeout', $prev_timeout ?: '60');
        }
    }

    /**
     * FG1's reduced-fidelity path for OpenAI.
     *
     * **NOT VERIFIED. Written to the API documentation and never executed**, because this account
     * has no credits. `vision_is_verified()` returns false so callers can say so rather than
     * letting a first failure read as an opaque provider error -- which, on an unfunded account,
     * is also exactly what a billing problem looks like.
     *
     * @todo Exercise this against a funded account and finish it: confirm the content-part shape
     *       is still `image_url` with a data: URI for the configured model, check the token
     *       accounting fields come back where the text path expects them, and check whether this
     *       model wants `max_completion_tokens` instead of `max_tokens` -- this uses `max_tokens`
     *       only because the verified text path above does, not because it was confirmed for an
     *       image request. Then flip `vision_is_verified()`. Until that happens, treat Claude as
     *       the only image path.
     *
     * A data: URI rather than a remote URL on purpose: a remote URL would have OpenAI fetch a host
     * we name, which is the SSRF shape FG2 closed on the Figma side, moved to someone else's
     * network. The bytes stay here, where the capability checks are.
     *
     * @return array{content: string, input_tokens: int, output_tokens: int, model: string, stop_reason: string}
     */
    public function generate_with_image(
        string $system_prompt,
        string $user_prompt,
        string $image_base64,
        string $media_type
    ): array {
        try {
            $response = $this->client->chat()->create([
                'model' => $this->model,
                'max_tokens' => $this->max_tokens,
                'messages' => [
                    ['role' => 'system', 'content' => $system_prompt],
                    [
                        'role' => 'user',
                        'content' => [
                            [
                                'type' => 'image_url',
                                'image_url' => ['url' => 'data:' . $media_type . ';base64,' . $image_base64],
                            ],
                            ['type' => 'text', 'text' => $user_prompt],
                        ],
                    ],
                ],
            ]);
        } catch (\OpenAI\Exceptions\ErrorException $error) {
            // Provider text is untrusted output (see generate()): keep the meaning, never a credential.
            throw new \RuntimeException('OpenAI API error: ' . Redact::credentials($error->getMessage())); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted message, never printed unescaped by this plugin.
        } catch (\OpenAI\Exceptions\TransporterException $error) {
            throw new \RuntimeException('OpenAI connection error: ' . Redact::credentials($error->getMessage())); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- redacted message, never printed unescaped by this plugin.
        } catch (\Throwable $error) {
            throw new \RuntimeException('OpenAI image request failed.');
        }

        $choice = $response->choices[0] ?? null;

        // No `??` on usage or model: the SDK declares both non-nullable, so a fallback there would
        // be dead code that reads as defensive. `$choice` genuinely can be absent -- an empty
        // `choices` array is a real response shape -- so it is checked once, explicitly, rather
        // than with a nullsafe chain on both fields.
        return [
            'content' => null === $choice ? '' : (string) $choice->message->content,
            'input_tokens' => (int) $response->usage->promptTokens,
            'output_tokens' => (int) $response->usage->completionTokens,
            'model' => (string) $response->model,
            'stop_reason' => null === $choice ? '' : match((string)$choice->finishReason){'stop'=>'end_turn','length'=>'max_tokens',default=>(string)$choice->finishReason},
        ];
    }

    /**
     * False, and deliberately so -- see `generate_with_image()`.
     *
     * The code exists and may well work. What does not exist is any run of it, so nothing here can
     * distinguish a wiring bug from an unfunded account, and a caller that assumed otherwise would
     * send an operator to debug the wrong thing.
     */
    public function vision_is_verified(): bool
    {
        return false;
    }

    /**
     * Send a generation request with a retry that includes validation feedback.
     */
    public function generate_with_retry(string $system_prompt, string $user_prompt, array $validation_errors): array
    {
        $retry_prompt = $user_prompt . "\n\n"
            . "Your previous response had validation errors. Please fix these issues:\n"
            . implode("\n", array_map(fn($e) => "- {$e}", $validation_errors))
            . "\n\nOutput only the corrected block markup, nothing else.";

        return $this->generate($system_prompt, $retry_prompt);
    }
}
