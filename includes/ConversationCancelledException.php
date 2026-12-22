<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

final class ConversationCancelledException extends \RuntimeException
{
    /** @param list<array<string,mixed>> $calls Provider calls already made (and billed) before the cancellation. */
    public function __construct(string $message = 'Conversation cancelled.', public readonly array $calls = [])
    {
        parent::__construct($message);
    }
}
