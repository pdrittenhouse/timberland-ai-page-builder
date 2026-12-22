<?php
/**
 * TEST HELPER for tests/integration/object-cache.php: lists what is stored in the shared cache, whichever backend the disposable fixture uses.
 * Backend is chosen by the TAIPB_TEST_BACKEND constant (defined by the fixture's wp-config.php): standin | redis | memcached.
 * It reads the backend directly, never through the WordPress cache API, so it sees what other requests would see.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** @return array<string,string> raw key => raw stored value */
function taipb_cache_dump(): array
{
    $backend = defined('TAIPB_TEST_BACKEND') ? TAIPB_TEST_BACKEND : 'standin';
    if ($backend === 'standin') {
        return array_map(static fn($v) => serialize($v), taipb_test_cache()->dump());
    }
    if ($backend === 'redis') {
        $r = new Redis();
        $r->connect('127.0.0.1', (int) TAIPB_TEST_REDIS_PORT);
        $out = [];
        $it = null;
        while (false !== ($keys = $r->scan($it, '*', 500))) {
            foreach ($keys as $k) {
                $out[$k] = (string) $r->get($k);
            }
            if ($it === 0) {
                break;
            }
        }
        return $out;
    }
    if ($backend === 'memcached') {
        $sock = stream_socket_client('tcp://127.0.0.1:' . (int) TAIPB_TEST_MEMCACHED_PORT, $errno, $err, 2);
        fwrite($sock, "lru_crawler metadump all\r\n");
        $keys = [];
        while (($line = fgets($sock)) !== false && !str_starts_with($line, 'END')) {
            if (preg_match('/^key=(\S+)/', $line, $m)) {
                $keys[] = urldecode($m[1]);
            }
        }
        fclose($sock);
        $mc = new Memcache();
        $mc->connect('127.0.0.1', (int) TAIPB_TEST_MEMCACHED_PORT);
        $out = [];
        foreach ($keys as $k) {
            $v = $mc->get($k);
            $out[$k] = is_string($v) ? $v : serialize($v);
        }
        return $out;
    }
    throw new RuntimeException('Unknown backend ' . $backend);
}
