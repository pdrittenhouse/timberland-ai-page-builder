<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/** Request-local object cache implementing the WordPress cache API. Used only while ObjectCacheQuarantine is active. */
final class QuarantineCache
{
    /** @var array<string,array<string,mixed>> */
    private array $cache = [];
    /** @var array<string,true> */
    private array $global = [];
    private string $prefix = '';
    /** @var array<string,array{group:string,key:string,deleted:bool,value:mixed,expire:int}> every entry written or deleted, for invalidation after commit */
    private array $touched = [];
    /** @var array<string,true> */
    private array $flushedGroups = [];
    private bool $flushedAll = false;
    /** @var list<string> methods a drop-in called that this class does not implement */
    private array $unsupported = [];
    /** Statistics properties some tools read from the global; always zero while isolated. */
    public int $cache_hits = 0;
    public int $cache_misses = 0;

    public function __construct()
    {
        $this->prefix = is_multisite() ? get_current_blog_id() . ':' : '';
        // Core's global groups, so multisite keys are not prefixed per site.
        $this->add_global_groups(['blog-details', 'blog-id-cache', 'blog-lookup', 'global-posts', 'networks', 'sites', 'site-details',
            'site-options', 'site-transient', 'users', 'userlogins', 'useremail', 'userslugs', 'user_meta', 'usermeta', 'signups', 'site-queue']);
    }

    /** @return list<array{group:string,key:string,deleted:bool,value:mixed,expire:int}> */
    public function touched(): array
    {
        return array_values($this->touched);
    }

    /** @return list<string> */
    public function flushedGroups(): array
    {
        return array_keys($this->flushedGroups);
    }

    /** @return list<string> names of methods called on the cache that it does not implement; the probe refuses the host if any */
    public function unsupportedCalls(): array
    {
        return array_values($this->unsupported);
    }

    public function flushedAll(): bool
    {
        return $this->flushedAll;
    }

    private function record(string $group, string $key, bool $deleted, $value = null, int $expire = 0): void
    {
        $keep = in_array($group, ['transient', 'site-transient'], true) && !$deleted;
        $this->touched[$this->scope($group) . "\0" . $key] = [
            'group' => $group, 'key' => $key, 'deleted' => $deleted, 'value' => $keep ? $value : null, 'expire' => $expire,
        ];
    }

    private function group(?string $group): string
    {
        return '' === (string) $group ? 'default' : (string) $group;
    }

    private function scope(string $group): string
    {
        return isset($this->global[$group]) ? $group : $this->prefix . $group;
    }

    /** @param string|string[] $groups */
    public function add_global_groups($groups): void
    {
        foreach ((array) $groups as $g) {
            $this->global[(string) $g] = true;
        }
    }

    public function add_non_persistent_groups($groups): void
    {
    }

    public function add($key, $data, $group = 'default', $expire = 0): bool
    {
        if (wp_suspend_cache_addition() || $this->exists($key, $group)) {
            return false;
        }
        return $this->set($key, $data, $group, $expire);
    }

    public function add_multiple(array $data, $group = '', $expire = 0): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $out[$k] = $this->add($k, $v, $group, $expire);
        }
        return $out;
    }

    public function replace($key, $data, $group = 'default', $expire = 0): bool
    {
        return $this->exists($key, $group) && $this->set($key, $data, $group, $expire);
    }

    public function set($key, $data, $group = 'default', $expire = 0): bool
    {
        if (!is_int($key) && !is_string($key) || '' === (string) $key) {
            return false;
        }
        $group = $this->group($group);
        $this->cache[$this->scope($group)][(string) $key] = is_object($data) ? clone $data : $data;
        $this->record($group, (string) $key, false, $data, (int) $expire);
        return true;
    }

    public function set_multiple(array $data, $group = '', $expire = 0): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $out[$k] = $this->set($k, $v, $group, $expire);
        }
        return $out;
    }

    public function get($key, $group = 'default', $force = false, &$found = null)
    {
        $scope = $this->scope($this->group($group));
        if (isset($this->cache[$scope]) && array_key_exists((string) $key, $this->cache[$scope])) {
            $found = true;
            $v = $this->cache[$scope][(string) $key];
            return is_object($v) ? clone $v : $v;
        }
        $group = $this->group($group);
        // Transients exist only in a persistent cache, so a hook that reads one must see it. Read-only: never copied in, so it can neither
        // leak back out nor mask a later invalidation. A key this transaction wrote or deleted never reads through.
        $shared = $this->sharedTransientHit($group, (string) $key);
        if ($shared !== null) {
            $found = true;
            return $shared[0];
        }
        $found = false;
        return false;
    }

    public function get_multiple($keys, $group = 'default', $force = false): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $this->get($k, $group, $force);
        }
        return $out;
    }

    public function delete($key, $group = 'default', $deprecated = false): bool
    {
        $group = $this->group($group);
        $scope = $this->scope($group);
        // Recorded even when absent here: the entry may exist in the shared cache, which this transaction cannot see.
        $this->record($group, (string) $key, true);
        if (!isset($this->cache[$scope]) || !array_key_exists((string) $key, $this->cache[$scope])) {
            return false;
        }
        unset($this->cache[$scope][(string) $key]);
        return true;
    }

    public function delete_multiple(array $keys, $group = ''): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $this->delete($k, $group);
        }
        return $out;
    }

    public function incr($key, $offset = 1, $group = 'default')
    {
        return $this->step($key, (int) $offset, $group);
    }

    public function decr($key, $offset = 1, $group = 'default')
    {
        return $this->step($key, -(int) $offset, $group);
    }

    /** Alias used by drop-ins that name the methods increment()/decrement(). */
    public function increment($key, $offset = 1, $group = 'default')
    {
        return $this->incr($key, $offset, $group);
    }

    public function decrement($key, $offset = 1, $group = 'default')
    {
        return $this->decr($key, $offset, $group);
    }

    private function step($key, int $by, $group)
    {
        if (!$this->exists($key, $group)) {
            return false;
        }
        $value = $this->get($key, $group);
        $new = max(0, (is_numeric($value) ? (int) $value : 0) + $by);
        $this->set($key, $new, $group);
        return $new;
    }

    public function flush(): bool
    {
        $this->flushedAll = true;
        $this->cache = [];
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    /** Drop-in specific methods a shutdown or hook might call on the global: harmless no-ops while isolated. */
    public function __call(string $name, array $args)
    {
        $this->unsupported[$name] = $name;
        return false;
    }

    public function flush_runtime(): bool
    {
        return $this->flush();
    }

    public function flush_group($group): bool
    {
        $this->flushedGroups[$this->group($group)] = true;
        unset($this->cache[$this->scope($this->group($group))]);
        return true;
    }

    public function switch_to_blog($blogId): void
    {
        $this->prefix = is_multisite() ? (int) $blogId . ':' : '';
    }

    public function reset(): void
    {
        foreach (array_keys($this->cache) as $scope) {
            if (!isset($this->global[$scope])) {
                unset($this->cache[$scope]);
            }
        }
    }

    public function stats(): void
    {
    }

    private function exists($key, $group): bool
    {
        $scope = $this->scope($this->group($group));
        if (isset($this->cache[$scope]) && array_key_exists((string) $key, $this->cache[$scope])) {
            return true;
        }
        return $this->sharedTransientHit($this->group($group), (string) $key) !== null;
    }

    /** @return array{0:mixed}|null the value in a transient group of the installed cache for a key this transaction has not touched, else null */
    private function sharedTransientHit(string $group, string $key): ?array
    {
        if (!in_array($group, ['transient', 'site-transient'], true) || isset($this->touched[$this->scope($group) . "\0" . $key])) {
            return null;
        }
        [$hit, $value] = ObjectCacheQuarantine::peekOriginal($key, $group);
        return $hit ? [$value] : null;
    }
}
