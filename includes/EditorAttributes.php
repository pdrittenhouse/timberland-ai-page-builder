<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Match ACF's registered alignment supports before Gutenberg serializes a receipt. */
final class EditorAttributes
{
    public static function normalize(array $attributes, array $definition): array
    {
        // Old/offline catalogues may not carry supports. They cannot establish an exclusion.
        if (!isset($definition['supports']) || !is_array($definition['supports'])) { return $attributes; }
        foreach (['alignText' => 'left', 'alignContent' => 'top'] as $name => $default) {
            if (!array_key_exists($name, $attributes) || in_array($name, $definition['supports'], true)) { continue; }
            if ($attributes[$name] !== $default) {
                throw new \RuntimeException('Unsupported explicit editor alignment. Use a registered field or supported block.');
            }
            // Inert default scaffolding is omitted exactly as Gutenberg omits it. Meaningful
            // explicit values fail above rather than disappearing during a successful save.
            unset($attributes[$name]);
        }
        return $attributes;
    }
}
