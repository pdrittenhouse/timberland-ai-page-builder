<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Keeps a draft transaction's cache traffic out of a persistent object cache.
 *
 * Database rollback cannot undo cache writes, and other requests could read uncommitted data from a shared cache. For the duration of the transaction the
 * global object cache is replaced by a private in-memory cache: every wp_cache_* call made by WordPress core, ACF and hooks reads the database and writes
 * nowhere shared. On leaving, the original cache is restored untouched and whatever the transaction changed is invalidated in it, after the commit.
 *
 * This relies on the active drop-in routing wp_cache_* calls through the global $wp_object_cache. probe() proves that before any write is attempted.
 */
final class ObjectCacheQuarantine
{
    /** @var object|null */
    private static $original = null;
    /** @var array<string,true> */
    private static array $options = [];
    /** @var array<int,true> */
    private static array $postMeta = [];
    private static bool $listening = false;

    public static function needed(): bool
    {
        return (bool) wp_using_ext_object_cache();
    }

    /** True when swapping the global really isolates wp_cache_* calls from the installed cache. Never leaves the swap in place. */
    public static function probe(): bool
    {
        global $wp_object_cache;
        if (!is_object($wp_object_cache) || self::$original !== null) {
            return false;
        }
        $group = 'taipb_quarantine_probe';
        $key = 'p' . bin2hex(random_bytes(6));
        try {
            self::enter();
            $inside = wp_cache_set($key, 'v', $group, 60) && 'v' === wp_cache_get($key, $group);
            self::leave();
            // Outside, the sentinel must not exist in the real cache, and the real cache must still be the one that was installed.
            $leaked = 'v' === wp_cache_get($key, $group, true);
            wp_cache_delete($key, $group);
            return $inside && !$leaked;
        } catch (\Throwable $e) {
            if (self::$original !== null) {
                self::leave();
            }
            return false;
        }
    }

    public static function enter(): void
    {
        global $wp_object_cache;
        if (self::$original !== null) {
            throw new \LogicException('Cache quarantine is already active.');
        }
        self::$original = $wp_object_cache;
        self::$options = [];
        self::$postMeta = [];
        $wp_object_cache = new QuarantineCache();
        if (!self::$listening) {
            self::$listening = true;
            foreach (['added_option', 'updated_option', 'deleted_option'] as $hook) {
                add_action($hook, [self::class, 'noteOption'], 10, 1);
            }
            foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
                add_action($hook, [self::class, 'notePostMeta'], 10, 2);
            }
        }
    }

    /** Restores the original cache, then drops what the transaction touched. Safe to call after commit or rollback. */
    public static function leave(?int $postId = null): void
    {
        global $wp_object_cache;
        if (self::$original === null) {
            return;
        }
        $wp_object_cache = self::$original;
        self::$original = null;
        if ($postId) {
            clean_post_cache($postId); // also advances the posts `last_changed` salt so cached queries refresh
        }
        foreach (array_keys(self::$postMeta) as $id) {
            wp_cache_delete($id, 'post_meta');
        }
        foreach (array_keys(self::$options) as $name) {
            wp_cache_delete($name, 'options');
            wp_cache_delete('notoptions', 'options');
        }
        if (self::$options) {
            wp_cache_delete('alloptions', 'options');
        }
        wp_cache_delete(_count_posts_cache_key('page'), 'counts');
        self::$options = [];
        self::$postMeta = [];
    }

    /** @param mixed $option */
    public static function noteOption($option): void
    {
        if (self::$original !== null && is_string($option)) {
            self::$options[$option] = true;
        }
    }

    /** @param mixed $metaId @param mixed $objectId */
    public static function notePostMeta($metaId, $objectId): void
    {
        if (self::$original !== null && is_numeric($objectId)) {
            self::$postMeta[(int) $objectId] = true;
        }
    }
}
