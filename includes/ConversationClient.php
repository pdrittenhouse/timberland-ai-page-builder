<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Bounded multi-turn text conversation, separate from the one-shot LLMClientInterface.
 *
 * Image input stays on LLMClientInterface::generate_with_image(): a conversation history is text
 * only, so replaying an image on every turn would make each call's cost grow with the turn count.
 */
interface ConversationClient
{
    /**
     * @param list<array{role: string, content: string}> $messages Alternating user/assistant text, starting and ending with user.
     * @param list<array{name: string, description: string, input_schema: array<string, mixed>, read_only: bool}> $tools Each must declare read_only => true.
     * @param (callable(string, array<string, mixed>): string)|null $dispatch Required when $tools is non-empty.
     * @param (callable(): bool)|null $should_cancel Polled before every provider call and every tool dispatch.
     * @param array<string, int> $limits Overrides for ConversationValidator::DEFAULT_LIMITS.
     * @return array{content: string, model: string, stop_reason: string, tool_turns: int, calls: list<array{input_tokens: int|null, output_tokens: int|null, cache_read_tokens: int|null, cache_write_tokens: int|null}>} One `calls` entry per provider call; null means the provider did not report the figure.
     * @throws \InvalidArgumentException Malformed history or tools.
     * @throws \LengthException A limit was exceeded.
     * @throws ConversationCancelledException
     */
    public function converse(
        string $system_prompt,
        array $messages,
        array $tools = [],
        ?callable $dispatch = null,
        ?callable $should_cancel = null,
        array $limits = []
    ): array;
}
