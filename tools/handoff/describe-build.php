<?php
/**
 * Build-result descriptor. It does NOT run or vouch for a build: it describes one that ALREADY ran. Every field is derived from files:
 * output hashes from the real built files under --artifact-root/--outputs, log hash from the real log, exit code from the real build receipt
 * (refused unless the receipt records exit 0), subject from the handoff analysis and the fresh catalogue, candidate source hashes from the catalogue.
 *
 *   php tools/handoff/describe-build.php --artifact-root DIR --outputs REL --build-log FILE --receipt FILE --analysis FILE --catalogue FILE
 *     --candidate ID [--candidate ID ...] --output build-result.json
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
define('ABSPATH', sys_get_temp_dir() . '/no-wordpress-runtime/');
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$o = getopt('', ['artifact-root:', 'outputs:', 'build-log:', 'receipt:', 'analysis:', 'catalogue:', 'candidate:', 'output:']);
try {
    foreach (['artifact-root', 'outputs', 'build-log', 'receipt', 'analysis', 'catalogue', 'candidate', 'output'] as $r) { if (!isset($o[$r])) { throw new RuntimeException("Missing --$r."); } }
    $read = static fn(string $f): array => (array) json_decode((string) file_get_contents($f), true, 512, JSON_THROW_ON_ERROR);
    $receipt = $read($o['receipt']);
    if (($receipt['exit'] ?? null) !== 0) { throw new RuntimeException('The build receipt does not record a successful (exit 0) build.'); }
    $root = realpath($o['artifact-root']);
    $dir = $root ? realpath($root . '/' . $o['outputs']) : false;
    if ($dir === false || !str_starts_with($dir, $root . DIRECTORY_SEPARATOR) || !is_file($o['build-log'])) { throw new RuntimeException('Missing build outputs or log.'); }
    $outputs = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile() && !$f->isLink()) { $outputs[] = ['file' => substr($f->getPathname(), strlen($root) + 1), 'sha256' => hash_file('sha256', $f->getPathname())]; }
    }
    usort($outputs, static fn($a, $b) => strcmp($a['file'], $b['file']));
    if (!$outputs) { throw new RuntimeException('The build produced no output files.'); }
    $analysis = $read($o['analysis']);
    $catalogue = $read($o['catalogue']);
    $entries = TimberlandAIPageBuilder\MatchingPlan::entries($catalogue);
    $candidates = [];
    foreach ((array) $o['candidate'] as $id) {
        if (!isset($entries[$id])) { throw new RuntimeException("Candidate $id is not in the fresh catalogue."); }
        $candidates[] = ['id' => $id, 'source_sha256' => $entries[$id]['source']['sha256']];
    }
    usort($candidates, static fn($a, $b) => strcmp($a['id'], $b['id']));
    $logSha = hash_file('sha256', $o['build-log']);
    $result = ['version' => '1.0.0', 'authorization' => 'none', 'kind' => 'production-build-result', 'exit_code' => 0, 'outputs' => $outputs, 'log_sha256' => $logSha,
        'subject' => ['analysis_sha256' => $analysis['analysis_sha256'], 'fresh_catalogue_fingerprint' => $catalogue['fingerprint']], 'candidates' => $candidates];
    $result['build_sha256'] = hash('sha256', json_encode([$outputs, $logSha, hash_file('sha256', $o['receipt']), $result['subject']], JSON_UNESCAPED_SLASHES));
    file_put_contents($o['output'], json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    echo json_encode(['outputs' => count($outputs), 'build_sha256' => $result['build_sha256']]), PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR, 'Refused: ' . $e->getMessage() . PHP_EOL); exit(1); }
