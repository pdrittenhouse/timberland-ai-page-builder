<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/** A turn failed AFTER the provider answered: the calls were billed and the references' text was sent, so the caller still records both. */
final class BilledTurnException extends \RuntimeException
{
    /** @param list<array<string,mixed>> $calls */
    public function __construct(\Throwable $previous, public readonly string $model, public readonly array $calls)
    {
        parent::__construct($previous->getMessage(), 0, $previous);
    }
}
