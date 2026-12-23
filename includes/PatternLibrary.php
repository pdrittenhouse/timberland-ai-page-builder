<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Read-only discovery of the three kinds of pattern, kept apart on purpose:
 *
 *  - `synced`     saved `wp_block` posts that pages reference (a change to the definition changes every page that uses it);
 *  - `unsynced`   saved `wp_block` posts that are copied into a page and then edited independently;
 *  - `registered` patterns shipped by a theme, plugin or framework tier (WP_Block_Patterns_Registry), never editable here.
 *
 * Nothing here changes a pattern. A synced pattern's usage is a bounded scan whose coverage is stated, never claimed exhaustive.
 */
final class PatternLibrary
{
    public const SOURCES = ['synced', 'unsynced', 'registered'];
    public const DEFAULT_PER_PAGE = 20;
    public const MAX_PER_PAGE = 50;
    public const MAX_CONTENT_CHARS = 60000;
    private const USAGE_CANDIDATES = 200;
    private const USAGE_LISTED = 20;
    private const SAVED_STATUS = ['publish'];

    /**
     * @param array{source?:string,search?:string,category?:string,page?:int,per_page?:int} $args
     * @return array{patterns:list<array<string,mixed>>,total:int,page:int,per_page:int,has_more:bool}
     */
    public static function search(array $args): array
    {
        $source = in_array($args['source'] ?? 'all', self::SOURCES, true) ? (string) $args['source'] : 'all';
        $search = trim((string) ($args['search'] ?? ''));
        $category = sanitize_title((string) ($args['category'] ?? ''));
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) ($args['per_page'] ?? self::DEFAULT_PER_PAGE)));
        $page = max(1, (int) ($args['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        // The readable set is decided BEFORE slicing, so a pattern the user may not read can neither shift a page nor inflate the total.
        $saved = $source === 'registered' ? [] : self::savedIds($source, $search, $category);
        $registered = $source === 'synced' || $source === 'unsynced' ? [] : self::registeredMatches($search, $category);
        $savedTotal = count($saved);

        $rows = [];
        $take = array_slice($saved, $offset, $perPage);
        if ($take !== []) {
            _prime_post_caches($take, true, true);
            foreach ($take as $id) {
                $post = get_post($id);
                if ($post instanceof \WP_Post) {
                    $rows[] = self::savedRow($post);
                }
            }
        }
        $left = $perPage - count($rows);
        if ($left > 0) {
            foreach (array_slice($registered, max(0, $offset - $savedTotal), $left) as $pattern) {
                $rows[] = self::registeredRow($pattern);
            }
        }
        $total = $savedTotal + count($registered);
        return ['patterns' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'has_more' => $offset + $perPage < $total];
    }

    /**
     * One pattern with its markup (bounded) and, for a synced pattern, where it is used.
     *
     * @return array<string,mixed>|null null when it does not exist or the user may not read it
     */
    public static function get(string $source, string $id, bool $ownDrafts = false): ?array
    {
        if ($source === 'registered') {
            foreach (self::registry() as $pattern) {
                if (($pattern['name'] ?? '') === $id) {
                    $row = self::registeredRow($pattern);
                    return self::withContent($row, (string) ($pattern['content'] ?? ''));
                }
            }
            return null;
        }
        if (!in_array($source, ['synced', 'unsynced'], true) || !ctype_digit($id)) {
            return null;
        }
        $post = get_post((int) $id);
        if (!$post || $post->post_type !== 'wp_block' || !(in_array($post->post_status, self::SAVED_STATUS, true) || ($ownDrafts && $post->post_status === 'draft' && current_user_can('edit_post', $post->ID))) || !current_user_can('read_post', $post->ID)) {
            return null;
        }
        $row = self::savedRow($post);
        if ($row['source'] !== $source) {
            return null; // asked for it as the other kind
        }
        $row = self::withContent($row, (string) $post->post_content);
        if ($row['source'] === 'synced') {
            $row['usage'] = self::usage($post->ID);
        }
        return $row;
    }

    /**
     * Where a synced pattern is referenced. Bounded and honest about what it did not look at.
     *
     * @return array<string,mixed>
     */
    public static function usage(int $patternId): array
    {
        global $wpdb;
        $types = array_values(array_unique(array_merge(
            array_keys(get_post_types(['public' => true])),
            ['wp_block', 'wp_template', 'wp_template_part', 'wp_navigation']
        )));
        $types = array_values(array_diff($types, ['attachment']));
        $statuses = ['publish', 'draft', 'pending', 'private', 'future'];
        // Wide on purpose (exact serialisation, spaces, a string id, other attributes first); references() decides what really counts.
        $likes = array_map(static fn(string $needle): string => '%' . $wpdb->esc_like($needle) . '%', [
            '"ref":' . $patternId, '"ref": ' . $patternId, '"ref":"' . $patternId . '"', '"ref": "' . $patternId . '"',
        ]);
        $typeIn = implode(',', array_fill(0, count($types), '%s'));
        $statusIn = implode(',', array_fill(0, count($statuses), '%s'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- placeholders are generated above; live rows by design.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($typeIn) AND post_status IN ($statusIn) AND ID <> %d AND post_content LIKE '%%wp:%%block%%' AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) ORDER BY ID ASC LIMIT %d",
            array_merge($types, $statuses, [$patternId], $likes, [self::USAGE_CANDIDATES + 1])
        ));
        // phpcs:enable
        $truncated = count($ids) > self::USAGE_CANDIDATES;
        $ids = array_slice(array_map('intval', $ids), 0, self::USAGE_CANDIDATES);

        _prime_post_caches($ids, false, false);
        $uses = [];
        $count = 0;
        $hidden = false;
        foreach ($ids as $id) {
            $post = get_post($id);
            if (!$post || !self::references($post->post_content, $patternId)) {
                continue; // a longer id sharing the prefix, or text that only looks like a reference
            }
            if (!current_user_can('read_post', $id)) {
                $hidden = true;
                continue;
            }
            ++$count;
            if (count($uses) < self::USAGE_LISTED) {
                $uses[] = ['id' => $id, 'type' => $post->post_type, 'title' => get_the_title($post), 'status' => $post->post_status,
                    'edit_url' => current_user_can('edit_post', $id) ? (string) get_edit_post_link($id, 'raw') : ''];
            }
        }
        return [
            'count' => $count,
            'listed' => $uses,
            'other_uses_hidden' => $hidden,
            'complete' => !$truncated,
            'scanned' => 'Post content of public post types, patterns, templates, template parts and navigation menus, in published, draft, pending, private and scheduled states, for a core/block reference to this pattern.',
            'not_scanned' => [
                'Widgets and widget areas.',
                'Post types that are not public (other than patterns, templates, template parts and navigation menus).',
                'Markup that spells the reference in an unusual way.',
                'Fields (post meta, ACF) that hold block markup.',
                'Theme or plugin template files that reference the pattern by id.',
                'Revisions and trashed items.',
                $truncated ? 'Anything beyond the first ' . self::USAGE_CANDIDATES . ' matching items.' : 'Nothing was cut off by the scan limit.',
            ],
        ];
    }

    /** True when the markup holds a real core/block reference to the id (not merely a longer id or quoted text). */
    private static function references(string $content, int $id): bool
    {
        $walk = static function (array $blocks) use (&$walk, $id): bool {
            foreach ($blocks as $block) {
                if (($block['blockName'] ?? '') === 'core/block' && (int) ($block['attrs']['ref'] ?? 0) === $id) {
                    return true;
                }
                if (!empty($block['innerBlocks']) && $walk($block['innerBlocks'])) {
                    return true;
                }
            }
            return false;
        };
        return $walk(parse_blocks($content));
    }

    /** @return list<int> published saved patterns the user may read, in a fixed order */
    private static function savedIds(string $source, string $search, string $category): array
    {
        $args = [
            'post_type' => 'wp_block', 'post_status' => self::SAVED_STATUS, 'posts_per_page' => -1, 'fields' => 'ids',
            'orderby' => ['title' => 'ASC', 'ID' => 'ASC'], 'no_found_rows' => true, 'suppress_filters' => false,
            'ignore_sticky_posts' => true, 'update_post_term_cache' => false, 'update_post_meta_cache' => false,
        ];
        if ($search !== '') {
            $args['s'] = $search;
        }
        if ($category !== '') {
            $args['tax_query'] = [['taxonomy' => 'wp_pattern_category', 'field' => 'slug', 'terms' => [$category]]];
        }
        if ($source === 'unsynced') {
            $args['meta_query'] = [['key' => 'wp_pattern_sync_status', 'value' => 'unsynced']];
        } elseif ($source === 'synced') {
            // WordPress stores the status only for unsynced patterns; its absence means synced.
            $args['meta_query'] = [['relation' => 'OR',
                ['key' => 'wp_pattern_sync_status', 'compare' => 'NOT EXISTS'],
                ['key' => 'wp_pattern_sync_status', 'value' => 'unsynced', 'compare' => '!='],
            ]];
        }
        $query = new \WP_Query($args);
        $ids = array_map('intval', $query->posts);
        _prime_post_caches($ids, false, false); // one query, not one per pattern, for the permission checks below
        return array_values(array_filter($ids, static fn(int $id): bool => current_user_can('read_post', $id)));
    }

    /** @return array<string,mixed> */
    private static function savedRow(\WP_Post $post): array
    {
        $unsynced = get_post_meta($post->ID, 'wp_pattern_sync_status', true) === 'unsynced';
        $terms = get_the_terms($post->ID, 'wp_pattern_category');
        $categories = $terms && !is_wp_error($terms) ? array_values(wp_list_pluck($terms, 'name')) : [];
        $slugs = $terms && !is_wp_error($terms) ? array_values(wp_list_pluck($terms, 'slug')) : [];
        $used = BlockPatternIndexBridge::blocksIn((string) $post->post_content);
        return [
            'source' => $unsynced ? 'unsynced' : 'synced',
            'id' => (string) $post->ID,
            'title' => get_the_title($post),
            'description' => '',
            'categories' => $categories,
            'category_slugs' => $slugs,
            'provenance' => 'saved',
            'sync_status' => $unsynced ? 'unsynced' : 'synced',
            'behaviour' => $unsynced
                ? 'Inserting copies the blocks into the page; edits to the copy do not change this pattern.'
                : 'Inserting adds a reference. Changing the pattern definition changes every page that uses it.',
            'blocks_used' => $used,
            'unavailable_blocks' => self::unavailable($used),
            'usage_notes' => (string) get_post_meta($post->ID, 'taipb_usage_notes', true),
            'inserter' => true,
            'modified' => (string) $post->post_modified_gmt,
        ];
    }

    /** Matching registered patterns, sorted, as raw registry entries (rows are built only for the page being shown). @return list<array<string,mixed>> */
    private static function registeredMatches(string $search, string $category): array
    {
        $keep = [];
        foreach (self::registry() as $pattern) {
            if ($category !== '' && !in_array($category, array_map('sanitize_title', (array) ($pattern['categories'] ?? [])), true)) {
                continue;
            }
            if ($search !== '' && stripos(($pattern['title'] ?? '') . ' ' . ($pattern['description'] ?? '') . ' ' . ($pattern['name'] ?? '') . ' ' . implode(' ', (array) ($pattern['keywords'] ?? [])), $search) === false) {
                continue;
            }
            $keep[] = [BlockPatternIndexBridge::provenance($pattern) === 'core' ? 1 : 0, (string) ($pattern['name'] ?? ''), $pattern];
        }
        usort($keep, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_map(static fn(array $k): array => $k[2], $keep);
    }

    /** @param array<string,mixed> $pattern @return array<string,mixed> */
    private static function registeredRow(array $pattern): array
    {
        $content = (string) ($pattern['content'] ?? '');
        $used = BlockPatternIndexBridge::blocksIn($content);
        return [
            'source' => 'registered',
            'id' => (string) ($pattern['name'] ?? ''),
            'title' => (string) ($pattern['title'] ?? ''),
            'description' => (string) ($pattern['description'] ?? ''),
            'categories' => array_values(array_map('strval', (array) ($pattern['categories'] ?? []))),
            'category_slugs' => array_values(array_map('sanitize_title', (array) ($pattern['categories'] ?? []))),
            'provenance' => BlockPatternIndexBridge::provenance($pattern),
            'sync_status' => 'not applicable',
            'behaviour' => 'Inserting copies the blocks into the page. The definition comes from code and cannot be changed here.',
            'blocks_used' => $used,
            'unavailable_blocks' => self::unavailable($used),
            'usage_notes' => '',
            'inserter' => ($pattern['inserter'] ?? true) !== false,
            'modified' => '',
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function registry(): array
    {
        return class_exists('\WP_Block_Patterns_Registry') ? array_values(\WP_Block_Patterns_Registry::get_instance()->get_all_registered()) : [];
    }

    /** @param list<string> $names @return list<string> */
    private static function unavailable(array $names): array
    {
        $registry = \WP_Block_Type_Registry::get_instance();
        return array_values(array_filter($names, static fn(string $n): bool => !$registry->is_registered($n)));
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function withContent(array $row, string $content): array
    {
        $row['content'] = mb_substr($content, 0, self::MAX_CONTENT_CHARS);
        $row['content_truncated'] = mb_strlen($content) > self::MAX_CONTENT_CHARS;
        return $row;
    }
}
