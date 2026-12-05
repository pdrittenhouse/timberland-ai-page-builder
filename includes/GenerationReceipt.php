<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** One enrollment path for direct, structured, and future selected-edit output. */
final class GenerationReceipt
{
    private const PENDING = '_taipb_pending_generation';
    public const STATE = '_taipb_generation_state';

    public static function offer(?int $post_id, string $markup, string $path, array $state = []): array
    {
        if (!in_array($path, ['direct', 'structured', 'targeted-edit'], true) || '' === trim($markup)) {
            throw new \RuntimeException('Cannot enroll an empty or unknown generation.');
        }
        if ($post_id && !current_user_can('edit_post', $post_id)) {
            throw new \RuntimeException('Cannot target this post.');
        }
        // Every plugin generation path enrolls through here: a pending development handoff for this target (server state) must have approved this markup.
        HandoffWorkflow::current()->assert_offer($post_id, $markup);
        StructureContract::markup_blocks($markup);
        $blocks = self::canonical(parse_blocks($markup));
        if ([] === $blocks) {
            throw new \RuntimeException('Generated output contains no blocks.');
        }
        $id = bin2hex(random_bytes(24));
        set_transient('taipb_generation_' . $id, [
            'post_id' => $post_id, 'user_id' => get_current_user_id(), 'blocks' => $blocks,
            'path' => $path, 'state' => $state,
        ], 3600);
        if ($post_id) {
            $pending = (array) get_post_meta($post_id, self::PENDING, true);
            $pending[] = $id;
            update_post_meta($post_id, self::PENDING, array_slice(array_filter($pending, 'is_string'), -10));
        }
        return ['id' => $id, 'state' => 'awaiting-save', 'expires_in' => 3600];
    }

    /** Real save hook. Generation alone never makes a post checked or verification-pending. */
    public static function on_save(int $id): void
    {
        foreach ((array) get_post_meta($id, self::PENDING, true) as $receipt) {
            if (is_string($receipt)) {
                self::apply($id, $receipt);
            }
        }
    }

    public static function apply(int $id, string $receipt): bool
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $receipt) || !current_user_can('edit_post', $id)) {
            return false;
        }
        $enrolled = get_post_meta($id, self::STATE, true);
        if (is_array($enrolled) && ($enrolled['receipt'] ?? '') === $receipt && ($enrolled['user_id'] ?? null) === get_current_user_id()) {
            return true;
        }
        $row = get_transient('taipb_generation_' . $receipt);
        if (!is_array($row) || $row['user_id'] !== get_current_user_id()
            || ($row['post_id'] && $row['post_id'] !== $id)) {
            return false;
        }
        $post = get_post($id);
        try { StructureContract::markup_blocks($post ? $post->post_content : ''); } catch (\RuntimeException $e) { return false; }
        if (!$post || !self::contains(self::canonical(parse_blocks($post->post_content)), $row['blocks'])) {
            return false;
        }
        // Consume first. A repeated acknowledgement cannot enroll or overwrite state again.
        if (!delete_transient('taipb_generation_' . $receipt)) {
            return false;
        }
        CheckQueue::mark_generated($id);
        update_post_meta($id, self::STATE, ['path' => $row['path'], 'state' => $row['state'], 'receipt' => $receipt, 'user_id' => $row['user_id']]);
        return true;
    }

    private static function contains(array $haystack, array $needle): bool
    {
        if ([] === $needle) {
            return false;
        }
        for ($i = 0; $i <= count($haystack) - count($needle); ++$i) {
            if (array_slice($haystack, $i, count($needle)) === $needle) {
                return true;
            }
        }
        foreach ($haystack as $block) {
            if (self::contains($block['innerBlocks'] ?? [], $needle)) {
                return true;
            }
        }
        return false;
    }

    private static function canonical(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (empty($block['blockName'])) {
                continue;
            }
            $attrs = self::sort((array) ($block['attrs'] ?? []));
            $out[] = [
                'blockName' => $block['blockName'], 'attrs' => $attrs,
                'innerHTML' => trim($block['innerHTML'] ?? ''),
                'innerBlocks' => self::canonical($block['innerBlocks'] ?? []),
            ];
        }
        return $out;
    }

    private static function sort(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = self::sort($item);
            }
        }
        return $value;
    }
}
