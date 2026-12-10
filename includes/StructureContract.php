<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

final class StructureContract
{
    public static function markup_blocks(string $markup): array
    {
        if (strlen($markup) > 524288) {
            throw new \RuntimeException('Markup exceeds the 512 KiB verification bound. Select a smaller region.');
        }
        preg_match_all('/<!--\s+(\/?)wp:((?:[a-z0-9_-]+\/)?[a-z0-9_-]+).*?-->/s', $markup, $comments, PREG_SET_ORDER);
        $stack = new \SplStack();
        $count = 0;
        foreach ($comments as $comment) {
            if ('/' === $comment[1]) {
                if ($stack->isEmpty() || $stack->pop() !== $comment[2]) {
                    throw new \RuntimeException('Unbalanced block markup cannot be enrolled.');
                }
            } else {
                ++$count;
                if (!str_ends_with(trim($comment[0]), '/-->')) { $stack->push($comment[2]); }
            }
            if ($stack->count() > 24 || $count > 400) {
                throw new \RuntimeException('Markup exceeds the 24-level or 400-block verification bound.');
            }
        }
        if (!$stack->isEmpty()) {
            throw new \RuntimeException('Unclosed block markup cannot be enrolled.');
        }
        $names = [];
        $walk = static function (array $blocks) use (&$walk, &$names): void {
            foreach ($blocks as $block) {
                if (!empty($block['blockName'])) { $names[] = $block['blockName']; }
                $walk((array) ($block['innerBlocks'] ?? []));
            }
        };
        $walk(parse_blocks($markup));
        return array_values(array_unique($names));
    }

    public static function assert_tree(array $tree, array $manifest, ?array $served = null): void
    {
        if (!isset($tree['blocks']) || !is_array($tree['blocks']) || !array_is_list($tree['blocks']) || [] === $tree['blocks']) {
            throw new \RuntimeException('Structure must contain a non-empty blocks list.');
        }
        $count = 0;
        $visit = static function (array $nodes, int $depth) use (&$visit, &$count, $manifest, $served): void {
            if ($depth > 24 || !array_is_list($nodes)) {
                throw new \RuntimeException('Invalid structure depth or child list.');
            }
            foreach ($nodes as $node) {
                if (++$count > 400 || !is_array($node) || !is_string($node['block'] ?? null)
                    || !isset($manifest['blocks'][$node['block']])) {
                    throw new \RuntimeException('Structure uses an unknown block or exceeds 400 nodes.');
                }
                $name = $node['block'];
                if (null !== $served && !in_array($name, $served, true)) {
                    throw new \RuntimeException('Structure uses a block whose context was not admitted: ' . esc_html($name));
                }
                if (isset($node['data']) && !is_array($node['data'])) {
                    throw new \RuntimeException('Block data must be an object.');
                }
                foreach (array_keys($node['data'] ?? []) as $field) {
                    if (null === RepeaterRows::field_key_for((string) $field, $manifest['blocks'][$name]['field_key_map'] ?? [], $manifest['blocks'][$name]['field_type_map'] ?? []) || str_starts_with((string) $field, '_')) {
                        throw new \RuntimeException('Unknown field or raw ACF key in structure: ' . esc_html((string) $field));
                    }
                }
                foreach (['children', 'inner_blocks'] as $key) {
                    if (isset($node[$key])) {
                        if (!is_array($node[$key])) {
                            throw new \RuntimeException('Child blocks must be lists.');
                        }
                        $visit($node[$key], $depth + 1);
                    }
                }
            }
        };
        $visit($tree['blocks'], 0);
    }
}
