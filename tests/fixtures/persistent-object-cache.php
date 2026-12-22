<?php
/**
 * TEST STAND-IN for a persistent object cache drop-in (Redis/Memcached behave the same way at the API level): copy to wp-content/object-cache.php
 * of a DISPOSABLE fixture only. State lives in a shared file (TAIPB_TEST_CACHE_FILE) under flock, so it survives the request and is visible to
 * concurrent PHP processes, like an external cache server. It follows the standard cache API and honors non-persistent groups. Not a production cache.
 */
if (!defined('ABSPATH')) {
    exit;
}

class WP_Object_Cache
{
    private string $file;
    private array $global = [];
    private array $nonPersistent = [];
    private array $local = [];
    /** In-request copy of entries fetched or written, as the Redis and Memcached drop-ins keep. A stale copy here survives until deleted. */
    private array $runtime = [];
    private string $prefix = '';

    public function __construct()
    {
        $this->file = defined('TAIPB_TEST_CACHE_FILE') ? TAIPB_TEST_CACHE_FILE : sys_get_temp_dir() . '/taipb-test-object-cache.bin';
        $this->prefix = is_multisite() ? get_current_blog_id() . ':' : '';
    }

    private function k(string $key, string $group): string
    {
        $group = '' === $group ? 'default' : $group;
        return (isset($this->global[$group]) ? '' : $this->prefix) . $group . '|' . $key;
    }

    private function persistent(string $group): bool
    {
        return !isset($this->nonPersistent['' === $group ? 'default' : $group]);
    }

    private function with(callable $fn)
    {
        $h = fopen($this->file, 'c+');
        flock($h, LOCK_EX);
        $raw = stream_get_contents($h);
        $data = '' === $raw ? [] : unserialize($raw);
        $result = $fn($data);
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, serialize($data));
        flock($h, LOCK_UN);
        fclose($h);
        return $result;
    }

    public function dump(): array
    {
        return $this->with(static fn(array &$d) => $d);
    }

    public function add($key, $data, $group = 'default', $expire = 0): bool
    {
        if (wp_suspend_cache_addition() || $this->get($key, $group, true, $f) !== false || $f) {
            return false;
        }
        return $this->set($key, $data, $group, $expire);
    }

    public function set($key, $data, $group = 'default', $expire = 0): bool
    {
        $k = $this->k((string) $key, (string) $group);
        $data = is_object($data) ? clone $data : $data;
        if (!$this->persistent((string) $group)) {
            $this->local[$k] = $data;
            return true;
        }
        $this->with(static function (array &$d) use ($k, $data): void { $d[$k] = $data; });
        $this->runtime[$k] = $data;
        return true;
    }

    public function replace($key, $data, $group = 'default', $expire = 0): bool
    {
        $this->get($key, $group, true, $found);
        return $found && $this->set($key, $data, $group, $expire);
    }

    public function get($key, $group = 'default', $force = false, &$found = null)
    {
        $k = $this->k((string) $key, (string) $group);
        if ($this->persistent((string) $group) && !$force && array_key_exists($k, $this->runtime)) {
            $found = true;
            return is_object($this->runtime[$k]) ? clone $this->runtime[$k] : $this->runtime[$k];
        }
        $store = $this->persistent((string) $group) ? $this->with(static fn(array &$d) => $d) : $this->local;
        $found = array_key_exists($k, $store);
        if (!$found) {
            unset($this->runtime[$k]);
            return false;
        }
        if ($this->persistent((string) $group)) {
            $this->runtime[$k] = $store[$k];
        }
        return is_object($store[$k]) ? clone $store[$k] : $store[$k];
    }

    public function delete($key, $group = 'default', $deprecated = false): bool
    {
        $k = $this->k((string) $key, (string) $group);
        unset($this->runtime[$k]);
        if (!$this->persistent((string) $group)) {
            $had = array_key_exists($k, $this->local);
            unset($this->local[$k]);
            return $had;
        }
        return $this->with(static function (array &$d) use ($k): bool {
            $had = array_key_exists($k, $d);
            unset($d[$k]);
            return $had;
        });
    }

    public function incr($key, $offset = 1, $group = 'default')
    {
        $v = $this->get($key, $group, true, $f);
        return $f ? $this->bump($key, max(0, (int) $v + (int) $offset), $group) : false;
    }

    public function decr($key, $offset = 1, $group = 'default')
    {
        $v = $this->get($key, $group, true, $f);
        return $f ? $this->bump($key, max(0, (int) $v - (int) $offset), $group) : false;
    }

    private function bump($key, int $n, $group): int
    {
        $this->set($key, $n, $group);
        return $n;
    }

    public function flush(): bool
    {
        $this->local = [];
        $this->runtime = [];
        $this->with(static function (array &$d): void { $d = []; });
        return true;
    }

    public function flush_group($group): bool
    {
        $needle = '' === $group ? 'default|' : $group . '|';
        foreach (array_keys($this->runtime) as $rk) {
            if (str_contains($rk, $needle)) {
                unset($this->runtime[$rk]);
            }
        }
        $this->with(function (array &$d) use ($needle): void {
            foreach (array_keys($d) as $k) {
                if (str_contains($k, $needle)) {
                    unset($d[$k]);
                }
            }
        });
        return true;
    }

    public function add_global_groups($groups): void
    {
        foreach ((array) $groups as $g) {
            $this->global[$g] = true;
        }
    }

    public function add_non_persistent_groups($groups): void
    {
        foreach ((array) $groups as $g) {
            $this->nonPersistent[$g] = true;
        }
    }

    public function switch_to_blog($id): void
    {
        $this->prefix = is_multisite() ? (int) $id . ':' : '';
    }

    public function reset(): void
    {
        $this->local = [];
        $this->runtime = [];
    }
}

/** A drop-in that ignores the global (some function-style caches do) is simulated with TAIPB_TEST_CACHE_IGNORES_GLOBAL. */
function taipb_test_cache()
{
    static $own = null;
    if (defined('TAIPB_TEST_CACHE_IGNORES_GLOBAL') && TAIPB_TEST_CACHE_IGNORES_GLOBAL) {
        return $own ??= new WP_Object_Cache();
    }
    return $GLOBALS['wp_object_cache'];
}
function wp_cache_init(): void { $GLOBALS['wp_object_cache'] = new WP_Object_Cache(); }
function wp_cache_add($k, $d, $g = '', $e = 0) { return taipb_test_cache()->add($k, $d, $g, $e); }
function wp_cache_add_multiple(array $data, $g = '', $e = 0) { $o = []; foreach ($data as $k => $v) { $o[$k] = wp_cache_add($k, $v, $g, $e); } return $o; }
function wp_cache_replace($k, $d, $g = '', $e = 0) { return taipb_test_cache()->replace($k, $d, $g, $e); }
function wp_cache_set($k, $d, $g = '', $e = 0) { return taipb_test_cache()->set($k, $d, $g, $e); }
function wp_cache_set_multiple(array $data, $g = '', $e = 0) { $o = []; foreach ($data as $k => $v) { $o[$k] = wp_cache_set($k, $v, $g, $e); } return $o; }
function wp_cache_get($k, $g = '', $force = false, &$found = null) { return taipb_test_cache()->get($k, $g, $force, $found); }
function wp_cache_get_multiple($keys, $g = '', $force = false) { $o = []; foreach ($keys as $k) { $o[$k] = wp_cache_get($k, $g, $force); } return $o; }
function wp_cache_delete($k, $g = '') { return taipb_test_cache()->delete($k, $g); }
function wp_cache_delete_multiple(array $keys, $g = '') { $o = []; foreach ($keys as $k) { $o[$k] = wp_cache_delete($k, $g); } return $o; }
function wp_cache_incr($k, $o = 1, $g = '') { return taipb_test_cache()->incr($k, $o, $g); }
function wp_cache_decr($k, $o = 1, $g = '') { return taipb_test_cache()->decr($k, $o, $g); }
function wp_cache_flush() { return taipb_test_cache()->flush(); }
function wp_cache_flush_runtime() { return taipb_test_cache()->reset(); }
function wp_cache_flush_group($g) { return taipb_test_cache()->flush_group($g); }
function wp_cache_supports($feature) { return in_array($feature, ['add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group'], true); }
function wp_cache_close() { return true; }
function wp_cache_add_global_groups($g) { taipb_test_cache()->add_global_groups($g); }
function wp_cache_add_non_persistent_groups($g) { taipb_test_cache()->add_non_persistent_groups($g); }
function wp_cache_switch_to_blog($id) { taipb_test_cache()->switch_to_blog($id); }
function wp_cache_reset() { _deprecated_function(__FUNCTION__, '3.5.0', 'wp_cache_switch_to_blog()'); taipb_test_cache()->reset(); }
