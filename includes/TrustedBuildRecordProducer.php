<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The trusted tooling that PRODUCES the authenticated build record DeveloperResultGate reads. Operator/harness CLI only
 * (tools/handoff/produce-build-record.php): it is not a REST endpoint and nothing a request carries can reach it.
 *
 * It does not sign "fields it was given". It reads the actual artifacts and recomputes every fact from them:
 *   - the build result's outputs are re-hashed from the actual artifact tree, its log re-hashed, its exit code must be 0;
 *   - the block tree is read and hashed here; every check result must name that exact tree, the analysis scope, the build,
 *     the target and the candidate set, and its evidence files are re-hashed (evidence_sha256 is derived, never supplied);
 *   - the fresh catalogue is verified against the provisioned roots AND the actual registry snapshot (a forged/resealed
 *     catalogue is refused), must differ from the one handed off, must belong to the same project, and must register every
 *     candidate with the source hash the build recorded;
 *   - the analysis must be intact and authoritative (sealed effective catalogue, bound to a target).
 * Any failure throws (fail closed). A failed CHECK writes an auditable record whose status is `failed` and then throws, so the
 * gate can never read a stale pass for that id.
 *
 * SYNTHETIC-ONLY. The key comes from a separately provisioned secret file; who the real operator is and which account owns
 * it is undecided (see docs/handoff-trusted-build.md). Same-UID host processes remain trusted: this is not OS isolation.
 */
final class TrustedBuildRecordProducer
{
    public const VERSION = 'taipb-trusted-build-record/2';
    public const PRODUCER = 'taipb-produce-build-record/1';
    public const CHECK_VERSION = 'taipb-check-result/1';
    private const MAX_JSON = 4194304;
    private const KINDS = ['render', 'accessibility', 'visual', 'performance', 'functional'];

    /** @return array<mixed> */
    private static function json(string $file, string $what): array
    {
        $real = realpath($file);
        if ($real === false || !is_file($real) || filesize($real) > self::MAX_JSON) {
            throw new \RuntimeException("Missing or oversized $what file.");
        }
        $value = json_decode((string) file_get_contents($real), true, 128);
        if (!is_array($value)) {
            throw new \RuntimeException("The $what file is not a JSON object.");
        }
        return $value;
    }

    private static function hex(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    /** Hash of a file that must live inside $root (no traversal, no symlink escape). */
    private static function contained(string $root, string $relative, string $what): string
    {
        $base = realpath($root);
        if ($base === false || $relative === '' || str_contains($relative, "\0") || str_starts_with($relative, '/') || in_array('..', explode('/', $relative), true)) {
            throw new \RuntimeException("Invalid $what path.");
        }
        $file = realpath($base . '/' . $relative);
        if ($file === false || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)) {
            throw new \RuntimeException("The $what file does not exist inside its artifact root: $relative");
        }
        return (string) hash_file('sha256', $file);
    }

    /**
     * @param array{analysis:string,tree:string,build_result:string,artifact_root:string,build_log:string,checks:list<string>,evidence_root:string,
     *              catalogue:string,snapshot:string,roots:string,record_id:string,key_file:string} $in file paths only
     * @return array the signed record
     */
    public static function produce(array $in): array
    {
        $key = DeveloperResultGate::read_key_file($in['key_file']);
        if ($key === '') {
            throw new \RuntimeException('A separately provisioned trusted key file (32+ characters) is required.');
        }
        if (!preg_match('/^[A-Za-z0-9._:-]{1,100}$/D', $in['record_id'])) {
            throw new \RuntimeException('Invalid build record id.');
        }
        // 1. Analysis: intact and authoritative.
        $analysis = self::json($in['analysis'], 'analysis');
        if (!self::hex($analysis['analysis_sha256'] ?? null) || HandoffExport::hash($analysis) !== $analysis['analysis_sha256']) {
            throw new \RuntimeException('The handoff analysis is not intact (its hash does not match its content).');
        }
        $bindings = $analysis['bindings'] ?? null;
        if (($analysis['catalogue_source'] ?? '') !== 'sealed-effective-catalogue' || !is_array($bindings) || !is_array($bindings['target'] ?? null) || !is_array($bindings['project'] ?? null)) {
            throw new \RuntimeException('The analysis is not bound to a sealed effective catalogue and a target; no authoritative record can answer it.');
        }
        $postId = (int) ($bindings['target']['post_id'] ?? -1);
        // 2. Fresh catalogue: verified both directions, same project, changed since the handoff.
        $catalogue = self::json($in['catalogue'], 'fresh catalogue');
        $snapshot = self::json($in['snapshot'], 'fresh snapshot');
        $roots = self::json($in['roots'], 'root map');
        HandoffCatalogue::verify_supplied($catalogue, $snapshot, $roots);
        $project = (array) ($catalogue['project'] ?? []);
        $was = (array) $bindings['project'];
        unset($project['job_id'], $project['post_id'], $was['job_id'], $was['post_id']);
        if (CatalogueIntegrity::digest($project) !== CatalogueIntegrity::digest($was)) {
            throw new \RuntimeException('The fresh catalogue belongs to a different project than the handoff.');
        }
        $fresh = (string) $catalogue['fingerprint'];
        if (($analysis['requires_development'] ?? false) === true && $fresh === ($analysis['catalogue_fingerprint'] ?? '')) {
            throw new \RuntimeException('The catalogue is unchanged since the handoff: nothing was registered.');
        }
        $entries = MatchingPlan::entries($catalogue);
        // 3. The block tree the checks must have run against.
        $tree = self::json($in['tree'], 'block tree');
        $treeSha = HandoffWorkflow::tree_sha256($tree);
        $scope = (string) ($analysis['content_fingerprint'] ?? '');
        // 4. The build: real outputs, real log, exit 0, bound to this analysis and the fresh catalogue.
        $build = self::json($in['build_result'], 'build result');
        if (($build['kind'] ?? '') !== 'production-build-result' || ($build['exit_code'] ?? -1) !== 0 || !self::hex($build['build_sha256'] ?? null)) {
            throw new \RuntimeException('The build did not succeed (kind, exit_code 0 and build_sha256 are required).');
        }
        $subject = $build['subject'] ?? null;
        if (!is_array($subject) || ($subject['analysis_sha256'] ?? '') !== $analysis['analysis_sha256'] || ($subject['fresh_catalogue_fingerprint'] ?? '') !== $fresh) {
            throw new \RuntimeException('The build was not run for this handoff and this fresh catalogue.');
        }
        $outputs = $build['outputs'] ?? null;
        if (!is_array($outputs) || !array_is_list($outputs) || !$outputs || count($outputs) > 5000) {
            throw new \RuntimeException('The build result lists no output artifacts.');
        }
        foreach ($outputs as $output) {
            if (!is_array($output) || !is_string($output['file'] ?? null) || !self::hex($output['sha256'] ?? null)
                || !hash_equals($output['sha256'], self::contained($in['artifact_root'], $output['file'], 'build output'))) {
                throw new \RuntimeException('A build output is missing or its hash does not match the actual artifact.');
            }
        }
        if (!self::hex($build['log_sha256'] ?? null) || !hash_equals($build['log_sha256'], self::contained(dirname($in['build_log']), basename($in['build_log']), 'build log'))) {
            throw new \RuntimeException('The build log does not match the build result.');
        }
        // 5. Candidates: registered in the fresh catalogue with the exact source the build recorded.
        $candidates = $build['candidates'] ?? null;
        if (!is_array($candidates) || !array_is_list($candidates) || count($candidates) > 100 || (($analysis['requires_development'] ?? false) === true && !$candidates)) {
            throw new \RuntimeException('The build result must list the candidate artifacts it produced.');
        }
        $registered = [];
        foreach ($candidates as $candidate) {
            $id = is_array($candidate) ? ($candidate['id'] ?? null) : null;
            if (!is_string($id) || !isset($entries[$id]) || !self::hex($candidate['source_sha256'] ?? null)
                || ($entries[$id]['source']['sha256'] ?? null) !== $candidate['source_sha256']) {
                throw new \RuntimeException('A candidate is not registered in the fresh catalogue with the source the build recorded.');
            }
            $registered[] = $id;
        }
        sort($registered, SORT_STRING);
        // 6. Check results: bound to this tree, scope, build, target and candidates; evidence re-hashed.
        $required = ['render', 'accessibility', 'visual', 'performance'];
        if (array_filter((array) ($analysis['acceptance_criteria'] ?? []), static fn($c) => ($c['kind'] ?? '') === 'functional')) {
            $required[] = 'functional';
        }
        $found = [];
        foreach ($in['checks'] as $path) {
            $result = self::json($path, 'check result');
            $kind = $result['kind'] ?? null;
            if (($result['version'] ?? '') !== self::CHECK_VERSION || !in_array($kind, self::KINDS, true) || isset($found[$kind]) || !in_array($result['status'] ?? '', ['passed', 'failed'], true)) {
                throw new \RuntimeException('A check result is malformed, duplicated or of an unknown kind.');
            }
            $on = $result['subject'] ?? null;
            $want = ['build_sha256' => $build['build_sha256'], 'tree_sha256' => $treeSha, 'scope_sha256' => $scope, 'analysis_sha256' => $analysis['analysis_sha256'],
                'catalogue_fingerprint' => $fresh, 'target_post_id' => $postId, 'candidates' => $registered];
            if (!is_array($on) || CatalogueIntegrity::digest($on) !== CatalogueIntegrity::digest($want)) {
                throw new \RuntimeException("The $kind check was not run against this build, block tree, scope, target and candidate set.");
            }
            $evidence = $result['evidence'] ?? null;
            if (!is_array($evidence) || !array_is_list($evidence) || !$evidence || count($evidence) > 200) {
                throw new \RuntimeException("The $kind check carries no evidence files.");
            }
            $rows = [];
            foreach ($evidence as $item) {
                if (!is_array($item) || !is_string($item['file'] ?? null) || !self::hex($item['sha256'] ?? null) || !hash_equals($item['sha256'], self::contained($in['evidence_root'], $item['file'], 'check evidence'))) {
                    throw new \RuntimeException("The $kind check evidence is missing or does not match its recorded hash.");
                }
                $rows[$item['file']] = $item['sha256'];
            }
            ksort($rows, SORT_STRING);
            $found[$kind] = ['kind' => $kind, 'status' => $result['status'], 'evidence_sha256' => CatalogueIntegrity::digest(['evidence' => $rows])];
        }
        $missing = array_diff($required, array_keys($found));
        if ($missing) {
            throw new \RuntimeException('Required check results are missing: ' . implode(', ', $missing) . '.');
        }
        ksort($found, SORT_STRING);
        $failed = array_keys(array_filter($found, static fn($c) => $c['status'] !== 'passed'));
        $record = DeveloperResultGate::sign_build_record(['version' => self::VERSION, 'producer' => self::PRODUCER, 'synthetic_only' => true, 'record_id' => $in['record_id'],
            'status' => $failed ? 'failed' : 'passed', 'catalogue_fingerprint' => $fresh, 'analysis_sha256' => $analysis['analysis_sha256'], 'registered' => $registered,
            'checks' => array_values($found), 'target_post_id' => $postId, 'scope_sha256' => $scope, 'tree_sha256' => $treeSha, 'build_sha256' => $build['build_sha256'],
            'candidates' => $candidates], $key);
        return $record;
    }

    /** True when the record may be described as a pass. */
    public static function passed(array $record): bool
    {
        return ($record['status'] ?? '') === 'passed';
    }
}
