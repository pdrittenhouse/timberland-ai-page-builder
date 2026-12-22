<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Keeps a draft transaction's cache traffic out of a persistent object cache.
 *
 * Database rollback cannot undo cache writes, and other requests could read uncommitted data from a shared cache. For the duration of the transaction the
 * global object cache is replaced by a private in-memory cache: every wp_cache_* call made by WordPress core, ACF and hooks reads the database and writes
 * nowhere shared. Every key written or deleted is recorded. On leaving, the original cache is restored untouched and, depending on how the transaction
 * ended, the recorded keys are dropped from it (committed or uncertain) and transients written by hooks are replayed (committed only). A rollback that
 * is known to have completed needs no invalidation, because the shared cache was never written.
 *
 * Relies on the active drop-in routing wp_cache_* calls through the global $wp_object_cache. probe() proves that before any write is attempted.
 * Remaining window: a reader that loaded the old row before COMMIT and stores it after the invalidation below is not detectable through the cache API.
 */
final class ObjectCacheQuarantine
{
    public const COMMITTED = 'committed';
    public const ROLLED_BACK = 'rolled-back';
    public const UNKNOWN = 'unknown';

    /** @var object|null */
    private static $original = null;
    /** @var object|null */
    private static $private = null;
    private static string $outcome = self::UNKNOWN;
    private static bool $shutdownRegistered = false;

    public static function needed(): bool
    {
        return (bool) wp_using_ext_object_cache();
    }

    public static function active(): bool
    {
        return self::$original !== null;
    }

    /** True when swapping the global really isolates wp_cache_* calls from the installed cache. Never leaves the swap in place. */
    public static function probe(): bool
    {
        global $wp_object_cache;
        if (!is_object($wp_object_cache) || self::$original !== null) {
            return false;
        }
        $group = 'taipb_quarantine_probe';
        $flushGroup = 'taipb_quarantine_probe_flush';
        $suffix = bin2hex(random_bytes(6));
        $keys = ['set' => 's' . $suffix, 'add' => 'a' . $suffix, 'multi' => 'm' . $suffix, 'incr' => 'i' . $suffix, 'replace' => 'r' . $suffix, 'addm' => 'b' . $suffix, 'del' => 'x' . $suffix, 'delm' => 'y' . $suffix, 'decr' => 'z' . $suffix];
        $deleteSurvivor = 'd' . $suffix;
        $canFlushGroup = function_exists('wp_cache_supports') && wp_cache_supports('flush_group');
        $survivor = 'f' . $suffix;
        try {
            // A real entry that a flush made inside the swap must not reach.
            wp_cache_set($survivor, 'real', $flushGroup, 60);
            wp_cache_set($deleteSurvivor, 'real', $group, 60);
            self::enter();
            $inside = wp_cache_set($keys['set'], 'v', $group, 60)
                && 'v' === wp_cache_get($keys['set'], $group)
                && wp_cache_add($keys['add'], 'v', $group, 60)
                && wp_cache_set($keys['incr'], 1, $group, 60)
                && 2 === (int) wp_cache_incr($keys['incr'], 1, $group)
                && wp_cache_set($keys['replace'], 'v', $group, 60)
                && wp_cache_replace($keys['replace'], 'v2', $group, 60)
                && 'v2' === wp_cache_get($keys['replace'], $group);
            wp_cache_set_multiple([$keys['multi'] => 'v'], $group, 60);
            $inside = $inside && ['m' . $suffix => 'v'] === wp_cache_get_multiple([$keys['multi']], $group);
            // Read-through of the installed cache needs the drop-in to report `found`; without it hooks would see every transient as missing.
            $inside = $inside && [true, 'real'] === self::peekOriginal($survivor, $flushGroup);
            wp_cache_add_multiple([$keys['addm'] => 'v'], $group, 60);
            $inside = $inside && 'v' === wp_cache_get($keys['addm'], $group);
            wp_cache_delete_multiple([$deleteSurvivor], $group); // must act on the private cache only
            if ($canFlushGroup) {
                wp_cache_flush_group($flushGroup); // must act on the private cache only
            }
            // Deletes and decrements must reach the private cache too, or invalidation after commit would silently be lost.
            $inside = $inside
                && wp_cache_set($keys['del'], 'v', $group, 60)
                && wp_cache_delete($keys['del'], $group)
                && false === wp_cache_get($keys['del'], $group)
                && wp_cache_set($keys['delm'], 'v', $group, 60)
                && wp_cache_delete_multiple([$keys['delm']], $group)
                && false === wp_cache_get($keys['delm'], $group)
                && wp_cache_set($keys['decr'], 3, $group, 60)
                && 2 === (int) wp_cache_decr($keys['decr'], 1, $group)
                && false === wp_cache_get($deleteSurvivor, $group);
            if ($canFlushGroup) {
                $inside = $inside && false === wp_cache_get($survivor, $flushGroup) && in_array($flushGroup, self::$private->flushedGroups(), true);
            }
            $recorded = [];
            foreach (self::$private->touched() as $entry) {
                if ($entry['deleted']) {
                    $recorded[$entry['key']] = true;
                }
            }
            $inside = $inside && isset($recorded[$keys['del']], $recorded[$keys['delm']], $recorded[$deleteSurvivor])
                && [] === self::$private->unsupportedCalls();
            self::$outcome = self::ROLLED_BACK; // nothing real was written, nothing to invalidate
            self::leave();
            $leaked = false;
            foreach ($keys as $key) {
                $leaked = $leaked || false !== wp_cache_get($key, $group, true);
            }
            $flushEscaped = ($canFlushGroup && 'real' !== wp_cache_get($survivor, $flushGroup, true)) || 'real' !== wp_cache_get($deleteSurvivor, $group, true);
            return $inside && !$leaked && !$flushEscaped;
        } catch (\Throwable $e) {
            if (self::$original !== null) {
                self::$outcome = self::ROLLED_BACK;
                try {
                    self::leave();
                } catch (\Throwable $ignored) {
                    // the probe still answers false; the cleanup below runs once the swap is gone
                }
            }
            return false;
        } finally {
            // Whatever happened, leave no probe entry in the installed cache (each delete isolated: the cache may be the thing that is broken).
            if (self::$original === null) {
                foreach (array_merge([[$survivor, $flushGroup], [$deleteSurvivor, $group]], array_map(static fn($k) => [$k, $group], array_values($keys))) as [$cleanKey, $cleanGroup]) {
                    try {
                        wp_cache_delete($cleanKey, $cleanGroup);
                    } catch (\Throwable $ignored) {
                        // best effort; the entries expire after 60 seconds
                    }
                }
            }
        }
    }

    public static function enter(): void
    {
        global $wp_object_cache;
        if (self::$original !== null) {
            throw new \LogicException('Cache quarantine is already active.');
        }
        self::$original = $wp_object_cache;
        self::$private = new QuarantineCache();
        self::$outcome = self::UNKNOWN;
        $wp_object_cache = self::$private;
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            // A fatal error or timeout after COMMIT skips `finally`; shutdown functions still run.
            register_shutdown_function([self::class, 'leave']);
        }
        // WordPress's own shutdown handlers (the `shutdown` action, wp_cache_close) run before a late shutdown function, so restore ahead of them.
        add_action('shutdown', [self::class, 'leave'], PHP_INT_MIN);
    }

    /** How the database transaction ended. Only a certain outcome narrows the invalidation. */
    public static function outcome(string $outcome): void
    {
        if (self::$original !== null && in_array($outcome, [self::COMMITTED, self::ROLLED_BACK], true)) {
            self::$outcome = $outcome;
        }
    }

    /** Restores the original cache, then drops what the transaction touched. Safe to call twice and after any outcome. */
    public static function leave($postId = null): void
    {
        global $wp_object_cache;
        // Also runs as the `shutdown` action, which passes an empty string.
        $postId = is_numeric($postId) && (int) $postId > 0 ? (int) $postId : null;
        if (self::$original === null) {
            return;
        }
        remove_action('shutdown', [self::class, 'leave'], PHP_INT_MIN);
        $private = self::$private;
        $outcome = self::$outcome;
        if ($outcome === self::UNKNOWN) {
            // Restoring the shared cache while a transaction may still be open would let later shutdown handlers cache uncommitted rows in it.
            // ROLLBACK is a no-op when nothing is open or the COMMIT already happened, and the draft transaction is always owned by DraftService.
            // Sent on the raw connection, never through wpdb::query(): on a lost connection that path ends the request in dead_db(), which would
            // skip the restore and the invalidation. A dead connection holds no open transaction a later handler could read through.
            global $wpdb;
            $dbh = $wpdb->dbh ?? null;
            if ($dbh instanceof \mysqli) {
                try {
                    // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- see above: wpdb::query() can exit the request on a dead connection.
                    if (false === mysqli_query($dbh, 'ROLLBACK')) {
                        error_log('Timberland AI Page Builder: rollback before cache restore did not run.');
                    }
                } catch (\Throwable $e) {
                    error_log('Timberland AI Page Builder: rollback before cache restore failed: ' . $e->getMessage());
                }
            }
        }
        $wp_object_cache = self::$original;
        self::$original = self::$private = null;
        self::$outcome = self::UNKNOWN;
        if ($outcome === self::ROLLED_BACK || !$private instanceof QuarantineCache) {
            return;
        }
        $step = static function (callable $fn): void {
            try {
                $fn();
            } catch (\Throwable $e) {
                error_log('Timberland AI Page Builder: cache invalidation step failed: ' . $e->getMessage());
            }
        };
        if ($postId) {
            $step(static fn() => clean_post_cache($postId)); // also advances the posts `last_changed` salt so cached queries refresh
        }
        foreach ($private->touched() as $entry) {
            $step(static function () use ($entry, $outcome): void {
                wp_cache_delete($entry['key'], $entry['group']);
                // A transient a hook stored during a committed draft is part of the committed result; put it back.
                if ($outcome === self::COMMITTED && !$entry['deleted'] && in_array($entry['group'], ['transient', 'site-transient'], true)) {
                    wp_cache_set($entry['key'], $entry['value'], $entry['group'], $entry['expire']);
                }
            });
        }
        foreach ($private->flushedGroups() as $group) {
            if (function_exists('wp_cache_flush_group') && wp_cache_supports('flush_group')) {
                $step(static fn() => wp_cache_flush_group($group));
            }
        }
        $step(static fn() => wp_cache_delete(_count_posts_cache_key('page'), 'counts'));
    }

    /** @return array{0:bool,1:mixed} found flag and value from the SHARED cache for a key this transaction has not written (receipts created before the table existed) */
    public static function peekOriginal(string $key, string $group): array
    {
        if (self::$original === null) {
            return [false, false];
        }
        try {
            /** @var \WP_Object_Cache $cache the installed drop-in, which follows the core signature get($key, $group, $force, &$found) */
            $cache = self::$original;
            $found = null;
            $value = $cache->get($key, $group, true, $found); // forced: the in-request copy may predate another request's commit
            return [$found === true, $value];
        } catch (\Throwable $e) {
            return [false, false];
        }
    }
}
