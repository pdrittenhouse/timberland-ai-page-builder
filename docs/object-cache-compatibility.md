# Persistent object cache and conversation draft writes

**Status:** investigated, not solved. `DraftService` keeps refusing writes when `wp_using_ext_object_cache()` is true. Investigation covered `DraftService`, `GenerationReceipt`, `GuardedSave`, `HandoffRuntime` and WordPress core's option and cache code at the pinned WordPress version. No external cache was installed, so every claim below comes from code reading, not from a Redis or Memcached run.

## Why the guard exists (exact limitation)

A draft write runs inside one database transaction (`DraftService::persist`, savepoints, `HandoffRuntime::release_write_lock`). Database rollback undoes rows. It cannot undo cache writes. With a default per-request cache that does not matter, because the cache is discarded at the end of the request. With a persistent cache it breaks four assumptions:

1. **Uncommitted data is published.** `wp_update_post`, `update_post_meta` and `set_transient` write the post, its meta and the transient to the cache as they go, before `COMMIT`. Other requests can read those entries, which bypasses the isolation the transaction provides.
2. **Rollback leaves poison behind.** After `ROLLBACK`, the cache still holds the uncommitted post, meta, ACF values and receipt. `HandoffRuntime::reconcile_caches` calls `clean_post_cache()` and `wp_cache_flush()`. A flush is instance-wide, not atomic with the rollback, not reliable across nodes or replicas, and often restricted by hosts. It is not an acceptable per-draft repair. Anything read between the write and the cleanup stays wrong until evicted.
3. **Receipts move out of the database.** `GenerationReceipt::offer` stores the receipt in a transient. WordPress core stores transients only in the cache when an external cache is active (`option.php`, `wp_using_ext_object_cache()` branches). Receipts then survive rollback, escape the transaction, and can be evicted early under memory pressure. Eviction is fail-closed (enrollment refuses), but it makes drafts fail unpredictably.
4. **In-transaction rereads repopulate the cache.** `DraftService` calls `clean_post_cache()` then `get_post()` to verify the write. That reread writes the still uncommitted row back into a shared cache.

Direct SQL reads (`stored_post_content`, the locks, the request-key table) are already cache-independent. The gaps are the WordPress API calls and the transient.

`ProjectEditing` has the same guard for the same reasons and is out of scope here.

## Options considered

| Option | Verdict |
| --- | --- |
| Remove the guard and rely on `clean_post_cache` after rollback | Unsafe. Window for stale and dirty reads, and `wp_cache_flush` is not a safe repair. |
| After-commit invalidation of exact keys | Not atomic with commit. A crash between commit and invalidation leaves stale entries. Weaker than the next option. |
| **Quarantine cache groups during the transaction and store receipts in the database** | Recommended. See below. |
| Replace the transaction with a saga (compensating steps, idempotent request-key log) | Correct on any cache, but rewrites `GuardedSave` ledger semantics. Larger and riskier. Keep as fallback. |

## Recommended solution

1. Add a table (or reuse the request-key table) for receipts so `GenerationReceipt` no longer depends on transients. Preserves the 3600 s expiry and one-time semantics and makes receipts transactional.
2. During a draft transaction, mark the affected groups non-persistent with `wp_cache_add_non_persistent_groups()` (`posts`, `post_meta`, `options`, `alloptions`, `notoptions`, `transient`, `terms`, `term_relationships`, `counts`, `post_format_relationships`, `users`, `user_meta`, plus the post `last_changed` entries) and flush those groups' in-request copies first. Groups are restored after the transaction. After commit, invalidate the affected post and its `last_changed` so other nodes refetch.
3. Add a runtime capability probe that proves the active drop-in honors non-persistent groups: write a sentinel in a quarantined group, confirm a second PHP process cannot read it, and cache the verdict with the drop-in file hash. If the probe fails, keep refusing writes with today's message.
4. Keep the current guard as the default. Enable the new path only when the probe passes, and document the supported drop-ins.

The core API `wp_cache_add_non_persistent_groups()` is a no-op in WordPress's own cache and is only honored if the drop-in implements it. That is why step 3 is mandatory, not optional.

## Required tests

- Unit tests: group quarantine enter and exit, restore on exception, probe verdict handling with fake drop-ins that do and do not honor the groups.
- Two real PHP processes against Redis (Redis Object Cache with phpredis and with Predis) and Memcached: process A holds an open transaction after `wp_update_post`, process B reads the post, meta and receipt and must see only committed data.
- Fault injection: fail at each point in `DraftService` (after receipt, after `wp_insert_post`, at commit). Afterwards inspect the cache directly for leftover keys, and assert none remains and the retried request converges on one draft.
- Eviction: run Redis with a tiny `maxmemory` and `allkeys-lru`. Receipts must not depend on the cache.
- Multi-node: two web nodes sharing one cache and one database.
- Existing 51-check integration suite repeated with each drop-in, plus the "no probe, still refused" case.

## Hosting considerations

Not verified against any host. Before supporting a host, confirm which drop-in it installs, whether `wp_cache_add_non_persistent_groups` and `wp_cache_flush_group` are honored, whether Redis or Memcached is shared between sites or environments, and whether database proxies (ProxySQL, HyperDB, read replicas) or implicit-commit hooks sit in front of the connection. Those remain unsupported, as `conversation-foundation.md` states.

## Estimate

Roughly 3 to 5 days of implementation (receipt table, quarantine, probe, docs) and 2 to 3 days for the Redis and Memcached test harness and the multi-node run. The saga alternative is about 2 weeks. Decision needed from the owner: whether production Timberland hosts require this for Phase 1, or whether it can wait until a target host is chosen.
