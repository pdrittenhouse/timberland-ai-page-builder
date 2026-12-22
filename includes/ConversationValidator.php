<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Input bounds for ConversationClient. Everything is checked before the first provider call, so
 * an oversized history fails locally and for free rather than as a provider error.
 */
final class ConversationValidator
{
    private const MAX_TOOL_RESULT_BYTES = 16384;

    /** `max_tool_turns` is a stop, not an error: past it the loop asks for a final answer. */
    public const DEFAULT_LIMITS = [
        'max_messages' => 40,
        'max_message_chars' => 20000,
        'max_total_chars' => 100000,
        'max_tools' => 8,
        'max_tool_turns' => 4,
    ];

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, int>
     */
    public static function limits(array $overrides = []): array
    {
        $unknown = array_diff_key($overrides, self::DEFAULT_LIMITS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException('Unknown limit.');
        }

        $limits = array_merge(self::DEFAULT_LIMITS, $overrides);
        foreach ($limits as $name => $value) {
            if (!is_int($value) || $value < 1 || $value > self::DEFAULT_LIMITS[$name]) {
                throw new \InvalidArgumentException('Invalid or excessive limit.');
            }
        }

        return $limits;
    }

    /**
     * @param array<int|string, mixed> $messages
     * @param array<string, int> $limits
     * @return list<array{role: string, content: string}>
     */
    public static function messages(array $messages, array $limits): array
    {
        $count = count($messages);
        if ($count === 0 || !array_is_list($messages)) {
            throw new \InvalidArgumentException('Messages must be a non-empty list.');
        }
        if ($count > $limits['max_messages']) {
            throw new \LengthException('Too many messages.');
        }

        $total = 0;
        $out = [];
        foreach ($messages as $i => $message) {
            $role = $i % 2 === 0 ? 'user' : 'assistant';
            $content = is_array($message) ? ($message['content'] ?? null) : null;
            if (!is_array($message) || ($message['role'] ?? null) !== $role || !is_string($content) || trim($content) === '') {
                throw new \InvalidArgumentException('Expected alternating, nonempty user and assistant messages.');
            }

            $length = mb_strlen($content);
            $total += $length;
            if ($length > $limits['max_message_chars']) {
                throw new \LengthException('Message exceeds character limit.');
            }
            if ($total > $limits['max_total_chars']) {
                throw new \LengthException('History exceeds character limit.');
            }

            $out[] = ['role' => $role, 'content' => $content];
        }

        if ($count % 2 === 0) {
            throw new \InvalidArgumentException('Conversation must end with a user message.');
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- size check only, never output; keeps this pure-logic validator free of WordPress so the unit suite runs without it (same reasoning as MarkupValidator).
        if (strlen(json_encode(['messages' => $out], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > ConversationStore::MAX_BYTES) {
            throw new \LengthException('Conversation exceeds storage limit.');
        }
        return $out;
    }

    /**
     * @param array<int, mixed> $tools
     * @param array<string, int> $limits
     * @return list<array<string, mixed>>
     */
    public static function tools(array $tools, ?callable $dispatch, array $limits): array
    {
        if ($tools === []) {
            return [];
        }
        if ($dispatch === null) {
            throw new \InvalidArgumentException('Tools require a dispatch callable.');
        }
        if (count($tools) > $limits['max_tools']) {
            throw new \LengthException('Too many tools.');
        }
        foreach ($tools as $tool) {
            if (!is_array($tool) || !is_string($tool['name'] ?? null) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $tool['name'])
                || !is_string($tool['description'] ?? null) || !is_array($tool['input_schema'] ?? null)
                || ($tool['read_only'] ?? false) !== true) {
                throw new \InvalidArgumentException('Each tool needs a name and must declare read_only => true.');
            }
        }

        return array_values($tools);
    }

    /** Only server-defined read-only handlers belong here. Each handler validates its own argument schema. */
    public static function dispatcher(array $tools, ?callable $dispatch): callable
    {
        $names = array_column($tools, 'name');
        $remaining = 32;
        return static function (string $name, array $input) use ($names, $dispatch, &$remaining): string {
            if (!$dispatch || !in_array($name, $names, true) || --$remaining < 0) {
                throw new \RuntimeException('Tool unavailable or dispatch budget exhausted.');
            }
            $result = $dispatch($name, $input);
            if (!is_string($result)) {
                throw new \LengthException('Invalid tool result.');
            }
            if (strlen($result) > self::MAX_TOOL_RESULT_BYTES) {
                // A paid provider call is already in flight. Tell the model to ask for less instead of ending the turn.
                return 'UNAVAILABLE: the result was too large to return. Nothing was served. Request fewer blocks or fields per call.';
            }
            return $result;
        };
    }

    public static function assert_not_cancelled(?callable $should_cancel): void
    {
        if ($should_cancel !== null && $should_cancel()) {
            throw new ConversationCancelledException();
        }
    }
}
