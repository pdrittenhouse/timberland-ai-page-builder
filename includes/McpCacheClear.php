<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * "Clear this page's cache" (Phase 8, S3b). HUMAN ONLY: it is reached from the signed-in MCP Access screen, never from an MCP route or tool, and
 * never by a connection. It uses the framework's own invalidation (`Cache::clear_post_cache`, the one WordPress runs on every save) and nothing
 * parallel. The framework's functions return nothing, so the result is built by READING the layers this plugin can read before and after, and
 * says exactly that. CDN, host, edge and browser caches are reported as not touched and not verifiable.
 */
final class McpCacheClear
{
    private const WAIT = 30;
    private const CACHE = '\\Timberland\\Framework\\Cache';

    public static function available(): bool
    {
        return class_exists(self::CACHE) && is_callable([self::CACHE, 'clear_post_cache']) && is_callable([self::CACHE, 'get']);
    }

    /** May this person clear this page's cache? The right to publish that page, now. */
    public static function mayClear(int $viewer, int $postId): bool
    {
        $post = $postId > 0 ? get_post($postId) : null;
        $type = $post ? get_post_type_object($post->post_type) : null;
        return $post && $type && McpPublish::supportsType($post->post_type) && $post->post_status === 'publish'
            && user_can($viewer, 'edit_post', $postId) && user_can($viewer, (string) $type->cap->publish_posts);
    }

    /**
     * @return array<string,mixed>|\WP_Error what was observed before and after
     */
    public static function clear(int $postId, int $actor): array|\WP_Error
    {
        if (!self::available()) {
            return new \WP_Error('taipb_cache_unavailable', 'The Timberland framework\'s cache is not available on this site, so there is nothing this plugin can clear.', ['status' => 409]);
        }
        if (!self::mayClear($actor, $postId) || get_current_user_id() !== $actor) {
            return new \WP_Error('taipb_cache_forbidden', 'You cannot clear the cache of this page (it must be published and you must be able to publish it).', ['status' => 403]);
        }
        $key = 'taipb_cache_wait_' . $postId;
        if (time() - (int) get_option($key, 0) < self::WAIT) {
            return new \WP_Error('taipb_cache_rate_limited', 'This page\'s cache was cleared a moment ago. Wait ' . self::WAIT . ' seconds and try again.', ['status' => 429]);
        }
        update_option($key, time(), false);
        $before = self::observe($postId);
        call_user_func([self::CACHE, 'clear_post_cache'], $postId);
        $after = self::observe($postId);
        $layers = [];
        foreach ($before['layers'] as $name => $was) {
            $now = $after['layers'][$name];
            $layers[] = ['layer' => $name, 'before' => $was, 'after' => $now, 'result' => $was === 0 ? 'nothing stored' : ($now < $was ? 'cleared' : 'still stored')];
        }
        $cold = $after['page_cache_version'] !== $before['page_cache_version'];
        $summary = [];
        foreach ($layers as $l) {
            $summary[] = $l['layer'] . ' ' . $l['before'] . '->' . $l['after'];
        }
        McpAccess::audit('cache_cleared', $postId, $actor, implode(', ', $summary) . ($cold ? ', all stored pages made cold' : ''));
        return ['cleared_for' => $postId, 'layers' => $layers, 'every_stored_page_made_cold' => $cold,
            'note' => 'The framework\'s own invalidation ran. ' . ($cold ? 'It also made every stored page copy on the site cold (the framework does this on every save), so the next visits render again. ' : '')
                . 'Only the layers listed were read; each result is what was seen before and after. Not observed: logged-in and per-role page variants, block renderings kept in a persistent object cache instead of the database, and templates outside the theme\'s top-level page-template files.',
            'not_touched' => 'A CDN, an edge or host cache and visitors\' browsers were not touched and cannot be verified from here. If one is in front of this site, clear it there.'];
    }

    /**
     * What this plugin can read. Counts, never contents.
     *
     * @return array{layers:array<string,int>,page_cache_version:int}
     */
    private static function observe(int $postId): array
    {
        global $wpdb;
        $get = static fn(string $k, string $g): int => call_user_func([self::CACHE, 'get'], $k, $g) !== false ? 1 : 0;
        $locales = (array) apply_filters('timberland/cache/locales', [get_locale()]);
        $prefixes = ['page', 'single', 'cpt'];
        foreach ([get_template_directory(), get_stylesheet_directory()] as $dir) {
            foreach (glob($dir . '/page-template-*.php') ?: [] as $file) {
                $prefixes[] = basename($file, '.php');
            }
        }
        $stored = 0;
        foreach (array_unique($prefixes) as $prefix) {
            foreach ($locales as $locale) {
                $stored += $get($prefix . '_' . $postId . '_' . $locale, 'timberland_page_cache');
            }
        }
        if ((int) get_option('page_on_front') === $postId) {
            foreach ($locales as $locale) {
                $stored += $get('front-page_' . $postId . '_' . $locale, 'timberland_page_cache');
            }
        }
        $blockRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('_transient_timberland_block_' . $postId . '_') . '%'));
        return ['layers' => [
            'stored page copies for this page' => $stored,
            'stored block list' => $get('post_blocks_' . $postId, 'timberland_blocks'),
            'stored page styles' => $get('page_styles_' . $postId, 'timberland_templates'),
            'stored block renderings (in the database)' => $blockRows,
        ], 'page_cache_version' => (int) get_option('timberland_cache_ver_timberland_page_cache', 0)];
    }
}
