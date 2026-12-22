<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

final class ConversationCancelledException extends \RuntimeException
{
    public function __construct(string $message = 'Conversation cancelled.')
    {
        parent::__construct($message);
    }
}
