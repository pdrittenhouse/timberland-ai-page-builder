<?php

namespace TimberlandAIPageBuilder\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\{ObjectCacheQuarantine, QuarantineCache};

final class ObjectCacheQuarantineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('is_multisite')->justReturn(false);
        Functions\when('wp_suspend_cache_addition')->justReturn(false);
        $GLOBALS['wpdb'] = new class {
            public array $queries = [];
            public $dbh = null;
            public function query($q) { $this->queries[] = $q; return 0; }
        };
        Functions\when('_count_posts_cache_key')->justReturn('posts-page');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_object_cache'], $GLOBALS['wpdb']);
        Monkey\tearDown();
        parent::tearDown();
    }

    /** Routes wp_cache_* through the global, as every standard drop-in does. */
    private function routeThroughGlobal(): void
    {
        Functions\when('wp_cache_set')->alias(fn($k, $v, $g = '', $e = 0) => $GLOBALS['wp_object_cache']->set($k, $v, $g, $e));
        Functions\when('wp_cache_get')->alias(fn($k, $g = '', $f = false, &$found = null) => $GLOBALS['wp_object_cache']->get($k, $g, $f, $found));
        Functions\when('wp_cache_delete')->alias(fn($k, $g = '') => $GLOBALS['wp_object_cache']->delete($k, $g));
        Functions\when('wp_cache_add')->alias(fn($k, $v, $g = '', $e = 0) => $GLOBALS['wp_object_cache']->add($k, $v, $g, $e));
        Functions\when('wp_cache_replace')->alias(fn($k, $v, $g = '', $e = 0) => $GLOBALS['wp_object_cache']->replace($k, $v, $g, $e));
        Functions\when('wp_cache_incr')->alias(fn($k, $o = 1, $g = '') => $GLOBALS['wp_object_cache']->incr($k, $o, $g));
        Functions\when('wp_cache_decr')->alias(fn($k, $o = 1, $g = '') => $GLOBALS['wp_object_cache']->decr($k, $o, $g));
        Functions\when('wp_cache_set_multiple')->alias(fn($d, $g = '', $e = 0) => $GLOBALS['wp_object_cache']->set_multiple($d, $g, $e));
        Functions\when('wp_cache_get_multiple')->alias(fn($k, $g = '', $f = false) => $GLOBALS['wp_object_cache']->get_multiple($k, $g, $f));
        Functions\when('wp_cache_add_multiple')->alias(fn($d, $g = '', $e = 0) => $GLOBALS['wp_object_cache']->add_multiple($d, $g, $e));
        Functions\when('wp_cache_delete_multiple')->alias(fn($k, $g = '') => $GLOBALS['wp_object_cache']->delete_multiple($k, $g));
        Functions\when('wp_cache_supports')->justReturn(true);
        Functions\when('wp_cache_flush_group')->alias(fn($g) => $GLOBALS['wp_object_cache']->flush_group($g));
    }

    private function sharedCache(): object
    {
        return new class {
            public array $data = [];
            public function set($k, $v, $g = '', $e = 0): bool { $this->data[$g . '|' . $k] = $v; return true; }
            public function get($k, $g = '', $f = false, &$found = null) { $found = isset($this->data[$g . '|' . $k]); return $this->data[$g . '|' . $k] ?? false; }
            public function delete($k, $g = ''): bool { unset($this->data[$g . '|' . $k]); return true; }
            public function __call($n, $a) { return false; }
        };
    }

    public function test_quarantine_cache_follows_the_core_contract(): void
    {
        $c = new QuarantineCache();
        self::assertFalse($c->get('a', 'g', false, $found));
        self::assertFalse($found);
        self::assertTrue($c->add('a', 1, 'g'));
        self::assertFalse($c->add('a', 2, 'g'));
        self::assertSame(1, $c->get('a', 'g', false, $found));
        self::assertTrue($found);
        self::assertFalse($c->replace('missing', 1, 'g'));
        self::assertTrue($c->replace('a', 5, 'g'));
        self::assertSame(7, $c->incr('a', 2, 'g'));
        self::assertSame(0, $c->decr('a', 99, 'g'));
        self::assertFalse($c->incr('missing', 1, 'g'));
        // Drop-ins such as Redis Object Cache call increment()/decrement().
        $c->set('n', 1, 'g');
        self::assertSame(3, $c->increment('n', 2, 'g'));
        self::assertSame(2, $c->decrement('n', 1, 'g'));
        $obj = new \stdClass();
        $obj->v = 1;
        $c->set('o', $obj, 'g');
        $obj->v = 2;
        self::assertSame(1, $c->get('o', 'g')->v, 'objects are stored by copy, as in core');
        self::assertTrue($c->delete('a', 'g'));
        self::assertFalse($c->delete('a', 'g'));
        $c->flush_group('g');
        self::assertFalse($c->get('o', 'g', false, $found));
        self::assertFalse($found);
    }

    public function test_writes_inside_never_reach_the_installed_cache_and_it_is_restored(): void
    {
        $real = $this->sharedCache();
        $real->set('k', 'committed', 'posts');
        $GLOBALS['wp_object_cache'] = $real;
        $this->routeThroughGlobal();
        Functions\when('clean_post_cache')->justReturn(null);

        ObjectCacheQuarantine::enter();
        self::assertNotSame($real, $GLOBALS['wp_object_cache']);
        self::assertFalse(wp_cache_get('k', 'posts'), 'reads inside do not see the shared cache, so they come from the database');
        wp_cache_set('k', 'uncommitted', 'posts');
        self::assertSame('uncommitted', wp_cache_get('k', 'posts'));
        ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::ROLLED_BACK);
        ObjectCacheQuarantine::leave(42);

        self::assertSame($real, $GLOBALS['wp_object_cache']);
        self::assertSame('committed', $real->data['posts|k'], 'the shared cache is untouched');
    }

    public function test_every_touched_key_is_dropped_from_the_shared_cache_after_a_commit(): void
    {
        $real = $this->sharedCache();
        $GLOBALS['wp_object_cache'] = $real;
        $this->routeThroughGlobal();
        Functions\when('clean_post_cache')->justReturn(null);
        ObjectCacheQuarantine::enter();
        wp_cache_set('77', 'meta', 'post_meta');
        wp_cache_set('1', 'um', 'user_meta');
        wp_cache_set('alloptions', [], 'options');
        wp_cache_set('hook_tr', 'kept', 'transient', 600);
        wp_cache_delete('consumed', 'transient');
        $deleted = [];
        $set = [];
        Functions\when('wp_cache_delete')->alias(function ($k, $g = '') use (&$deleted) { $deleted[] = $g . '|' . $k; return true; });
        Functions\when('wp_cache_set')->alias(function ($k, $v, $g = '', $e = 0) use (&$set) { $set[$g . '|' . $k] = [$v, $e]; return true; });
        ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::COMMITTED);
        ObjectCacheQuarantine::leave(5);
        foreach (['post_meta|77', 'user_meta|1', 'options|alloptions', 'transient|hook_tr', 'transient|consumed', 'counts|posts-page'] as $expected) {
            self::assertContains($expected, $deleted);
        }
        self::assertSame(['transient|hook_tr' => ['kept', 600]], $set, 'a committed hook transient is replayed; the consumed one stays deleted');
    }

    public function test_a_certain_rollback_needs_no_invalidation_and_an_uncertain_one_does_not_replay(): void
    {
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        $this->routeThroughGlobal();
        $calls = [];
        Functions\when('clean_post_cache')->alias(function () use (&$calls) { $calls[] = 'clean'; });
        ObjectCacheQuarantine::enter();
        wp_cache_set('k', 'v', 'transient', 60);
        Functions\when('wp_cache_delete')->alias(function ($k, $g = '') use (&$calls) { $calls[] = "del $g|$k"; return true; });
        Functions\when('wp_cache_set')->alias(function () use (&$calls) { $calls[] = 'set'; return true; });
        ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::ROLLED_BACK);
        ObjectCacheQuarantine::leave(5);
        self::assertSame([], $calls, 'the shared cache was never written, so nothing is touched');

        ObjectCacheQuarantine::enter();
        $GLOBALS['wp_object_cache']->set('k', 'v', 'transient', 60);
        ObjectCacheQuarantine::leave(5); // outcome unknown, e.g. COMMIT failed or the process died
        self::assertSame([], $GLOBALS['wpdb']->queries, 'never goes through wpdb::query(), which can end the request on a dead connection');
        self::assertContains('del transient|k', $calls);
        self::assertNotContains('set', $calls, 'an uncertain outcome never replays writes');
    }

    public function test_leave_is_safe_twice_and_one_failing_step_does_not_stop_the_rest(): void
    {
        $real = $this->sharedCache();
        $GLOBALS['wp_object_cache'] = $real;
        $this->routeThroughGlobal();
        Functions\when('clean_post_cache')->alias(function () { throw new \RuntimeException('hook failed'); });
        ObjectCacheQuarantine::enter();
        wp_cache_set('a', 1, 'posts');
        $deleted = [];
        Functions\when('wp_cache_delete')->alias(function ($k, $g = '') use (&$deleted) { $deleted[] = $g . '|' . $k; return true; });
        ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::COMMITTED);
        $log = ini_set('error_log', sys_get_temp_dir() . '/taipb-test-error.log');
        ObjectCacheQuarantine::leave(9);
        ObjectCacheQuarantine::leave(9);
        ini_set('error_log', (string) $log);
        self::assertSame($real, $GLOBALS['wp_object_cache']);
        self::assertContains('posts|a', $deleted, 'later steps ran after the failing hook');
        self::assertFalse(ObjectCacheQuarantine::active());
    }

    public function test_probe_accepts_a_cache_that_routes_through_the_global(): void
    {
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        $this->routeThroughGlobal();
        self::assertTrue(ObjectCacheQuarantine::probe());
        self::assertSame([], $GLOBALS['wp_object_cache']->data, 'the probe leaves no sentinel behind');
    }

    /** @dataProvider unsupportedRouting */
    public function test_probe_refuses_a_drop_in_whose_write_path_uses_a_method_the_quarantine_lacks(string $function, callable $route, string $name = ''): void
    {
        // Regression (review 7): __call used to swallow such a call, so a delete or flush that never reached the private cache passed the probe.
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        $this->routeThroughGlobal();
        Functions\when($function)->alias($route);
        self::assertFalse(ObjectCacheQuarantine::probe());
        if ('delete' !== $name) { // when delete itself is broken the probe cannot clean up either
            self::assertSame([], $GLOBALS['wp_object_cache']->data, 'a refused probe leaves no entry in the installed cache');
        }
    }

    public static function unsupportedRouting(): array
    {
        return [
            'delete' => ['wp_cache_delete', fn($k, $g = '') => $GLOBALS['wp_object_cache']->remove($k, $g), 'delete'],
            'delete_multiple' => ['wp_cache_delete_multiple', fn($k, $g = '') => $GLOBALS['wp_object_cache']->remove_many($k, $g)],
            'decr' => ['wp_cache_decr', fn($k, $o = 1, $g = '') => $GLOBALS['wp_object_cache']->decrease($k, $o, $g)],
            'flush_group' => ['wp_cache_flush_group', fn($g) => $GLOBALS['wp_object_cache']->flush_a_group($g)],
            // Behaviour is correct, but an unknown method is also called: only the unsupported-call rule can refuse these.
            'audited delete' => ['wp_cache_delete', fn($k, $g = '') => [$GLOBALS['wp_object_cache']->audit($k), $GLOBALS['wp_object_cache']->delete($k, $g)][1]],
            'audited delete_multiple' => ['wp_cache_delete_multiple', fn($k, $g = '') => [$GLOBALS['wp_object_cache']->audit($k), $GLOBALS['wp_object_cache']->delete_multiple($k, $g)][1]],
            'audited decr' => ['wp_cache_decr', fn($k, $o = 1, $g = '') => [$GLOBALS['wp_object_cache']->audit($k), $GLOBALS['wp_object_cache']->decr($k, $o, $g)][1]],
            'audited flush_group' => ['wp_cache_flush_group', fn($g) => [$GLOBALS['wp_object_cache']->audit($g), $GLOBALS['wp_object_cache']->flush_group($g)][1]],
        ];
    }

    public function test_quarantine_cache_reports_unknown_calls_and_tolerates_statistics_reads(): void
    {
        $c = new QuarantineCache();
        self::assertSame([], $c->unsupportedCalls());
        self::assertFalse($c->mystery(1));
        self::assertSame(['mystery'], $c->unsupportedCalls());
        self::assertSame(0, $c->cache_hits + $c->cache_misses);
    }

    public function test_probe_refuses_a_cache_that_ignores_the_global(): void
    {
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        $own = $this->sharedCache();
        Functions\when('wp_cache_set')->alias(fn($k, $v, $g = '', $e = 0) => $own->set($k, $v, $g, $e));
        Functions\when('wp_cache_get')->alias(fn($k, $g = '', $f = false, &$found = null) => $own->get($k, $g, $f, $found));
        Functions\when('wp_cache_delete')->alias(fn($k, $g = '') => $own->delete($k, $g));
        Functions\when('wp_cache_add')->alias(fn($k, $v, $g = '', $e = 0) => $own->set($k, $v, $g, $e));
        Functions\when('wp_cache_replace')->alias(fn($k, $v, $g = '', $e = 0) => $own->set($k, $v, $g, $e));
        Functions\when('wp_cache_incr')->alias(fn($k, $o = 1, $g = '') => 2);
        Functions\when('wp_cache_set_multiple')->alias(fn($d, $g = '', $e = 0) => []);
        Functions\when('wp_cache_get_multiple')->alias(fn($k, $g = '', $f = false) => []);
        Functions\when('wp_cache_add_multiple')->alias(fn($d, $g = '', $e = 0) => []);
        Functions\when('wp_cache_delete_multiple')->alias(fn($k, $g = '') => []);
        Functions\when('wp_cache_supports')->justReturn(false);
        self::assertFalse(ObjectCacheQuarantine::probe(), 'a cache whose functions bypass the global cannot be isolated');
        self::assertSame([], $own->data, 'the probe removed every entry it wrote to the installed cache');
    }

    public function test_probe_refuses_a_global_ignoring_cache_even_when_it_supports_flush_group(): void
    {
        // Regression: flushing the sentinel group inside the swap once erased the evidence of a leak and let this cache pass.
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        $own = $this->sharedCache();
        Functions\when('wp_cache_set')->alias(fn($k, $v, $g = '', $e = 0) => $own->set($k, $v, $g, $e));
        Functions\when('wp_cache_get')->alias(fn($k, $g = '', $f = false, &$found = null) => $own->get($k, $g, $f, $found));
        Functions\when('wp_cache_delete')->alias(fn($k, $g = '') => $own->delete($k, $g));
        Functions\when('wp_cache_add')->alias(fn($k, $v, $g = '', $e = 0) => $own->set($k, $v, $g, $e));
        Functions\when('wp_cache_replace')->alias(fn($k, $v, $g = '', $e = 0) => $own->set($k, $v, $g, $e));
        Functions\when('wp_cache_incr')->alias(fn($k, $o = 1, $g = '') => 2);
        Functions\when('wp_cache_set_multiple')->alias(fn($d, $g = '', $e = 0) => []);
        Functions\when('wp_cache_get_multiple')->alias(fn($k, $g = '', $f = false) => []);
        Functions\when('wp_cache_add_multiple')->alias(fn($d, $g = '', $e = 0) => []);
        Functions\when('wp_cache_delete_multiple')->alias(fn($k, $g = '') => []);
        Functions\when('wp_cache_supports')->justReturn(true);
        Functions\when('wp_cache_flush_group')->alias(function ($g) use ($own) {
            foreach (array_keys($own->data) as $k) {
                unset($own->data[$k]);
            }
            return true;
        });
        self::assertFalse(ObjectCacheQuarantine::probe());
    }

    public function test_shutdown_restore_is_hooked_ahead_of_wordpress_and_unhooked_on_leave(): void
    {
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        ObjectCacheQuarantine::enter();
        self::assertSame(PHP_INT_MIN, has_action('shutdown', [ObjectCacheQuarantine::class, 'leave']));
        $cache = $GLOBALS['wp_object_cache'];
        self::assertTrue($cache->close(), 'wp_cache_close() style calls made by shutdown handlers are harmless while isolated');
        self::assertFalse($cache->some_dropin_specific_method());
        ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::ROLLED_BACK);
        ObjectCacheQuarantine::leave();
        self::assertFalse(has_action('shutdown', [ObjectCacheQuarantine::class, 'leave']));
    }

    public function test_a_transient_that_existed_before_the_transaction_is_readable_inside_it(): void
    {
        $real = new class {
            public array $data = ['transient|counter' => 5];
            public function get($k, $g = '', $force = false, &$found = null) { $found = isset($this->data[$g . '|' . $k]); return $this->data[$g . '|' . $k] ?? false; }
            public function delete($k, $g = ''): bool { unset($this->data[$g . '|' . $k]); return true; }
            public function set($k, $v, $g = '', $e = 0): bool { $this->data[$g . '|' . $k] = $v; return true; }
        };
        $GLOBALS['wp_object_cache'] = $real;
        ObjectCacheQuarantine::enter();
        $cache = $GLOBALS['wp_object_cache'];
        self::assertSame(5, $cache->get('counter', 'transient'));
        $cache->set('counter', 6, 'transient', 60);
        self::assertSame(6, $cache->get('counter', 'transient'), 'what the transaction wrote shadows the shared value');
        $cache->delete('gone', 'transient');
        self::assertFalse($cache->get('gone', 'transient', false, $found));
        self::assertFalse($cache->get('counter', 'posts', false, $found), 'other groups never read through');
        self::assertSame(5, $real->data['transient|counter'], 'nothing was copied or written into the shared cache');
        ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::ROLLED_BACK);
        ObjectCacheQuarantine::leave();
    }

    public function test_add_replace_and_incr_see_a_transient_that_lives_in_the_shared_cache(): void
    {
        $real = new class {
            public array $data = ['transient|lock' => 1];
            public function get($k, $g = '', $force = false, &$found = null) { $found = isset($this->data[$g . '|' . $k]); return $this->data[$g . '|' . $k] ?? false; }
        };
        $GLOBALS['wp_object_cache'] = $real;
        ObjectCacheQuarantine::enter();
        $c = $GLOBALS['wp_object_cache'];
        self::assertFalse($c->add('lock', 2, 'transient', 60), 'a lock transient already held in the shared cache is not taken again');
        self::assertTrue($c->add('free', 1, 'transient', 60));
        self::assertTrue($c->replace('lock', 3, 'transient', 60));
        ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::ROLLED_BACK);
        ObjectCacheQuarantine::leave();
    }

    public function test_a_transient_consumed_twice_in_one_transaction_is_found_only_once(): void
    {
        $real = new class {
            public array $data = ['transient|r' => ['legacy' => true]];
            public function get($k, $g = '', $force = false, &$found = null) { $found = isset($this->data[$g . '|' . $k]); return $this->data[$g . '|' . $k] ?? false; }
        };
        $GLOBALS['wp_object_cache'] = $real;
        ObjectCacheQuarantine::enter();
        $c = $GLOBALS['wp_object_cache'];
        self::assertSame(['legacy' => true], $c->get('r', 'transient'));
        $c->delete('r', 'transient');
        self::assertFalse($c->get('r', 'transient', false, $found), 'a key this transaction deleted never reads through again');
        ObjectCacheQuarantine::outcome(ObjectCacheQuarantine::ROLLED_BACK);
        ObjectCacheQuarantine::leave();
    }

    public function test_a_dead_or_unusable_connection_cannot_stop_the_restore(): void
    {
        $real = $this->sharedCache();
        $GLOBALS['wp_object_cache'] = $real;
        $this->routeThroughGlobal();
        Functions\when('clean_post_cache')->justReturn(null);
        $GLOBALS['wpdb']->dbh = (new \ReflectionClass(\mysqli::class))->newInstanceWithoutConstructor(); // an unusable handle: mysqli_query throws
        ObjectCacheQuarantine::enter();
        wp_cache_set('k', 'v', 'posts');
        $log = ini_set('error_log', sys_get_temp_dir() . '/taipb-test-error.log');
        ObjectCacheQuarantine::leave(3); // outcome unknown
        ini_set('error_log', (string) $log);
        self::assertSame($real, $GLOBALS['wp_object_cache'], 'the real cache is restored even though ROLLBACK could not run');
        self::assertFalse(ObjectCacheQuarantine::active());
    }
}
