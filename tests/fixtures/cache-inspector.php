<?php
/**
 * TEST HELPER for tests/integration/object-cache.php: lists what is stored in the shared cache, whichever backend the disposable fixture uses.
 * Backend is chosen by the TAIPB_TEST_BACKEND constant (defined by the fixture's wp-config.php): standin | redis | memcached (Memcache extension) | wpe (Memcached extension, WP Engine's drop-in).
 * It reads the backend directly, never through the WordPress cache API, so it sees what other requests would see.
 */
if (!defined('ABSPATH')) {
    exit;
}

/**
 * @return array<string,string> raw key => raw stored value
 * Fails loudly (never returns a quietly empty dump): a negative check such as "nothing leaked" must not pass because the read failed.
 */
function taipb_cache_dump(): array
{
    $dump = taipb_cache_dump_raw();
    if ([] === $dump) {
        throw new RuntimeException('The shared cache dump is empty; a warm WordPress always stores something, so the read must have failed.');
    }
    return $dump;
}

function taipb_cache_dump_raw(): array
{
    $backend = defined('TAIPB_TEST_BACKEND') ? TAIPB_TEST_BACKEND : 'standin';
    if ($backend === 'standin') {
        return array_map(static fn($v) => serialize($v), taipb_test_cache()->dump());
    }
    if ($backend === 'redis') {
        $r = new Redis();
        if (!$r->connect('127.0.0.1', (int) TAIPB_TEST_REDIS_PORT, 2)) {
            throw new RuntimeException('Cannot connect to Redis.');
        }
        if (defined('WP_REDIS_DATABASE') && !$r->select((int) WP_REDIS_DATABASE)) {
            throw new RuntimeException('Cannot select the Redis database.');
        }
        $out = [];
        $it = null;
        do {
            $keys = $r->scan($it, '*', 500);
            if (false === $keys) {
                if ($r->getLastError()) {
                    throw new RuntimeException('Redis SCAN failed: ' . $r->getLastError());
                }
                break;
            }
            foreach ($keys as $k) {
                $type = $r->type($k);
                $value = Redis::REDIS_STRING === $type ? $r->get($k) : false;
                // A non-string entry still counts as present; its raw form is irrelevant to the substring checks.
                $out[$k] = is_string($value) ? $value : 'type:' . $type;
            }
        } while ($it !== 0 && $it !== null);
        return $out;
    }
    if ($backend === 'memcached' || $backend === 'wpe') {
        $sock = stream_socket_client('tcp://127.0.0.1:' . (int) TAIPB_TEST_MEMCACHED_PORT, $errno, $err, 2);
        if (!$sock) {
            throw new RuntimeException("Cannot connect to Memcached: $err");
        }
        stream_set_timeout($sock, 5);
        fwrite($sock, "lru_crawler metadump all\r\n");
        $keys = [];
        $ended = false;
        while (($line = fgets($sock)) !== false) {
            if (str_starts_with($line, 'END')) {
                $ended = true;
                break;
            }
            if (rtrim($line) === 'OK') {
                continue; // Memcached 1.6 acknowledges the crawl before listing keys
            }
            if (!preg_match('/^key=(\S+)/', $line, $m)) {
                throw new RuntimeException('Unexpected Memcached metadump reply: ' . trim($line));
            }
            $keys[] = urldecode($m[1]);
        }
        fclose($sock);
        if (!$ended) {
            throw new RuntimeException('Memcached metadump did not finish (crawler disabled, busy or timed out).');
        }
        if ($backend === 'wpe') { // this drop-in stores through the Memcached extension, whose value encoding the Memcache extension cannot read
            $mc = new Memcached();
            $mc->addServer('127.0.0.1', (int) TAIPB_TEST_MEMCACHED_PORT);
            if (!$mc->getVersion()) {
                throw new RuntimeException('Cannot connect to Memcached with the Memcached extension.');
            }
        } else {
            $mc = new Memcache();
            if (!$mc->connect('127.0.0.1', (int) TAIPB_TEST_MEMCACHED_PORT)) {
                throw new RuntimeException('Cannot connect to Memcached with the Memcache extension.');
            }
        }
        $out = [];
        foreach ($keys as $k) {
            $v = $mc->get($k);
            if ($mc instanceof Memcached && Memcached::RES_SUCCESS !== $mc->getResultCode() && Memcached::RES_NOTFOUND !== $mc->getResultCode()) {
                throw new RuntimeException('Memcached read failed for a listed key: ' . $mc->getResultMessage());
            }
            $out[$k] = is_string($v) ? $v : serialize($v);
        }
        return $out;
    }
    throw new RuntimeException('Unknown backend ' . $backend);
}
