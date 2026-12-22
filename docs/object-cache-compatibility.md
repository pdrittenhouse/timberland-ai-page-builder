# Persistent object cache and conversation draft writes

**Status:** implemented and verified against a stand-in persistent cache, Redis Object Cache 3.1.1 (phpredis 6.3.0, Redis from Homebrew) and the Automattic Memcached drop-in 4.0.0 (Memcache extension, Memcached from Homebrew). **Not verified against any managed host's own drop-in (for example WP Engine)** (see Verification and Hosting).

## The problem

A draft write runs in one database transaction. Rollback undoes rows but not cache writes. With a persistent object cache, WordPress writes posts, post meta, options and transients to the cache before `COMMIT`, so other requests could read uncommitted data and a rollback would leave it behind. Transients also live only in the cache when a persistent cache is active, so receipts were neither transactional nor safe from eviction.

## What was built

1. **Cache quarantine** (`ObjectCacheQuarantine`, `QuarantineCache`). When `wp_using_ext_object_cache()` is true, `DraftService` swaps the global `$wp_object_cache` for a private in-memory cache for the whole transaction. Every `wp_cache_*` call by core, ACF and hooks then reads the database and writes nowhere shared. The private cache records every key written or deleted, the transient values written, and any group flushed.
2. **Outcome-aware restore.** After the transaction the original cache is restored untouched. Then, by how the transaction ended:
   - **Committed:** every recorded key is deleted from the shared cache (posts, post meta, options, `alloptions`, user meta, transients, `last_changed` salts), `clean_post_cache()` runs for the written post, the page count is dropped, flushed groups are flushed where the drop-in supports it, and transients stored by hooks are replayed because they belong to the committed result.
   - **Rolled back (known complete):** nothing, because the shared cache was never written.
   - **Anything else (uncertain commit, rollback failure, process death):** recorded keys are deleted but nothing is replayed.
   - The same logic runs from the `shutdown` action at the earliest priority, ahead of WordPress's own shutdown handlers (which would otherwise call `wp_cache_close()` on the private cache), and from a late shutdown function as a backstop, if a fatal error or timeout skips `finally`. Each invalidation step is isolated, so one failing hook does not stop the rest.
   - Transients that existed before the transaction are readable inside it (read-only read-through to the installed cache), so hook code that reads, changes and writes one works. Other cache-only custom groups are not visible inside the transaction and are dropped afterwards.
3. **Receipts in the database** (`ReceiptStore`, table `{prefix}taipb_receipts`, schema version 2). Whenever the schema is installed, new receipts are rows, not transients, so they commit or roll back with the page and are never evicted. They keep the 3600 s lifetime, one-time consumption, and an expiry prune in the daily cron. Receipts created before the table existed are still read from the shared cache during a draft transaction, and consuming one is applied to the shared cache after commit. Upgrading from schema 1 creates the table on the next enabled request.
4. **Runtime probe** (`ObjectCacheQuarantine::probe`). Before every persistent-cache write the probe exercises set, get, add, replace, incr, decr, delete, set/get/add/delete_multiple and flush_group inside the swap, checks that deletes and the group flush were recorded for invalidation and that no unimplemented cache method was called, then proves nothing reached the installed cache and that real entries survived the group flush and the multiple-delete. If anything fails, the write is refused with the earlier message and nothing is changed.

Why not non-persistent groups, as first proposed: `wp_cache_add_non_persistent_groups()` is optional for drop-ins, must be registered before a group is first used, and cannot cover groups already warmed in the request. Swapping the global needs only the standard function-to-global routing that the probe verifies.

## Verification

Performed (disposable WordPress 7.2, PHP 8.3, MySQL 8.4, synthetic data) with `tests/fixtures/persistent-object-cache.php` installed as `object-cache.php`. It is a stand-in that follows the standard cache API, keeps its state in a file shared between PHP processes, and keeps an in-request copy of entries like the Redis and Memcached drop-ins do.

- The 51 existing integration checks pass with the stand-in active and with no external cache, each with Extended absent, present with revisions off and present with revisions on.
- `tests/integration/object-cache.php` (39 checks): a committed update is visible to a new request and the stale warm copy is gone; a failure injected after the write leaves the database and cache clean and the same request then retries; a rolled-back creation leaves no page and no cache entry; no receipt transient reaches the cache; while a second process holds an open transaction its uncommitted content is absent from the shared cache, and a reader that warms the cache then sees the commit with no manual invalidation; user meta changed in the transaction is not served stale; a transient stored by a hook survives a committed draft; a pre-table receipt consumed in the transaction is consumed in the shared cache; an open transaction that never reaches COMMIT or ROLLBACK is rolled back before the shared cache is restored, so later shutdown handlers cannot cache uncommitted rows; a hook sees a transient that existed before the draft and its update survives; the `shutdown` action restores the cache and invalidates ahead of `wp_cache_close()`; the real cache object is always restored.
- Negative controls (run by hand, not in the repo): with the quarantine disabled the open-transaction check fails; with the post-commit invalidation removed the committed-read check fails; with the shutdown hook removed the shutdown check fails.
- A drop-in whose functions bypass the global (simulated) is refused before any write. This case failed once during development, when a probe step flushed away the evidence of the leak. A unit test now pins it.
- Unit tests: the cache contract, swap and restore, key invalidation and transient replay after a commit, no invalidation after a certain rollback and no replay after an uncertain one, a failing hook not stopping later steps, shutdown idempotence and the probe in both directions. Schema 1 to 2 upgrade creates the table.

Also performed: the 51-check conversation suite and the 39-check `tests/integration/object-cache.php` suite pass against Redis Object Cache 3.1.1 and the Memcached drop-in 4.0.0 (the cache contents are inspected through the real server, see `tests/fixtures/cache-inspector.php`). The real Redis drop-in exposed one gap, now fixed: it calls `increment()`/`decrement()` on the cache object, which the quarantine cache lacked, so the startup probe correctly refused it.

Real-backend runs used the default configuration of each drop-in (Redis database 0, no compression, default serializer); the global-ignoring case only exists for the stand-in. The conversation suite ran with Extended absent only on Redis and Memcached; the stand-in covers the Extended variants.

Not performed: Predis, any managed-host drop-in, multi-node setups, eviction under memory pressure, multisite and `switch_to_blog`. Run `tests/integration/object-cache.php` with each real drop-in in a disposable fixture before relying on it.

## Remaining limits

- **Legacy receipts are consumed against the shared cache**, read forced past the in-request copy, but two concurrent transactions could still both consume a receipt that has no post, and only during the hour after upgrading from schema 1.
- **Invalidation is not atomic with COMMIT.** A reader that loaded the old row before COMMIT and stores it in the shared cache after the invalidation cannot be detected through the cache API. The shutdown fallback narrows the fatal-error case but does not remove the race, and the cache API gives no way to confirm a delete reached the server.
- A global `wp_cache_flush()` inside the transaction affects only the private cache. The plugin calls it only on rollback paths where nothing shared was written.
- Drop-ins that do not route `wp_cache_*` through `$wp_object_cache` are refused by the probe. A drop-in-specific method that `QuarantineCache` lacks returns false and is recorded; the probe exercises set, get, add, replace, incr, decr, delete, the multiple variants and flush_group inside the isolated cache and refuses the host if any call is recorded as unsupported or a delete/flush is not recorded for invalidation. A method the probe does not exercise but a hook calls later still degrades quietly to false (stale data is possible only if such a method is a write or delete path). The probe also requires the drop-in to fill the `found` argument of `get()`, because the transient read-through depends on it.
- Third-party side effects in hooks (mail, remote calls, external indexes) cannot be undone, as before. DB routers, proxies that split reads and writes, and implicit-commit hooks stay unsupported.
- `ProjectEditing` keeps its own persistent-cache refusal. It is a separate isolated-editing path and was not changed.

## Hosting

Which cache a managed host runs, and whether its `object-cache.php` routes through the global, was not verified. I could not find public documentation of WP Engine's drop-in. To qualify a host, copy the host's `wp-content/object-cache.php` into a disposable fixture (never a live site) and run both integration suites against it, or run the probe on a staging site. Treat a probe refusal as a support gap, not a bug.
