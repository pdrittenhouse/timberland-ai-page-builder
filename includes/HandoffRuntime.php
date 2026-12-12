<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Every WordPress-, filesystem- and registry-facing input the handoff workflow depends on, in one replaceable place.
 * Production code uses the defaults; tests and harnesses subclass it, so handler-level tests exercise the REAL workflow
 * and gate code against a fake WordPress rather than a re-implementation.
 */
class HandoffRuntime
{
    private const PENDING_OPTION = 'taipb_handoff_pending';
    private const ABANDONED_OPTION = 'taipb_handoff_abandoned';

    public function user_id(): int
    {
        return (int) get_current_user_id();
    }

    public function blog_id(): int
    {
        return (int) get_current_blog_id();
    }

    public function now(): int
    {
        return time();
    }

    public function can_edit(int $postId): bool
    {
        return $postId > 0 ? (bool) current_user_can('edit_post', $postId) : (bool) current_user_can('edit_posts');
    }

    public function post_type(int $postId): string
    {
        return $postId > 0 ? (string) get_post_type($postId) : '';
    }

    /** Hash of the CURRENT stored page content; null when there is no stored page to bind. */
    public function post_content_sha256(int $postId): ?string
    {
        return $postId > 0 ? hash('sha256', (string) get_post_field('post_content', $postId)) : null;
    }

    /**
     * The sealed, verified effective catalogue and the snapshot it was verified against, captured NOW from the actual registries.
     * Null when no authoritative catalogue can be captured (not an identified disposable environment, a source changed mid-capture, ...).
     *
     * @return array{catalogue:array,snapshot:array,roots:array}|null
     */
    public function effective(int $postId): ?array
    {
        try {
            return HandoffCatalogue::effective($postId, static function (int $post): array {
                $runtime = new ProjectCatalogueRuntime();
                return ['snapshot' => $runtime->capture($post), 'roots' => $runtime->roots()];
            });
        } catch (\Throwable) {
            return null;
        }
    }

    public function manifest_store(): ManifestStore
    {
        return Plugin::get_manifest_store();
    }

    public function schema_oracle(): SchemaOracle
    {
        return Plugin::get_schema_oracle();
    }

    public function record_lookup(): callable
    {
        return DeveloperResultGate::option_lookup();
    }

    public function mac_key(): string
    {
        return DeveloperResultGate::option_key();
    }

    /** Durable per-blog, per-user workflow state (user option, never a transient and never a site-wide option). */
    public function pending_state(int $userId): array
    {
        $value = get_user_option(self::PENDING_OPTION, $userId);
        return is_array($value) ? $value : [];
    }

    /**
     * The stored workflow state of $userId exactly as stored, for CLASSIFICATION only (never for rendering decisions): null when no option is stored for this user on this
     * blog; the array when one is; and a PRESENT value that is not an array (a scalar, a serialized remnant, a corrupt row) throws, because it is neither "nothing stored" nor
     * a usable record. pending_state() normalises such a value to [] for established callers; this method does not.
     */
    public function pending_state_strict(int $userId): ?array
    {
        $value = get_user_option(self::PENDING_OPTION, $userId);
        if (false === $value) {
            return null; // get_user_option()'s documented "not set"
        }
        if (!is_array($value)) {
            throw new \UnexpectedValueException('the stored pending-handoff option is present but is not an array');
        }
        return $value;
    }

    /** Does this user exist? (Their durable workflow state is read by id, not through the current user.) */
    public function user_exists(int $userId): bool
    {
        return false !== get_userdata($userId);
    }

    /** Drop the object-cache copy of a post's meta so the next read inside a lock comes from the database. */
    public function forget_meta_cache(int $postId): void
    {
        wp_cache_delete($postId, 'post_meta');
    }

    /**
     * Runs $fn while holding a per-site, per-post named database lock; returns false (and runs nothing) when the lock cannot be taken. Serialises read-modify-write
     * changes of data several editors share, so that an interleaved operation cannot discard the other's change.
     */
    public function with_ledger_lock(int $postId, callable $fn): bool
    {
        global $wpdb;
        $name = 'taipb_ledger_' . $this->blog_id() . '_' . $postId;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock must reach the database.
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 10))) {
            return false;
        }
        try {
            $fn();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return true;
    }

    public function save_pending_state(int $userId, array $state): void
    {
        update_user_option($userId, self::PENDING_OPTION, $state);
    }

    public function abandoned_log(int $userId): array
    {
        $value = get_user_option(self::ABANDONED_OPTION, $userId);
        return is_array($value) ? $value : [];
    }

    public function save_abandoned_log(int $userId, array $log): void
    {
        update_user_option($userId, self::ABANDONED_OPTION, $log);
    }

    public function nonce_create(string $action): string
    {
        return (string) wp_create_nonce($action);
    }

    public function nonce_valid(string $nonce, string $action): bool
    {
        return (bool) wp_verify_nonce($nonce, $action);
    }

    /**
     * The write boundary. Locks the stored row of $postId (InnoDB `SELECT ... FOR UPDATE`) and returns the content that is stored RIGHT NOW under that
     * lock. Until release_write_lock(), any other writer of this row waits, so a stale check followed by a write cannot interleave with a concurrent
     * change. When an enclosing transaction already holds the locks (ProjectEditing) it joins it instead of opening a second one (a nested START
     * TRANSACTION would commit the outer one). Throws when it cannot guarantee the lock: the caller must then refuse, never write unchecked.
     *
     * @return array{content:string,owns_transaction:bool}
     */
    public function lock_post_for_write(int $postId, bool $outerTransaction): array
    {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a row lock and a locking read must reach the database; a cached result locks nothing.
        $owns = false;
        if (!$outerTransaction) {
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $wpdb->posts), ARRAY_A);
            if (($status['Engine'] ?? '') !== 'InnoDB') {
                throw new \RuntimeException('The posts table is not InnoDB, so a row-locked check-and-write cannot be guaranteed.');
            }
            if (false === $wpdb->query('START TRANSACTION')) {
                throw new \RuntimeException('Could not start the transaction for a guarded save.');
            }
            $owns = true;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT post_content FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $postId), ARRAY_A);
        if (!is_array($row)) {
            if ($owns) {
                $wpdb->query('ROLLBACK');
            }
            throw new \RuntimeException('The page could not be locked for a guarded save.');
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return ['content' => (string) $row['post_content'], 'owns_transaction' => $owns];
    }

    /** The content the database holds for $postId as seen by THIS connection (including its own uncommitted write). Direct read, never the object cache. */
    public function stored_post_content(int $postId): ?string
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifying a write requires the database's own answer, not a cached post object.
        $row = $wpdb->get_row($wpdb->prepare('SELECT post_content FROM %i WHERE ID = %d', $wpdb->posts, $postId), ARRAY_A);
        return is_array($row) ? (string) $row['post_content'] : null;
    }

    /** How a guarded save's transaction ended. Anything other than COMMITTED/JOINED means the write must not be treated as saved. */
    public const TX_JOINED          = 'joined';          // an enclosing transaction owns the outcome; nothing was committed or rolled back here
    public const TX_COMMITTED       = 'committed';       // COMMIT returned without an error (wpdb returns 0 for it, which is success)
    public const TX_COMMIT_FAILED   = 'commit-failed';   // COMMIT returned false; the transaction was then rolled back explicitly
    public const TX_ROLLED_BACK     = 'rolled-back';
    public const TX_ROLLBACK_FAILED = 'rollback-failed'; // the database may still hold an open transaction or an applied write: the outcome is UNCERTAIN

    /**
     * Ends the transaction lock_post_for_write() opened. It reports what actually happened: a failed COMMIT is rolled back explicitly, and a failed ROLLBACK is
     * reported, never swallowed. A transaction the caller does not own (ProjectEditing's) is never committed or rolled back here.
     */
    public function release_write_lock(bool $commit, bool $ownsTransaction): string
    {
        if (!$ownsTransaction) {
            return self::TX_JOINED;
        }
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ends the transaction opened by lock_post_for_write().
        if ($commit) {
            if (false !== $wpdb->query('COMMIT')) {
                return self::TX_COMMITTED;
            }
            return false === $wpdb->query('ROLLBACK') ? self::TX_ROLLBACK_FAILED : self::TX_COMMIT_FAILED;
        }
        return false === $wpdb->query('ROLLBACK') ? self::TX_ROLLBACK_FAILED : self::TX_ROLLED_BACK;
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    /**
     * After a write that was rolled back or whose outcome is unknown, WordPress's object cache can still hold the uncommitted post, its meta, user options and
     * transients. Drop them so the next read comes from the database (the same reconciliation ProjectEditing performs after its own rollback).
     */
    public function reconcile_caches(int $postId): void
    {
        if ($postId > 0) {
            clean_post_cache($postId);
        }
        wp_cache_flush();
        if (function_exists('acf_get_store')) {
            $store = acf_get_store('values');
            if ($store) {
                $store->reset();
            }
        }
    }
}
