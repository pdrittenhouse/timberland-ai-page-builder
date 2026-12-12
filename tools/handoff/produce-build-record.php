<?php
/**
 * Trusted build-record PRODUCER. Operator/harness CLI only; SYNTHETIC-ONLY. See docs/handoff-trusted-build.md.
 *
 * It reads actual build outputs and check/render artifacts, recomputes every hash, and writes ONE authenticated record to
 * the trusted store. It is never reachable from WordPress or HTTP, and it accepts no field to "sign as given".
 *
 *   php tools/handoff/produce-build-record.php --synthetic-only --record-id ID --key-file KEY (0600)
 *     --analysis analysis.json --tree block-tree.json
 *     --build-result build-result.json --artifact-root DIR --build-log build.log
 *     --check check-render.json --check check-accessibility.json ... --evidence-root DIR
 *     --catalogue fresh-catalogue.json --snapshot fresh-snapshot.json --roots roots.json
 *     ( --store-file records.json  |  --wp-load /path/to/wp-load.php --expected-root DIR --job-id p2-... )
 *
 * --wp-load mode runs ONLY against a root the provisioner marked (tools/handoff/provision-disposable-root.php): the HMAC-bound receipt, root,
 * job, file hashes and fixture database identity are verified BEFORE the loader is included, and the loaded site's identity again before any write.
 *
 * Exit codes: 0 record written and passed; 3 record written with status failed (a check failed); 1 refused, nothing written.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
$options = getopt('', ['synthetic-only', 'record-id:', 'key-file:', 'analysis:', 'tree:', 'build-result:', 'artifact-root:', 'build-log:', 'check:', 'evidence-root:',
    'catalogue:', 'snapshot:', 'roots:', 'store-file:', 'wp-load:', 'expected-root:', 'job-id:']);
try {
    if (!isset($options['synthetic-only'])) {
        throw new RuntimeException('Refused: this producer is synthetic-only; pass --synthetic-only to acknowledge that no real operator or account is decided.');
    }
    foreach (['record-id', 'key-file', 'analysis', 'tree', 'build-result', 'artifact-root', 'build-log', 'evidence-root', 'catalogue', 'snapshot', 'roots'] as $required) {
        if (!isset($options[$required]) || !is_string($options[$required])) {
            throw new RuntimeException("Missing --$required.");
        }
    }
    $checks = (array) ($options['check'] ?? []);
    if (!$checks) {
        throw new RuntimeException('At least one --check result file is required.');
    }
    $key = realpath($options['key-file']);
    if ($key === false || !is_file($key) || (fileperms($key) & 0077) !== 0) {
        throw new RuntimeException('The key file must exist and be private (mode 0600).');
    }
    $store = $options['store-file'] ?? null;
    $load = $options['wp-load'] ?? null;
    if (($store === null) === ($load === null)) {
        throw new RuntimeException('Choose exactly one of --store-file or --wp-load.');
    }
    if ($load !== null) {
        if (!is_string($load) || !is_file($load)) {
            throw new RuntimeException('--wp-load must name wp-load.php.');
        }
        require_once __DIR__ . '/DisposableRootGuard.php';
        foreach (['expected-root', 'job-id'] as $needed) {
            if (!isset($options[$needed]) || !is_string($options[$needed])) {
                throw new RuntimeException("--wp-load requires --$needed (the root and job the provisioner marked).");
            }
        }
        $job = DisposableRootGuard::require_provisioned($load, $options['expected-root'], $options['job-id'], $key);
        require $load;
        DisposableRootGuard::require_loaded_identity($job);
    } else {
        define('ABSPATH', sys_get_temp_dir() . '/no-wordpress-runtime/');
    }
    // With --wp-load the activated plugin already registered its autoloader; a second composer autoloader from another path would collide.
    class_exists('TimberlandAIPageBuilder\\TrustedBuildRecordProducer') || require dirname(__DIR__, 2) . '/vendor/autoload.php';
    $record = TimberlandAIPageBuilder\TrustedBuildRecordProducer::produce(['analysis' => $options['analysis'], 'tree' => $options['tree'], 'build_result' => $options['build-result'],
        'artifact_root' => $options['artifact-root'], 'build_log' => $options['build-log'], 'checks' => array_values($checks), 'evidence_root' => $options['evidence-root'],
        'catalogue' => $options['catalogue'], 'snapshot' => $options['snapshot'], 'roots' => $options['roots'], 'record_id' => $options['record-id'], 'key_file' => $key]);
    if ($store !== null) {
        TimberlandAIPageBuilder\TrustedRecordStore::write_file((string) $store, $record['record_id'], $record);
    } else {
        TimberlandAIPageBuilder\TrustedRecordStore::write_option($record['record_id'], $record);
    }
    // Never prints the key or the MAC. The checks' evidence digests are what the developer's returned manifest must repeat.
    echo json_encode(['record_id' => $record['record_id'], 'status' => $record['status'], 'fresh_catalogue_fingerprint' => $record['catalogue_fingerprint'], 'analysis_sha256' => $record['analysis_sha256'],
        'registered' => $record['registered'], 'checks' => $record['checks'], 'tree_sha256' => $record['tree_sha256']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit($record['status'] === 'passed' ? 0 : 3);
} catch (Throwable $error) {
    fwrite(STDERR, 'Refused: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
