<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/** Text turn for trusted callers. No model-controlled tool can save a page. */
final class ConversationTurn
{
    /** @return array{proposal:DraftProposal,model:string,calls:array} */
    public static function propose(
        ConversationClient $client,
        int $target,
        string $title,
        array $history,
        array $references = [],
        ?callable $cancel = null
    ): array {
        $context = DraftProposal::context($target);
        $history = ConversationValidator::messages($history, ConversationValidator::DEFAULT_LIMITS);
        $limiter = new RateLimiter();
        if (!$limiter->check($context['user'])['allowed']) {
            throw new \RuntimeException('Conversation rate limit reached.');
        }
        $manifest = Plugin::get_manifest_store()->get();
        $prompt = new PromptBuilder($manifest, Plugin::get_schema_oracle());
        $system = $prompt->build_for_tools('page', (new CuratedContext())->selection_index());
        $budget = new PromptBudget(['post_type' => 'page', 'prompt' => end($history)['content']]);
        $budget->charge('system prompt', $system);
        $tool = new BlockContextTool($manifest, $budget, $prompt);
        ConversationValidator::assert_not_cancelled($cancel);
        $limiter->record($context['user']);
        $answer = $client->converse($system, $history, [
            ['read_only' => true] + $tool->definition(),
        ], [$tool, 'dispatch'], $cancel);
        if ($answer['stop_reason'] !== 'end_turn') {
            throw new \RuntimeException('Incomplete response. No proposal was prepared.');
        }
        return [
            'proposal' => DraftProposal::inspect($context, $title, $answer['content'], $references),
            'model' => $answer['model'],
            'calls' => $answer['calls'],
        ];
    }
}
