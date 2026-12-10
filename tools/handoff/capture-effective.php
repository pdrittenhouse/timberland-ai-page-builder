<?php
/**
 * Operator CLI: captures the EFFECTIVE sealed catalogue, the registry snapshot it was verified against and the root map from a PROVISIONED
 * disposable WordPress, so the trusted producer can verify its inputs in both directions. Same guard as produce-build-record.php.
 *
 *   php tools/handoff/capture-effective.php --wp-load /web/wp-load.php --expected-root /web --job-id p2-... --key-file KEY
 *     --post-id N --out-dir DIR [--as-user ID]
 * Writes DIR/{catalogue,snapshot,roots}.json. Refuses (exit 1) when the root is not provisioned or the verified capture fails.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require_once __DIR__ . '/DisposableRootGuard.php';
$o = getopt('', ['wp-load:', 'expected-root:', 'job-id:', 'key-file:', 'post-id:', 'out-dir:', 'as-user:']);
try {
    foreach (['wp-load', 'expected-root', 'job-id', 'key-file', 'post-id', 'out-dir'] as $r) { if (!isset($o[$r]) || !is_string($o[$r])) { throw new RuntimeException("Missing --$r."); } }
    $key = realpath($o['key-file']);
    if ($key === false || (fileperms($key) & 0077) !== 0) { throw new RuntimeException('The key file must exist and be private (mode 0600).'); }
    $job = DisposableRootGuard::require_provisioned($o['wp-load'], $o['expected-root'], $o['job-id'], $key);
    require $o['wp-load'];
    DisposableRootGuard::require_loaded_identity($job);
    // The activated plugin already registered its autoloader; a second composer autoloader from another path would collide.
    class_exists('TimberlandAIPageBuilder\\HandoffRuntime') || require dirname(__DIR__, 2) . '/vendor/autoload.php';
    wp_set_current_user((int) ($o['as-user'] ?? 1));
    $live = (new TimberlandAIPageBuilder\HandoffRuntime())->effective((int) $o['post-id']);
    if ($live === null) { throw new RuntimeException('No verified effective catalogue could be captured.'); }
    $dir = $o['out-dir'];
    is_dir($dir) || mkdir($dir, 0700, true);
    foreach (['catalogue', 'snapshot', 'roots'] as $name) {
        if (file_put_contents("$dir/$name.json", json_encode($live[$name], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) === false) { throw new RuntimeException("Cannot write $name.json"); }
    }
    echo json_encode(['fingerprint' => $live['catalogue']['fingerprint']]), PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR, 'Refused: ' . $e->getMessage() . PHP_EOL); exit(1); }
