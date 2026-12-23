<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/** The framework's provenance rule and block walker when it is loaded, with a plain fallback when it is not. One rule, not a second copy. */
final class BlockPatternIndexBridge
{
    /** @param array<string,mixed> $pattern */
    public static function provenance(array $pattern): string
    {
        if (class_exists('\Timberland\Framework\BlockPatternIndex')) {
            return \Timberland\Framework\BlockPatternIndex::provenance($pattern);
        }
        return ($pattern['source'] ?? '') === '' ? 'registered' : (string) $pattern['source'];
    }

    /** @return list<string> */
    public static function blocksIn(string $content): array
    {
        if (class_exists('\Timberland\Framework\BlockPatternIndex')) {
            return array_values(\Timberland\Framework\BlockPatternIndex::blocks_in($content));
        }
        $names = [];
        $walk = static function (array $blocks) use (&$walk, &$names): void {
            foreach ($blocks as $block) {
                $name = $block['blockName'] ?? null;
                if ($name && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
                if (!empty($block['innerBlocks'])) {
                    $walk($block['innerBlocks']);
                }
            }
        };
        $walk(parse_blocks($content));
        return $names;
    }
}
