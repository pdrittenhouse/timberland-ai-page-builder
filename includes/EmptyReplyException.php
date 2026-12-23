<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/** The provider finished a billed turn without any text. The calls are kept so the usage is still recorded. */
final class EmptyReplyException extends \RuntimeException
{
    /**
     * @param list<array<string,mixed>> $calls Provider calls already made (and billed).
     * @param list<string> $blocks Types of the content blocks of the final provider message (no content), for diagnosis.
     */
    public function __construct(public readonly string $model, public readonly array $calls, public readonly string $stopReason = '', public readonly array $blocks = [])
    {
        parent::__construct('The model returned no answer.');
    }
}
