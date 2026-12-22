# Persistent object cache and conversation draft writes

**Status:** implemented and verified against a stand-in persistent cache. **Not yet verified against Redis, Memcached or any host's real drop-in** (see Verification and Hosting).

## The problem

A draft write runs in one database transaction. Rollback undoes rows but not cache writes. With a persistent object cache, WordPress writes posts, post meta, options and transients to the cache before `COMMIT`, so other requests could read uncommitted data and a rollback would leave it behind. Transients also live only in the cache when a persistent cache is active, so receipts were neither transactional nor safe from eviction.

## What was built

1. **Cache quarantine** (`ObjectCacheQuarantine`, `QuarantineCache`). When `wp_using_ext_object_cache()` is true, `DraftService` swaps the global `$wp_object_cache` for a private in-memory cache for the whole transaction. Every `wp_cache_*` call by core, ACF and hooks then reads the database and writes nowhere shared. Afterwards the original cache is restored untouched, and what the transaction changed is invalidated in it: the written post (`clean_post_cache`, which also advances the `last_changed` salts), post meta and options touched by hooks (recorded through core's `*_post_meta` and `*_option` actions), `alloptions`, `notoptions` and the page-count entry.
2. **Receipts in the database** (`ReceiptStore`, table `{prefix}taipb_receipts`, schema version 2). Inside a draft transaction new receipts are rows, so they commit or roll back with the page. They keep the 3600 s lifetime, one-time consumption and an expiry prune in the daily cron. Reads check the table first and fall back to the transient, so receipts from one-shot flows are unchanged. Upgrading from schema 1 creates the table on the next enabled request.
3. **Runtime probe** (`ObjectCacheQuarantine::probe`). Before every persistent-cache write the probe proves the swap isolates `wp_cache_*` calls from the installed cache. If it does not, the write is refused with the earlier message and nothing is changed.

Why not non-persistent groups, as first proposed: `wp_cache_add_non_persistent_groups()` is optional for drop-ins, must be registered before a group is first used, and cannot cover groups already warmed in the request. Swapping the global needs only the standard function-to-global routing that the probe verifies.

## Verification

Performed (disposable WordPress 7.2, PHP 8.3, MySQL 8.4, synthetic data) with `tests/fixtures/persistent-object-cache.php` installed as `object-cache.php`. It is a stand-in that follows the standard cache API and keeps its state in a file shared between PHP processes, so it behaves like an external cache server at the API level.

- The 51 existing integration checks pass with the stand-in active, and with no external cache, each with Extended absent, present with revisions off and present with revisions on.
- `tests/integration/object-cache.php` (25 checks): a committed update is visible to a fresh process and the warm stale copy is gone; a failure injected after the write leaves the database and cache clean and the same request then retries; a rolled-back creation leaves no page and no cache entry; no receipt transient reaches the cache; while a second process holds an open transaction, its uncommitted content is absent from the shared cache and other readers see the committed content; the real cache object is always restored.
- Negative control: with the quarantine disabled, the open-transaction check fails (the uncommitted content is in the shared cache).
- A drop-in whose functions bypass the global (simulated) is refused before any write.
- Unit tests for the cache, the swap and restore, the invalidation list and the probe. Schema 1 to 2 upgrade creates the table.

Not performed: Redis (phpredis, Predis), Memcached, any managed-host drop-in, multi-node setups, eviction under memory pressure, multisite. Run `tests/integration/object-cache.php` with each real drop-in in a disposable fixture before relying on it.

## Remaining limits

- A hook that writes other shared state inside the transaction (other posts' caches beyond post meta, user meta, terms, external services) is not tracked beyond `clean_post_cache` for the written post. Database rollback cannot undo third-party side effects, as before.
- Drop-ins that do not route `wp_cache_*` through `$wp_object_cache` are refused by the probe.
- DB routers, proxies that split reads and writes, and implicit-commit hooks stay unsupported.
- `ProjectEditing` keeps its own persistent-cache refusal. It is a separate isolated-editing path and was not changed.

## Hosting

Which cache a managed host runs, and whether its `object-cache.php` routes through the global, was not verified. I could not find public documentation of WP Engine's drop-in. To qualify a host, copy the host's `wp-content/object-cache.php` into a disposable fixture (never a live site) and run both integration suites against it, or run the probe on a staging site. Treat a probe refusal as a support gap, not a bug.
