<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Attachment identities -> resource URLs from real metadata and existing variants, never substrings. */
final class MediaIdentity
{
    public static function expectations(int $post_id): array
    {
        $state = get_post_meta($post_id, GenerationReceipt::STATE, true);
        $ids = [];
        $collect = static function (array $value) use (&$collect, &$ids): void {
            foreach ($value as $key => $item) {
                if ('image_ids' === $key && is_array($item)) {
                    foreach ($item as $id) {
                        if (is_numeric($id) && (int) $id > 0) { $ids[] = (int) $id; }
                    }
                } elseif (is_array($item)) { $collect($item); }
            }
        };
        $collect((array) ($state['state']['design'] ?? []));
        // If the plan has no imported IDs, use typed fields in the actual saved content.
        if ([] === $ids) {
            $manifest = Plugin::get_manifest_store()->get();
            $walk = static function (array $blocks) use (&$walk, &$ids, $manifest): void {
                foreach ($blocks as $block) {
                    $types = $manifest['blocks'][$block['blockName'] ?? '']['field_type_map'] ?? [];
                    foreach ((array) ($block['attrs']['data'] ?? []) as $field => $value) {
                        if ('image' === ($types[$field] ?? '')) {
                            $id = is_array($value) ? ($value['ID'] ?? $value['id'] ?? 0) : $value;
                            if (is_numeric($id) && (int) $id > 0) { $ids[] = (int) $id; }
                        }
                        if ('gallery' === ($types[$field] ?? '') && is_array($value)) {
                            foreach ($value as $id) { if (is_numeric($id) && (int) $id > 0) { $ids[] = (int) $id; } }
                        }
                    }
                    $walk((array) ($block['innerBlocks'] ?? []));
                }
            };
            $walk(parse_blocks((string) get_post_field('post_content', $post_id)));
        }
        $out = [];
        foreach ($ids as $index => $id) {
            $out[] = ['slot' => $index, 'attachment_id' => $id, 'candidates' => self::candidates($id)];
        }
        return $out;
    }

    public static function candidates(int $id): array
    {
        $urls = [];
        $metadata = wp_get_attachment_metadata($id);
        $sizes = array_merge(['full'], array_keys(is_array($metadata) ? ($metadata['sizes'] ?? []) : []));
        foreach ($sizes as $size) {
            $src = wp_get_attachment_image_src($id, $size);
            if (is_array($src) && is_string($src[0])) { $urls[] = $src[0]; }
            $srcset = wp_get_attachment_image_srcset($id, $size);
            foreach (explode(',', is_string($srcset) ? $srcset : '') as $candidate) {
                $parts = preg_split('/\s+/', trim($candidate));
                if (!empty($parts[0])) { $urls[] = $parts[0]; }
            }
            // Existing framework srcset cache is read only. No conversion/backfill in verification.
            $cached = get_post_meta($id, '_cached_srcset_' . $size, true);
            if (is_array($cached)) {
                foreach (['srcset', 'webp_srcset'] as $key) {
                    foreach (explode(',', (string) ($cached[$key] ?? '')) as $candidate) {
                        $parts = preg_split('/\s+/', trim($candidate));
                        if (!empty($parts[0])) { $urls[] = $parts[0]; }
                    }
                }
            }
        }
        $url = wp_get_attachment_url($id);
        $file = get_attached_file($id);
        if (is_string($url) && is_string($file)) {
            $files = [basename($file)];
            foreach ((array) ($metadata['sizes'] ?? []) as $size) { $files[] = $size['file']; }
            foreach ($files as $name) {
                $base = pathinfo($name, PATHINFO_FILENAME);
                foreach ([$base . '.webp', $name . '.webp'] as $variant) {
                    if (is_file(dirname($file) . '/' . $variant)) {
                        $urls[] = substr($url, 0, (int) strrpos($url, '/') + 1) . rawurlencode($variant);
                    }
                }
            }
        }
        return array_values(array_unique(array_filter($urls, static fn($url) => is_string($url) && (bool) preg_match('#^https?://#', $url))));
    }
}
