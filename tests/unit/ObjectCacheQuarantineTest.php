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
        Functions\when('add_action')->justReturn(true);
        Functions\when('_count_posts_cache_key')->justReturn('posts-page');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp_object_cache']);
        Monkey\tearDown();
        parent::tearDown();
    }

    /** Routes wp_cache_* through the global, as every standard drop-in does. */
    private function routeThroughGlobal(): void
    {
        Functions\when('wp_cache_set')->alias(fn($k, $v, $g = '', $e = 0) => $GLOBALS['wp_object_cache']->set($k, $v, $g, $e));
        Functions\when('wp_cache_get')->alias(fn($k, $g = '', $f = false, &$found = null) => $GLOBALS['wp_object_cache']->get($k, $g, $f, $found));
        Functions\when('wp_cache_delete')->alias(fn($k, $g = '') => $GLOBALS['wp_object_cache']->delete($k, $g));
    }

    private function sharedCache(): object
    {
        return new class {
            public array $data = [];
            public function set($k, $v, $g = '', $e = 0): bool { $this->data[$g . '|' . $k] = $v; return true; }
            public function get($k, $g = '', $f = false, &$found = null) { $found = isset($this->data[$g . '|' . $k]); return $this->data[$g . '|' . $k] ?? false; }
            public function delete($k, $g = ''): bool { unset($this->data[$g . '|' . $k]); return true; }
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
        Functions\expect('clean_post_cache')->once()->with(42);

        ObjectCacheQuarantine::enter();
        self::assertNotSame($real, $GLOBALS['wp_object_cache']);
        self::assertFalse(wp_cache_get('k', 'posts'), 'reads inside do not see the shared cache, so they come from the database');
        wp_cache_set('k', 'uncommitted', 'posts');
        self::assertSame('uncommitted', wp_cache_get('k', 'posts'));
        ObjectCacheQuarantine::leave(42);

        self::assertSame($real, $GLOBALS['wp_object_cache']);
        self::assertSame('committed', $real->data['posts|k'], 'the shared cache is untouched');
    }

    public function test_changed_options_and_post_meta_are_invalidated_after_leaving(): void
    {
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        $this->routeThroughGlobal();
        ObjectCacheQuarantine::enter();
        ObjectCacheQuarantine::noteOption('some_option');
        ObjectCacheQuarantine::notePostMeta(1, 77);
        $deleted = [];
        Functions\when('wp_cache_delete')->alias(function ($k, $g = '') use (&$deleted) { $deleted[] = $g . '|' . $k; return true; });
        ObjectCacheQuarantine::leave();
        foreach (['options|some_option', 'options|notoptions', 'options|alloptions', 'post_meta|77', 'counts|posts-page'] as $expected) {
            self::assertContains($expected, $deleted);
        }
    }

    public function test_probe_accepts_a_cache_that_routes_through_the_global(): void
    {
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        $this->routeThroughGlobal();
        self::assertTrue(ObjectCacheQuarantine::probe());
        self::assertSame([], $GLOBALS['wp_object_cache']->data, 'the probe leaves no sentinel behind');
    }

    public function test_probe_refuses_a_cache_that_ignores_the_global(): void
    {
        $GLOBALS['wp_object_cache'] = $this->sharedCache();
        $own = $this->sharedCache();
        Functions\when('wp_cache_set')->alias(fn($k, $v, $g = '', $e = 0) => $own->set($k, $v, $g, $e));
        Functions\when('wp_cache_get')->alias(fn($k, $g = '', $f = false, &$found = null) => $own->get($k, $g, $f, $found));
        Functions\when('wp_cache_delete')->alias(fn($k, $g = '') => $own->delete($k, $g));
        self::assertFalse(ObjectCacheQuarantine::probe(), 'a cache whose functions bypass the global cannot be isolated');
    }
}
