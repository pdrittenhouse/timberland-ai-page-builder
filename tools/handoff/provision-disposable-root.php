<?php
/**
 * Provisioner CLI: writes the HMAC-bound receipt that lets the trusted producer's --wp-load mode proceed for ONE disposable root.
 *   php tools/handoff/provision-disposable-root.php --root DIR --seen-as PATH --job p2-... --key-file KEY(0600)
 * The harness runs this when it writes the fixture's wp-config.php. It never loads WordPress.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require __DIR__ . '/DisposableRootGuard.php';
$o = getopt('', ['root:', 'seen-as:', 'job:', 'key-file:']);
try {
    foreach (['root', 'seen-as', 'job', 'key-file'] as $r) { if (!isset($o[$r]) || !is_string($o[$r])) { throw new RuntimeException("Missing --$r."); } }
    if (!preg_match(DisposableRootGuard::JOB_PATTERN, $o['job'])) { throw new RuntimeException('Not a disposable job identity.'); }
    $key = realpath($o['key-file']);
    if ($key === false || (fileperms($key) & 0077) !== 0) { throw new RuntimeException('The key file must exist and be private (mode 0600).'); }
    $receipt = DisposableRootGuard::provision($o['root'], $o['seen-as'], $o['job'], $key);
    echo json_encode(['job' => $receipt['job'], 'root' => $receipt['root']]), PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR, 'Refused: ' . $e->getMessage() . PHP_EOL); exit(1); }
